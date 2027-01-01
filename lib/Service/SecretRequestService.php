<?php

/**
 * Keepiq Secret Request Service
 *
 * The SecretRequest lifecycle: create / fill / approve / decline / list
 * over SecretRequest rows. The preconditions and authorization rules live
 * in SecretRequestPolicy, the outbound audit + notification signalling in
 * SecretRequestOutbox, and the compromise-recovery locking in
 * SecretRequestSuiteLockService — this class is the state machine that
 * moves the rows between those decisions.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Kernel\Contracts\SecretRequestServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Business logic for the SecretRequest lifecycle.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) 18 against a threshold of 13,
 * and one of the eighteen cannot be removed: SecretService takes a nullable
 * SecretRequestService and this class reaches SecretService through the
 * container, which is how the cycle between them is broken. Injecting
 * SecretService directly to drop ContainerInterface would trade one coupling
 * for a construction-time circular dependency. The remainder are the mappers,
 * the Db entities, the request lifecycle's collaborators, the lookup
 * exceptions, the stale-write exception a fill retries on and the value types
 * (DateTime, Uuid) —
 * none of them indirection worth adding a class to hide.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) 51 against a threshold of 50.
 * Class complexity is the sum of its methods' complexity, so splitting create()
 * into checkedSchemas() and pending() to keep each unit small added one point
 * without adding a branch.
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) 11 against a threshold of 10.
 * The public surface IS the request state machine — create (plain / fresh /
 * application / re-request), fill, approve, decline, and the read paths. The
 * eleventh is `createForUserVault()`, which exists because a fresh request has
 * to create its own Secret before it can create the request; splitting the
 * creation paths across classes would scatter the rollback and the
 * fresh-vs-re-request distinction that the spec turns on.
 *
 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
 */
class SecretRequestService implements SecretRequestServiceInterface {
	/*
	 * The field model lives on SecretRequestPolicy so validation and persistence
	 * cannot drift apart: the validator decides which bucket a requested name
	 * must arrive in, and this class decides which column it lands on. Two
	 * copies of that mapping would eventually disagree.
	 */

	/**
	 * Constructor for SecretRequestService.
	 *
	 * @param SecretRequestMapper $mapper The mapper
	 * @param SecretRequestPolicy $policy The precondition/authorization policy
	 * @param SecretRequestOutbox $outbox The audit + notification outbox
	 * @param LoggerInterface $logger The logger
	 * @param WriteLockService $writeLockService The compromise-recovery write lock
	 * @param SecretMapper $secretMapper Reads the Secret a request writes to
	 * @param ContainerInterface $container Resolves SecretService lazily (see fill)
	 * @param SecretPlaceholderCleaner $placeholderCleaner Removes an unfilled placeholder
	 * @param ViewOnlyCopyGuard $viewOnlyCopies Refuses a fill onto a copy its holder may not write
	 *
	 * @return void
	 */
	public function __construct(
		private SecretRequestMapper $mapper,
		private SecretRequestPolicy $policy,
		private SecretRequestOutbox $outbox,
		private LoggerInterface $logger,
		private WriteLockService $writeLockService,
		private SecretMapper $secretMapper,
		private ContainerInterface $container,
		private SecretPlaceholderCleaner $placeholderCleaner,
		private ViewOnlyCopyGuard $viewOnlyCopies,
	) {
	}//end __construct()

	/**
	 * Look up a pending, non-expired request by its public access token.
	 *
	 * Distinguishes locked / expired / fulfilled / unknown via specific
	 * error codes so the public fill page can render targeted messaging. The
	 * Secret's type is checked again: its owner may have changed it to one
	 * that cannot be requested since the request was made.
	 *
	 * @param string $token The access token
	 *
	 * @return SecretRequest
	 *
	 * @throws InvalidArgumentException With code 404 (unknown), 410 (fulfilled, or
	 *                                  a Secret now of a type that cannot be
	 *                                  requested), 423 (locked) or 408 (expired).
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	public function getByToken(string $token): SecretRequest {
		$request = $this->policy->requireOpenByToken(token: $token);
		$this->policy->requireRequestableByLink(typeId: $this->typeIdOf(secretId: $request->getSecretId()));

		return $request;
	}//end getByToken()

	/**
	 * The type of a Secret, or null when it cannot be found.
	 *
	 * @param string $secretId The Secret ID
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	private function typeIdOf(string $secretId): ?string {
		try {
			return $this->secretMapper->findById($secretId)->getTypeId();
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		}
	}//end typeIdOf()

	/**
	 * Why a token cannot be filled, as a machine-readable reason.
	 *
	 * Pass-through to the policy, which classifies refusals, so the public fill
	 * page can render the refusal in the recipient's language instead of the
	 * English message this server composes. See SecretRequestPolicy::REASONS.
	 *
	 * @param string $token The access token
	 *
	 * @return string One of SecretRequestPolicy::REASONS
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
	 */
	public function refusalReason(string $token): string {
		$reason = $this->policy->refusalReason(token: $token);
		try {
			$this->getByToken(token: $token);
		} catch (InvalidArgumentException $e) {
			return $this->policy->refusalOfLink(reason: $reason, status: $e->getCode());
		}

		return $reason;
	}//end refusalReason()

	/**
	 * The system name of the type of the Secret a request fills.
	 *
	 * Pass-through to the policy, which holds the Secret and type lookups, so
	 * the public fill page can show the requested fields with the type's own
	 * labels and inputs.
	 *
	 * @param SecretRequest $request The request being filled
	 *
	 * @return string|null The type name, or null when it cannot be resolved
	 *
	 * @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-fill-page-shows-the-fields-of-the-requested-type
	 */
	public function secretTypeName(SecretRequest $request): ?string {
		return $this->policy->secretTypeName(secretId: $request->getSecretId());
	}//end secretTypeName()

	/**
	 * Mark a pending request as fulfilled from the public fill endpoint.
	 *
	 * Validates the lifecycle / expiry / requested-fields invariants, atomically
	 * flips status to fulfilled, and announces it to the original requester.
	 *
	 * `$encryptedFields` IS persisted onto the linked Secret, which the spec
	 * requires ("store them in the linked Secret" — Fill In via Link). It used
	 * not to be: this method validated the blobs, flipped the status to
	 * fulfilled and discarded them, so a recipient's submission was silently
	 * lost and the request was marked fulfilled with nothing to show for it.
	 *
	 * The write goes through SecretService rather than the mapper, so it
	 * inherits that path's guarantees: a version-history snapshot, and
	 * `possibly_compromised_at` clearing, which is bound to an actual `key`
	 * write. Writing via the mapper would silently skip both.
	 *
	 * Order matters. Values are persisted BEFORE the status flip, so a failed
	 * write leaves the request `pending` and retryable rather than fulfilled
	 * and empty.
	 *
	 * @param string $token The access token
	 * @param array<string,mixed> $encryptedFields A map of fieldName => encryptedValue
	 * @param array<string,mixed> $plainFields Plaintext metadata (url), unencrypted by design
	 *
	 * @return SecretRequest
	 *
	 * @throws InvalidArgumentException
	 * @throws \OCA\Keepiq\Exception\ForbiddenException When the secret's holder may not change it, as with a copy shared with them to view only
	 * @throws \OCA\Keepiq\Exception\NotFoundException When the secret is a copy whose source cannot be resolved, or is gone by the write
	 * @throws \OCA\Keepiq\Exception\ShareScanPendingException When the share row naming the secret waits for the share quarantine scan
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.5
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	public function fill(string $token, array $encryptedFields, array $plainFields = []): SecretRequest {
		$entity = $this->policy->requireOpenByToken(token: $token);
		$this->policy->requireAllRequestedFields(
			entity: $entity,
			encryptedFields: $encryptedFields,
			plainFields: $plainFields
		);

		// Atomic transition: re-load + flip to defend against a parallel
		// fill that may have raced us between the token lookup and here.
		$current = $this->policy->requirePendingById(requestId: $entity->getId());

		// BEFORE the flip: a throw here leaves the request pending, which is
		// the recoverable failure. Flipping first would mark it fulfilled with
		// the value lost — the defect this method used to have.
		$this->persistFilledValues(
			request: $current,
			encryptedFields: $encryptedFields,
			plainFields: $plainFields
		);

		$current->setStatus(SecretRequest::STATUS_FULFILLED);
		$current->setFulfilledAt(new DateTime());
		$persisted = $this->mapper->update($current);

		$this->logger->info(
			'Filled secret request ' . $current->getId() . ' for secret ' . $current->getSecretId(),
			['app' => 'keepiq']
		);

		$this->outbox->announceFulfilled(request: $current);

		return $persisted;
	}//end fill()

	/**
	 * Write the submitted ciphertext onto the Secret the request points at.
	 *
	 * The blobs arrive already encrypted to the REQUESTER's suite certificate
	 * (the public fill endpoint hands the recipient that certificate), so they
	 * are stored verbatim — the server neither encrypts nor decrypts here
	 * (ADR-003).
	 *
	 * Routed by owner type because the two write paths enforce different
	 * scoping: `update()` requires `ownerType === 'user'` and matches on the
	 * user id, while `updateByApplication()` requires `ownerType ===
	 * 'application'`. An application-owned request — the whole point of
	 * application-initiated requests — cannot go through the user path at all.
	 *
	 * SecretService is resolved from the container rather than injected: it
	 * already declares an optional `SecretRequestService` of its own, so a
	 * constructor dependency here would close an autowiring cycle whose
	 * resolution depends on construction order. Resolving at call time has no
	 * such ordering.
	 *
	 * @param SecretRequest $request The request being fulfilled
	 * @param array<string,mixed> $encryptedFields fieldName => ciphertext
	 * @param array<string,mixed> $plainFields fieldName => plaintext metadata
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a field name has nowhere to be stored, or with code 403 for a type that cannot be requested
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	private function persistFilledValues(
		SecretRequest $request,
		array $encryptedFields,
		array $plainFields,
	): void {
		$buckets = new FilledValueBuckets();
		$data    = $buckets->encrypted(encryptedFields: $encryptedFields)
			+ $buckets->plain(plainFields: $plainFields);
		if ($data === []) {
			return;
		}

		$secret = $this->fillTarget(request: $request);
		// The owner may have changed the Secret's type since the request was made.
		$this->policy->requireRequestableByLink(typeId: $secret->getTypeId());
		$this->writeFilledValues(secret: $secret, data: $data, schemas: (array)$request->decodedFieldSchemas());
	}//end persistFilledValues()

	/**
	 * The secret a request writes to.
	 *
	 * @param SecretRequest $request The request being fulfilled
	 *
	 * @return Secret
	 *
	 * @throws InvalidArgumentException With code 404 when the secret is gone
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
	 */
	private function fillTarget(SecretRequest $request): Secret {
		try {
			return $this->secretMapper->findById($request->getSecretId());
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			throw new InvalidArgumentException(
				message: 'The secret this request writes to no longer exists',
				code: 404
			);
		}
	}//end fillTarget()

	/**
	 * Write the filled values through the owner's update path: the
	 * application's, or the user's after holding back a filled extra-field
	 * blob (keepiq#750).
	 *
	 * Both updates are locked on the row as they read it. The user's update is
	 * refused when the owner's row moves between its read and its write; it is
	 * then made once more on the row as it is now, which keeps the owner's
	 * change as a version. The application's update makes that second attempt
	 * itself. A second refusal leaves the request pending; on the user's path
	 * the blob held back is already in the secret's pending list.
	 *
	 * @param Secret $secret The secret the request writes to
	 * @param array<string,mixed> $data The values to write
	 * @param array<string,mixed> $schemas The request's field schemas, held back with a filled extra-field blob
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException With code 409 when the row moved twice during the fill
	 * @throws \OCA\Keepiq\Exception\ForbiddenException When the owner may not change the secret, as with a copy shared with them to view only
	 * @throws \OCA\Keepiq\Exception\NotFoundException When the secret is a copy whose source cannot be resolved, or is gone by the write
	 * @throws \OCA\Keepiq\Exception\ShareScanPendingException When the share row naming the secret waits for the share quarantine scan
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-requestable-fields
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	private function writeFilledValues(Secret $secret, array $data, array $schemas): void {
		$secretService = $this->container->get(SecretService::class);

		try {
			if ($secret->getOwnerType() === 'application') {
				// The application's update makes its own second attempt.
				$secretService->updateByApplication(
					id: $secret->getId(),
					data: $data,
					applicationId: $secret->getOwnerId()
				);

				return;
			}

			// Before the hold-back: it stores a filled extra-field blob on its own,
			// and that is a value change too.
			$this->viewOnlyCopies->assertMayChangeValue(row: $secret, fields: array_keys($data), userId: $secret->getOwnerId());

			$data = $this->holdBackAdditionalFields(secret: $secret, data: $data, schemas: $schemas);
			if ($data === []) {
				return;
			}

			$write = fn (array $values) => $secretService->update(id: $secret->getId(), data: $values, userId: $secret->getOwnerId());
			try {
				$write($data);
			} catch (StaleWriteException) {
				$write($data);
			}
		} catch (StaleWriteException) {
			throw new InvalidArgumentException(
				message: 'The secret changed while the request was filled; please submit again',
				code: 409
			);
		}
	}//end writeFilledValues()

	/**
	 * Keep a filled extra-field blob apart (keepiq#750). The filler cannot
	 * read the owner's blob, so storing the filled one in its place wiped
	 * every other extra field. It is appended to the secret's pending list
	 * instead, with the request's checked schemas, and the owner's browser
	 * merges it on the next open. That holds with no stored blob too: the
	 * merge takes only the values, while a blob written as is would also keep
	 * whatever `@schema` the filler sealed into it.
	 *
	 * @param Secret $secret The user-owned secret the request writes to
	 * @param array<string,mixed> $data The values to write
	 * @param array<string,mixed> $schemas The request's field schemas, by name
	 *
	 * @return array<string,mixed> The values still to write through update()
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-requestable-fields
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	private function holdBackAdditionalFields(Secret $secret, array $data, array $schemas): array {
		$blob = $data[SecretRequestPolicy::ADDITIONAL_BLOB] ?? null;
		if (is_string($blob) === false) {
			return $data;
		}

		$secret->appendPendingAdditionalFields(ciphertext: $blob, schemas: $schemas);
		$this->secretMapper->update($secret);

		unset($data[SecretRequestPolicy::ADDITIONAL_BLOB]);

		return $data;
	}//end holdBackAdditionalFields()

	/**
	 * Create a new pending secret request.
	 *
	 * @param NewSecretRequest $request The Secret, suite, fields and expiry of the request
	 * @param string $userId The Nextcloud user creating the request
	 *
	 * @return SecretRequest
	 *
	 * @throws InvalidArgumentException
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.5
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	public function create(NewSecretRequest $request, string $userId): SecretRequest {
		// Pending requests are locked for the duration of a migration and
		// re-pointed to the new suite on completion. A request created now would
		// be born locked, so refuse it with an explanation instead.
		$this->writeLockService->assertNotWriteLocked(ownerId: $userId);

		(new SecretRequestArguments())->requireComplete(
			secretId: $request->secretId,
			encryptionSuiteId: $request->encryptionSuiteId,
			requestedFields: $request->requestedFields,
			userId: $userId
		);

		$persisted = $this->mapper->insert($this->pending(request: $request, userId: $userId));

		// Re-requests dispatch their own REQUEST_RE_REQUESTED event from
		// createReRequest(); a plain create dispatches REQUEST_CREATED.
		if ($request->isReRequest() === false) {
			$this->outbox->recordCreated(userId: $userId, requestId: $persisted->getId());
		}

		return $persisted;
	}//end create()

	/**
	 * Normalise the field schemas of a new request, refusing them for an application.
	 *
	 * @param NewSecretRequest $request The new request
	 * @param string $userId The Nextcloud user creating the request
	 *
	 * @return array<string,mixed> The normalised schemas, keyed by field name
	 *
	 * @throws InvalidArgumentException
	 */
	private function checkedSchemas(NewSecretRequest $request, string $userId): array {
		$target  = $this->requireRequestableSecret(secretId: $request->secretId, userId: $userId);
		$schemas = (new FieldSchemaShape())->normalize(
			schemas: $request->requestedFields->schemas,
			requestedFields: $request->requestedFields->names
		);
		$this->refuseSchemasForAnApplication(secret: $target, schemas: $schemas);

		return $schemas;
	}//end checkedSchemas()

	/**
	 * Build the pending entity of a new request, with its checked field schemas.
	 *
	 * @param NewSecretRequest $request The new request
	 * @param string $userId The Nextcloud user creating the request
	 *
	 * @return SecretRequest The entity, not yet inserted
	 *
	 * @throws InvalidArgumentException When the Secret or its schemas may not be requested
	 */
	private function pending(NewSecretRequest $request, string $userId): SecretRequest {
		$entity = new SecretRequest();
		$entity->setId(Uuid::uuid4()->toString());
		$entity->setSecretId($request->secretId);
		$entity->setEncryptionSuiteId($request->encryptionSuiteId);
		$entity->setToken(bin2hex(random_bytes(16)));
		$entity->setRequestedFields($this->encodedFieldNames(request: $request));
		$entity->setFieldSchemas((new FieldSchemaShape())->encode(schemas: $this->checkedSchemas(request: $request, userId: $userId)));
		$entity->setStatus(SecretRequest::STATUS_PENDING);
		$entity->setIsReRequest($request->isReRequest());
		$entity->setExpiresAt($request->expiresAt);
		$entity->setCreatedBy($userId);
		$entity->setCreatedAt(new DateTime());

		return $entity;
	}//end pending()

	/**
	 * The requested field names as stored: a JSON list.
	 *
	 * @param NewSecretRequest $request The new request
	 *
	 * @return string
	 */
	private function encodedFieldNames(NewSecretRequest $request): string {
		$encodedFields = json_encode(array_values($request->requestedFields->names));
		if ($encodedFields === false) {
			return '[]';
		}

		return $encodedFields;
	}//end encodedFieldNames()

	/**
	 * Refuse a request for a Secret whose type may not be requested.
	 *
	 * Every user path that creates a request ends in create(), so a fresh
	 * request, a plain fill-in and a re-request all meet this one rule. A missing
	 * Secret is not refused here: the path that names one reports that itself.
	 * A user's Secret is checked to be the requester's first, so the answer for
	 * someone else's Secret does not tell its type. An application's Secret may
	 * be requested by any user (secret-requests spec), so for one of those the
	 * answer does tell whether its type can be requested.
	 *
	 * @param string $secretId The Secret the request would write to
	 * @param string $userId The requester
	 *
	 * @return Secret|null The Secret, or null when there is none to check
	 *
	 * @throws InvalidArgumentException With code 403 for another user's Secret or for a type that cannot be requested.
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-item-types-that-cannot-be-requested
	 */
	private function requireRequestableSecret(string $secretId, string $userId): ?Secret {
		try {
			$secret = $this->secretMapper->findById($secretId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		}

		if ($secret->getOwnerType() === 'user' && $secret->getOwnerId() !== $userId) {
			throw new InvalidArgumentException(message: 'Not authorized for this secret', code: 403);
		}

		$this->policy->requireRequestableType(typeId: $secret->getTypeId());

		return $secret;
	}//end requireRequestableSecret()

	/**
	 * Refuse field schemas on a request for an application's Secret. A fill
	 * writes an application's extra-field blob as the fill page sealed it,
	 * to the application's key: the server cannot add the schemas to it, and
	 * no browser of the owner merges a held-back blob as it does for a user.
	 * A schema stored with the request would be dropped at fill time, so a
	 * hidden or pattern field would reach the application as plain text.
	 *
	 * @param Secret|null $secret The Secret the request would write to
	 * @param array<string,mixed> $schemas The request's checked field schemas, by name
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException With code 400 for field schemas on an application's Secret
	 *
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	private function refuseSchemasForAnApplication(?Secret $secret, array $schemas): void {
		if ($secret === null || $secret->getOwnerType() !== 'application' || $schemas === []) {
			return;
		}

		throw new InvalidArgumentException(
			message: 'A request for an application\'s secret cannot carry field schemas',
			code: 400
		);
	}//end refuseSchemasForAnApplication()

	/**
	 * Create a FRESH request in the requester's own vault, creating the Secret.
	 *
	 * This is the path a person takes when they have nothing to point at yet.
	 * The spec has always required it — "the system MUST create an unfilled
	 * Secret and a SecretRequest" — but the only surface that existed demanded a
	 * pre-existing Secret, and `create()` refused an empty key, so a requester
	 * had to invent a value for the credential they were about to ask for.
	 *
	 * Mirrors `ApplicationSecretRequestService::createForApplicationVault()`,
	 * including its rollback: the shell exists only to receive this request, so
	 * it must not survive a failed creation.
	 *
	 * A RE-REQUEST does not come through here. It targets an existing Secret and
	 * keeps using `create()` / `createReRequest()`, which is what keeps the two
	 * flows structurally distinct rather than distinguished by a boolean.
	 *
	 * @param string $userId The Nextcloud user creating the request
	 * @param RequestedFields $requestedFields Field names to be filled in, with the schemas of the custom ones
	 * @param array{name?: ?string, folderId?: ?string, typeId?: ?string} $placeholder The created
	 *        Secret's name, the folder to file it under and its type; a missing type leaves
	 *        SecretService's default (Login)
	 * @param DateTime|null $expiresAt Optional expiry
	 *
	 * @return SecretRequest
	 *
	 * @throws InvalidArgumentException When userId or requestedFields are missing
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	public function createForUserVault(
		string $userId,
		RequestedFields $requestedFields,
		array $placeholder = [],
		?DateTime $expiresAt = null,
	): SecretRequest {
		if ($userId === '') {
			throw new InvalidArgumentException(message: 'userId is required');
		}

		if ($requestedFields->names === []) {
			throw new InvalidArgumentException(message: 'requestedFields cannot be empty');
		}

		$typeId = ($placeholder['typeId'] ?? null);
		// Before the placeholder exists, so a refused type leaves nothing behind.
		$this->policy->requireRequestableType(typeId: $typeId);

		$secretService = $this->container->get(SecretService::class);
		$shell         = $this->createPlaceholder(secretService: $secretService, placeholder: ($placeholder + ['userId' => $userId]));

		try {
			// The suite is read off the Secret the system just created rather
			// than taken from a caller parameter: SecretService linked the shell
			// to the user's active suite, so re-deriving it here cannot drift
			// from the Secret the values will actually be written to.
			$request = new NewSecretRequest(
				secretId: $shell->getId(),
				encryptionSuiteId: (string)$shell->getEncryptionSuiteId(),
				requestedFields: $requestedFields,
				expiresAt: $expiresAt
			);
			return $this->create(request: $request, userId: $userId);
		} catch (Throwable $exception) {
			// No orphan shell: it holds no value and exists only for this
			// request. Rollback failure must not mask the original error.
			try {
				$secretService->delete($shell->getId(), $userId);
			} catch (Throwable $cleanup) {
				$this->logger->error(
					'Keepiq: could not roll back the request placeholder: ' . $cleanup->getMessage(),
					['exception' => $cleanup]
				);
			}

			throw $exception;
		}//end try
	}//end createForUserVault()

	/**
	 * Create the keyless placeholder Secret a user-vault request targets.
	 *
	 * @param SecretService $secretService The secret service
	 * @param array{name?: ?string, folderId?: ?string, typeId?: ?string, userId: string} $placeholder The Secret's name, folder and type, and
	 *        the Nextcloud user creating the request
	 *
	 * @return Secret The placeholder
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	private function createPlaceholder(SecretService $secretService, array $placeholder): Secret {
		return $secretService->create(
			data: [
				'name' => ($placeholder['name'] ?? 'Unfilled request'),
				'folderId' => ($placeholder['folderId'] ?? null),
				// The type the requester picked, so the placeholder is filed as
				// what is being asked for. SecretService validates it (unknown, or
				// another user's private type, is refused) and applies the team
				// folder rule to it, exactly as for a secret created directly.
				'typeId' => ($placeholder['typeId'] ?? null),
				// Keyless by design: the recipient supplies the value and the
				// server never holds a plaintext one (ADR-003). Permitted only
				// because a pending request will target this Secret.
				'key' => '',
			],
			userId: $placeholder['userId'],
			allowUnfilled: true
		);
	}//end createPlaceholder()

	/**
	 * Create a new pending secret request keyed to an application.
	 *
	 * Resolves the application's active EncryptionSuite through the policy
	 * so the caller does not need to know the suite ID. Enforces the same
	 * invariants as `create()` plus an explicit application-active check
	 * (no requests for pending or rejected applications).
	 *
	 * @param string $applicationId The recipient application ID
	 * @param NewSecretRequest $request The Secret, requested fields and expiry; its suite is replaced by the application's
	 * @param string $userId The Nextcloud user creating the request
	 *
	 * @return SecretRequest
	 *
	 * @throws InvalidArgumentException When the application has no active suite
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-3.3
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	public function createForApplication(string $applicationId, NewSecretRequest $request, string $userId): SecretRequest {
		$suiteId = $this->policy->requireApplicationSuiteId(applicationId: $applicationId);

		return $this->create(request: $request->withSuite(encryptionSuiteId: $suiteId), userId: $userId);
	}//end createForApplication()

	/**
	 * Create a re-request for an existing secret.
	 *
	 * A re-request renews the access to a Secret whose recipient lost
	 * the plaintext (rotation, recovery, etc). Guards:
	 *   - the Secret must already exist (lookup via SecretMapper);
	 *   - no other pending request may be open for the same Secret;
	 *   - the caller must own the Secret being re-requested.
	 *
	 * The EncryptionSuite is reused from the Secret's current suite ID
	 * (the recipient encrypts under their existing key material).
	 *
	 * @param string $secretId The Secret ID
	 * @param RequestedFields $requestedFields Field names to be re-filled, with the schemas of the custom ones
	 * @param DateTime|null $expiresAt Optional expiry
	 * @param string $userId The Nextcloud user creating the re-request
	 *
	 * @return SecretRequest
	 *
	 * @throws InvalidArgumentException When the Secret is missing, a pending request exists,
	 *                                  or the caller is not the owner.
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-3.4
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	public function createReRequest(
		string $secretId,
		RequestedFields $requestedFields,
		?DateTime $expiresAt,
		string $userId,
	): SecretRequest {
		$secret = $this->policy->requireReRequestableSecret(secretId: $secretId, userId: $userId);
		$this->policy->requireNoPendingRequest(secretId: $secretId);

		$request   = new NewSecretRequest(
			secretId: $secretId,
			encryptionSuiteId: $secret->getEncryptionSuiteId(),
			requestedFields: $requestedFields,
			expiresAt: $expiresAt
		);
		$persisted = $this->create(request: $request->asReRequest(), userId: $userId);

		$this->outbox->recordReRequested(userId: $userId, requestId: $persisted->getId());

		return $persisted;
	}//end createReRequest()

	/**
	 * Approve (mark fulfilled) a pending secret request.
	 *
	 * The caller (controller) is responsible for the encryption-blob writes
	 * to the linked Secret row before flipping the status. This method
	 * only enforces the lifecycle transition and the expiry/ownership
	 * checks.
	 *
	 * @param string $requestId The request ID
	 * @param string $userId The Nextcloud user approving the request
	 *
	 * @return SecretRequest
	 *
	 * @throws InvalidArgumentException
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-write-once
	 */
	public function approve(string $requestId, string $userId): SecretRequest {
		$entity = $this->policy->requireOwnRequest(requestId: $requestId, userId: $userId);

		if ($entity->getStatus() !== SecretRequest::STATUS_PENDING) {
			throw new InvalidArgumentException(message: 'Request is not pending');
		}

		if ($entity->isExpired() === true) {
			throw new InvalidArgumentException(message: 'Request has expired');
		}

		$entity->setStatus(SecretRequest::STATUS_FULFILLED);
		$entity->setFulfilledAt(new DateTime());

		$this->logger->info(
			'Approved secret request ' . $requestId . ' for secret ' . $entity->getSecretId(),
			['app' => 'keepiq']
		);

		return $this->mapper->update($entity);
	}//end approve()

	/**
	 * Decline a pending secret request.
	 *
	 * @param string $requestId The request ID
	 * @param string $userId The Nextcloud user declining the request
	 *
	 * @return SecretRequest
	 *
	 * @throws InvalidArgumentException
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.5
	 */
	public function decline(string $requestId, string $userId): SecretRequest {
		$entity = $this->policy->requireOwnRequest(requestId: $requestId, userId: $userId);

		if ($entity->getStatus() !== SecretRequest::STATUS_PENDING) {
			throw new InvalidArgumentException(message: 'Request is not pending');
		}

		$entity->setStatus(SecretRequest::STATUS_DECLINED);

		$this->logger->info(
			'Declined secret request ' . $requestId,
			['app' => 'keepiq']
		);

		$updated = $this->mapper->update($entity);

		// Revoking releases the only justification a keyless Secret has for
		// existing, so the placeholder goes with it — "the unfilled Secret MUST
		// be deleted" (Revoke Request). This was never implemented; it only
		// becomes reachable now that a fresh request creates its own Secret.
		//
		// The discriminator is EMPTINESS, not `isReRequest`. A plain request also
		// carries `isReRequest === false` while targeting a Secret the USER
		// picked, so deleting on that flag would destroy real credentials. A
		// Secret holding no value is worthless to keep; one holding a value is
		// never ours to remove here.
		//
		// After the status flip on purpose: if this cleanup fails, the request is
		// already revoked and the worst case is an orphan empty Secret. The other
		// order risks deleting a Secret while its request stays pending.
		$this->placeholderCleaner->removeIfUnfilled(request: $updated, expectedOwnerType: 'user', expectedOwnerId: $userId);

		$this->outbox->recordRevoked(userId: $userId, requestId: $requestId);

		return $updated;
	}//end decline()

	/**
	 * Transition a lapsed request to the terminal `expired` status.
	 *
	 * Called by the sweeper, never by a person, so there is no ownership check to
	 * make here — the caller has already selected rows by `expires_at`. What this
	 * does enforce is that only a PENDING request can lapse: a fulfilled or
	 * declined request has already reached its end state, and re-terminating it
	 * would rewrite history.
	 *
	 * Cleanup matches revoke exactly, because the keyless-placeholder invariant
	 * does not care why the request ended: an unfilled placeholder goes, a
	 * re-request's Secret and its values stay. Reusing the same helper is what
	 * keeps the two paths from drifting.
	 *
	 * @param SecretRequest $request The lapsed request
	 *
	 * @return SecretRequest|null The updated request, or null when it was not pending
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-optional-expiry
	 */
	public function expire(SecretRequest $request): ?SecretRequest {
		// Fast path only. The entity may have been loaded a whole batch ago, so this
		// check proves nothing on its own — the conditional write below is the
		// guarantee.
		if ($request->getStatus() !== SecretRequest::STATUS_PENDING) {
			return null;
		}

		// Conditional transition, not read-then-write. `QBMapper::update()` issues
		// `WHERE id = ?` with no status guard, so a recipient filling the request
		// between the job's SELECT and this write had `fulfilled` replaced by
		// `expired` — with `fulfilled_at` left set, so the requester was told their
		// request lapsed while the credential sat in their vault. If the row is no
		// longer pending we did nothing, and nothing downstream may run: no
		// placeholder delete, no audit event claiming an expiry that never happened.
		$transitioned = $this->mapper->transitionIfPending(
			requestId: $request->getId(),
			toStatus: SecretRequest::STATUS_EXPIRED
		);
		if ($transitioned === false) {
			return null;
		}

		// The write succeeded, so mirror it onto the in-memory entity for the caller
		// and for the cleanup below. Re-reading the row would only cost a query.
		$request->setStatus(SecretRequest::STATUS_EXPIRED);

		$this->placeholderCleaner->removeIfUnfilled(request: $request, expectedOwnerType: null, expectedOwnerId: null);

		$this->outbox->recordExpired(requestId: $request->getId());

		$this->logger->info(
			'Expired secret request ' . $request->getId(),
			['app' => 'keepiq']
		);

		return $request;
	}//end expire()

	/**
	 * List secret requests created by a given user.
	 *
	 * @param string $userId The Nextcloud user ID
	 *
	 * @return SecretRequest[]
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	public function listByUser(string $userId): array {
		return $this->mapper->findByCreatedBy($userId);
	}//end listByUser()

	/**
	 * List all secret requests for a given Secret — visible only to the
	 * Secret owner. Used by the Secret detail sidebar to render the
	 * "Requests" history block.
	 *
	 * @param string $secretId The Secret ID
	 * @param string $userId The requesting Nextcloud user ID
	 *
	 * @return SecretRequest[]
	 *
	 * @throws InvalidArgumentException When the Secret does not exist or
	 *                                  the caller is not its owner.
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-3.8
	 */
	public function listBySecret(string $secretId, string $userId): array {
		$this->policy->requireListableSecret(secretId: $secretId, userId: $userId);

		return $this->mapper->findBySecretId($secretId);
	}//end listBySecret()

	/**
	 * Cascade-delete all secret requests for a Secret.
	 *
	 * @param string $secretId The Secret ID
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-revoke-request
	 */
	public function deleteAllForSecret(string $secretId): void {
		$this->mapper->deleteBySecretId($secretId);
	}//end deleteAllForSecret()
}//end class
