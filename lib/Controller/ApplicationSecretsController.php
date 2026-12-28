<?php

/**
 * Keepiq Application Secrets Controller
 *
 * Bearer-authenticated machine secret-store surface for a registered
 * application. Returns the application's own secrets as the versioned
 * `doriath-machine-secret-v1` ciphertext envelope (the server never sees
 * plaintext, per ADR-003), supports name-addressable retrieval, ETag /
 * `updated_since` rotation polling, and client-encrypted write-back. The
 * Application entity is injected by JwtAuthMiddleware after the
 * Authorization header has been validated; every query is keyed by that
 * application's id so cross-vault access is structurally impossible.
 *
 * No delete route exists on this surface — deletion stays a human /
 * administrative operation (application-mgmt cascade); a compromised
 * 5-minute bearer token being able to destroy credentials is a worse
 * failure mode than being able to overwrite them (overwrites are visible
 * via updatedAt and the audit trail).
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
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

namespace OCA\Keepiq\Controller;

use DateTime;
use Exception;
use InvalidArgumentException;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\PreconditionFailedException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\MachineSecretEnvelopeServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MachineSecretResponseServiceInterface;
use OCA\Keepiq\Kernel\Contracts\SecretServiceInterface;
use OCA\Keepiq\Support\MessageResponse;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Machine secret-store API for Bearer-authenticated applications.
 *
 * Endpoints (all `#[PublicPage]` so the request reaches the controller;
 * JwtAuthMiddleware enforces the Bearer token before any handler runs):
 *
 * - `GET    /api/v1/app/secrets`               — list (optional `updated_since`).
 * - `GET    /api/v1/app/secrets/{id}`          — fetch by id (envelope, ETag/304).
 * - `GET    /api/v1/app/secrets/by-name/{name}`— fetch by name (404 / envelope / 409).
 * - `POST   /api/v1/app/secrets`               — create (client-encrypted).
 * - `PUT    /api/v1/app/secrets/{id}`          — replace ciphertext (client-encrypted;
 *                                                 If-Match → 412 on a stale ETag,
 *                                                 409 when the secret moved twice).
 *
 * Responses contain ciphertext only — the calling application decrypts
 * with its private key.
 *
 * The single-secret answer itself — lease policy, ETag/304 negotiation, the
 * retrieval audit event and the envelope body — is built by
 * MachineSecretResponseService, which three of these endpoints share.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Thin transport layer that
 *   wires the mappers, the envelope serializer, and the write service; the
 *   coupling is the controller's whole job.
 */
class ApplicationSecretsController extends ApplicationApiController {
	/**
	 * Constructor for ApplicationSecretsController.
	 *
	 * @param IRequest $request The HTTP request
	 * @param SecretMapper $secretMapper The secret mapper
	 * @param FolderMapper $folderMapper The folder mapper
	 * @param SecretServiceInterface $secretService The secret write service
	 * @param MachineSecretEnvelopeServiceInterface $envelopeService The envelope serializer
	 * @param MachineSecretResponseServiceInterface $responseService The single-secret response builder
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretMapper $secretMapper,
		private FolderMapper $folderMapper,
		private SecretServiceInterface $secretService,
		private MachineSecretEnvelopeServiceInterface $envelopeService,
		private MachineSecretResponseServiceInterface $responseService,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * List the calling application's secrets as envelopes.
	 *
	 * Accepts an optional `updated_since` (ISO 8601) query: only secrets
	 * updated strictly after that instant are returned, so a connector can
	 * detect rotated credentials with one cheap indexed call per poll.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function index(): JSONResponse {
		$application = $this->getApplication();
		if ($application === null) {
			return $this->unauthorized();
		}

		$since = null;
		$updatedSinceRaw = $this->request->getParam('updated_since');
		if ((string)$updatedSinceRaw !== '') {
			$since = $this->parseIso8601(value: (string)$updatedSinceRaw);
			if ($since === null) {
				return new JSONResponse(
					data: ['message' => 'updated_since must be a valid ISO 8601 timestamp'],
					statusCode: Http::STATUS_BAD_REQUEST
				);
			}
		}

		$secrets = $this->fetchOwnedSecrets(applicationId: $application->getId(), since: $since);

		return new JSONResponse(
			data: [
				'format' => MachineSecretEnvelopeServiceInterface::FORMAT,
				'items' => array_map(
					fn (Secret $secret) => $this->envelopeService->serialize($secret),
					$secrets
				),
				'total' => count($secrets),
			]
		);
	}//end index()

	/**
	 * The application's secrets, optionally narrowed to those updated
	 * strictly after $since. Exactly one query runs either way.
	 *
	 * @param string $applicationId The owning application's ID
	 * @param DateTime|null $since Lower bound, or null for all rows
	 *
	 * @return Secret[]
	 */
	private function fetchOwnedSecrets(string $applicationId, ?DateTime $since): array {
		if ($since !== null) {
			return $this->secretMapper->findByOwnerUpdatedSince(
				ownerType: 'application',
				ownerId: $applicationId,
				since: $since
			);
		}

		return $this->secretMapper->findByOwner(filter: new SecretListFilter(ownerType: 'application', ownerId: $applicationId));
	}//end fetchOwnedSecrets()

	/**
	 * Fetch one of the calling application's secrets by id.
	 *
	 * Returns the `doriath-machine-secret-v1` envelope with a strong ETag;
	 * an `If-None-Match` that matches yields 304 with no body. A secret
	 * owned by another vault returns the SAME 404 as a nonexistent id (no
	 * existence oracle).
	 *
	 * @param string $id The secret ID
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 304 403 404 409
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function show(string $id): JSONResponse {
		$application = $this->getApplication();
		if ($application === null) {
			return $this->unauthorized();
		}

		$secret = $this->loadOwnedOrNull(id: $id, applicationId: $application->getId());
		if ($secret === null) {
			return $this->notFound();
		}

		return $this->responseService->envelope(secret: $secret, applicationId: $application->getId());
	}//end show()

	/**
	 * Resolve one of the calling application's secrets by exact name.
	 *
	 * Exact, case-sensitive name match within the application's vault,
	 * optionally constrained by a `folder` slash-path query. Zero matches
	 * → 404; exactly one → the envelope (with ETag/304); multiple → 409
	 * with a candidate list `{id, name, folderPath, updatedAt}`. The
	 * system never silently picks one of several same-named secrets.
	 *
	 * @param string $name The exact secret name
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 304 403 404 409
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function byName(string $name): JSONResponse {
		$application = $this->getApplication();
		if ($application === null) {
			return $this->unauthorized();
		}

		$matches = $this->matchesByName(name: $name, applicationId: $application->getId());
		if ($matches === null || count($matches) === 0) {
			return $this->notFound();
		}

		if (count($matches) > 1) {
			return $this->ambiguous(matches: $matches);
		}

		return $this->responseService->envelope(secret: $matches[0], applicationId: $application->getId());
	}//end byName()

	/**
	 * Find the application's secrets with this name, honouring the optional folder filter.
	 *
	 * @param string $name          The secret name
	 * @param string $applicationId The calling application id
	 *
	 * @return Secret[]|null The matches, or null when the named folder does not exist
	 */
	private function matchesByName(string $name, string $applicationId): ?array {
		$folderPath = $this->request->getParam('folder');
		$folderId = null;
		if ((string)$folderPath !== '') {
			$folderId = $this->resolveFolderId(path: (string)$folderPath, applicationId: $applicationId);
			if ($folderId === null) {
				// Folder does not exist in this vault, so no secret can match.
				return null;
			}
		}

		return $this->secretMapper->findByName(ownerType: 'application', ownerId: $applicationId, name: $name, folderId: $folderId);
	}//end matchesByName()

	/**
	 * Build the 409 answer that lists the candidates sharing a name.
	 *
	 * @param Secret[] $matches The secrets that match
	 *
	 * @return JSONResponse The conflict response
	 */
	private function ambiguous(array $matches): JSONResponse {
		return new JSONResponse(
			data: [
				'message' => 'Multiple secrets match this name; disambiguate by folder or rename',
				'candidates' => array_map(
					fn (Secret $secret) => $this->envelopeService->candidate($secret),
					$matches
				),
			],
			statusCode: Http::STATUS_CONFLICT
		);
	}//end ambiguous()

	/**
	 * Create a secret in the calling application's vault (write-back).
	 *
	 * Accepts plaintext-safe metadata plus fields the application already
	 * encrypted with its own public certificate. The server validates the
	 * shape only — it can never inspect the plaintext.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function create(): JSONResponse {
		$application = $this->getApplication();
		if ($application === null) {
			return $this->unauthorized();
		}

		try {
			$secret = $this->secretService->createByApplication(
				data: $this->writePayload(),
				applicationId: $application->getId()
			);
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_BAD_REQUEST);
		} catch (Exception $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new JSONResponse(
			data: $this->envelopeService->serialize($secret),
			statusCode: Http::STATUS_CREATED
		);
	}//end create()

	/**
	 * Replace the ciphertext of one of the calling application's secrets.
	 *
	 * The new value arrives pre-encrypted with the application's own
	 * certificate. PUT advances updatedAt (and keyUpdatedAt when the key
	 * blob changes). A secret owned by another vault returns 404,
	 * indistinguishable from a nonexistent id. The write is locked on the
	 * version it read: a write that lands in between is kept as a version
	 * and the update is made on top of it, or, when that happens twice, the
	 * answer is 409 and nothing is written. With `If-Match` the update is
	 * written only over the version the header names (or any, for `*`);
	 * otherwise the answer is 412 with the current ETag.
	 *
	 * @param string $id The secret ID
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 304 400 403 404 409 412
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 * @spec openspec/specs/secret-store-api/spec.md#requirement-conditional-machine-write-back
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function update(string $id): JSONResponse {
		$application = $this->getApplication();
		if ($application === null) {
			return $this->unauthorized();
		}

		try {
			$secret = $this->secretService->updateByApplication(
				id: $id,
				data: $this->writePayload(),
				applicationId: $application->getId(),
				precondition: $this->ifMatch()
			);
		} catch (NotFoundException | PreconditionFailedException | StaleWriteException | InvalidArgumentException $e) {
			return $this->writeBackRefusal(error: $e);
		}

		return $this->responseService->envelope(secret: $secret, applicationId: $application->getId());
	}//end update()

	/**
	 * The answer to a refused write-back: 404 for an unknown secret, 412 with
	 * the current ETag for a failed precondition, 409 for a write that raced
	 * twice, and 400 for an invalid payload.
	 *
	 * @param NotFoundException|PreconditionFailedException|StaleWriteException|InvalidArgumentException $error The refusal
	 *
	 * @return JSONResponse
	 */
	private function writeBackRefusal(NotFoundException|PreconditionFailedException|StaleWriteException|InvalidArgumentException $error): JSONResponse {
		if ($error instanceof NotFoundException) {
			return $this->notFound();
		}

		if ($error instanceof PreconditionFailedException) {
			$response = new JSONResponse(data: ['message' => $error->getMessage()], statusCode: Http::STATUS_PRECONDITION_FAILED);
			$response->addHeader('ETag', $this->envelopeService->etag($error->getCurrent()));
			return $response;
		}

		if ($error instanceof StaleWriteException) {
			$message = 'The secret changed while it was written; read it again and retry';
			return new JSONResponse(data: ['message' => $message], statusCode: Http::STATUS_CONFLICT);
		}

		return new MessageResponse(error: $error, status: Http::STATUS_BAD_REQUEST);
	}//end writeBackRefusal()

	/**
	 * The If-Match precondition of a write-back, checked by the service on
	 * the row it reads for the write: it holds when the header names that
	 * row's strong ETag or is `*`. Without the header there is none. The
	 * service reads the row in the application's vault first, so a secret of
	 * another vault is the usual 404 and the precondition is no existence oracle.
	 *
	 * @return \Closure|null
	 *
	 * @phpstan-return (\Closure(Secret): bool)|null
	 * @psalm-return (\Closure(Secret): bool)|null
	 *
	 * @spec openspec/specs/secret-store-api/spec.md#requirement-conditional-machine-write-back
	 */
	private function ifMatch(): ?\Closure {
		$header = trim($this->request->getHeader('If-Match'));
		if ($header === '') {
			return null;
		}

		return fn (Secret $secret): bool => $this->envelopeService->ifMatchHolds(secret: $secret, header: $header);
	}//end ifMatch()

	/**
	 * Load a secret only when it is owned by the given application, else
	 * null — the caller maps null to a 404, never an existence-revealing
	 * 403.
	 *
	 * @param string $id The secret ID
	 * @param string $applicationId The owning application id
	 *
	 * @return Secret|null
	 */
	private function loadOwnedOrNull(string $id, string $applicationId): ?Secret {
		try {
			$secret = $this->secretMapper->findById($id);
		} catch (DoesNotExistException) {
			return null;
		}

		if ($secret->getOwnerType() !== 'application'
			|| $secret->getOwnerId() !== $applicationId
		) {
			return null;
		}

		return $secret;
	}//end loadOwnedOrNull()

	/**
	 * Resolve a slash-separated folder path to a folder id within the
	 * application's vault, or null when no such folder exists.
	 *
	 * @param string $path The slash-separated folder path
	 * @param string $applicationId The owning application id
	 *
	 * @return string|null
	 */
	private function resolveFolderId(string $path, string $applicationId): string|null {
		$normalized = trim($path, '/');
		if ($normalized === '') {
			return null;
		}

		$folders = $this->folderMapper->findByOwner(
			ownerType: 'application',
			ownerId: $applicationId
		);

		foreach ($folders as $folder) {
			if ($folder instanceof Folder
				&& $this->folderMapper->getPath($folder->getId()) === $normalized
			) {
				return $folder->getId();
			}
		}

		return null;
	}//end resolveFolderId()

	/**
	 * Collect the plaintext-safe metadata + ciphertext fields a write
	 * request may carry. The server treats every field opaquely. `totp` and
	 * `passkeys` are passed on only so SecretService refuses them with a 400.
	 *
	 * @return array<string,mixed>
	 */
	private function writePayload(): array {
		$payload = [];
		foreach (['name', 'url', 'typeId', 'folderId', 'key', 'login', 'additionalFields', 'totp', 'passkeys'] as $field) {
			$value = $this->request->getParam($field);
			if ($value !== null) {
				$payload[$field] = $value;
			}
		}

		return $payload;
	}//end writePayload()

	/**
	 * Parse a strict ISO 8601 timestamp, returning null on any malformed
	 * input.
	 *
	 * @param string $value The raw timestamp
	 *
	 * @return DateTime|null
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) DateTime::createFromFormat() is a
	 * named constructor on a PHP built-in: there is no instance API for
	 * format-strict parsing (an instance would already have to exist), and no
	 * Nextcloud/OCP abstraction offers one — ITimeFactory only produces "now".
	 * Wrapping one call in a bespoke adapter would be disproportionate.
	 */
	private function parseIso8601(string $value): ?DateTime {
		$parsed = DateTime::createFromFormat(DateTime::ATOM, $value);
		if ($parsed instanceof DateTime) {
			return $parsed;
		}

		// Accept the common 'Z' / fractional-second variants too.
		try {
			return new DateTime($value);
		} catch (Exception) {
			return null;
		}
	}//end parseIso8601()

	/**
	 * 401 response for a missing/invalid Bearer token (defence in depth —
	 * the middleware normally rejects first).
	 *
	 * @return JSONResponse
	 */
	private function unauthorized(): JSONResponse {
		return new JSONResponse(
			data: ['message' => 'Bearer token required'],
			statusCode: Http::STATUS_UNAUTHORIZED
		);
	}//end unauthorized()

	/**
	 * 404 response — the single shape for both nonexistent and
	 * cross-vault secrets (no existence oracle).
	 *
	 * @return JSONResponse
	 */
	private function notFound(): JSONResponse {
		return new JSONResponse(
			data: ['message' => 'Secret not found'],
			statusCode: Http::STATUS_NOT_FOUND
		);
	}//end notFound()
}//end class
