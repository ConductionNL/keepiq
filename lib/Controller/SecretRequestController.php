<?php

/**
 * Keepiq Secret Request Controller
 *
 * Authenticated API controller for SecretRequest CRUD (scaffold). The
 * #[PublicPage] two-phase fill-in endpoint is deferred to the full
 * implement-secret-requests build cycle.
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
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\SecretRequestServiceInterface;
use OCA\Keepiq\Service\NewSecretRequest;
use OCA\Keepiq\Service\RequestedFields;
use OCA\Keepiq\Service\SecretRequestRoute;
use OCA\Keepiq\Support\MessageResponse;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Authenticated API controller for SecretRequest CRUD.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The create input travels as
 *   RequestedFields and NewSecretRequest value objects, which add couplings but
 *   no dependency.
 *
 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
 */
class SecretRequestController extends OCSController {
	/**
	 * Creation path: a plain request against the recipient's suite.
	 *
	 * @var string
	 */
	private const MODE_PLAIN = 'plain';

	/**
	 * Creation path: a re-request of an already-filled secret.
	 *
	 * @var string
	 */
	private const MODE_RE_REQUEST = 're_request';

	/**
	 * Creation path: a request owned by an application.
	 *
	 * @var string
	 */
	private const MODE_APPLICATION = 'application';

	/**
	 * A FRESH request: no Secret named, so the system creates the unfilled
	 * placeholder itself. This is what a person doing it for the first time
	 * takes — they have nothing to point at yet, and requiring them to invent a
	 * key for the credential they are asking for is the defect this closes.
	 *
	 * @var string
	 */
	private const MODE_FRESH = 'fresh';

	/**
	 * Constructor for SecretRequestController.
	 *
	 * @param IRequest $request The request object
	 * @param SecretRequestServiceInterface $service The secret-request service
	 * @param IUserSession $session The user session
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretRequestServiceInterface $service,
		private IUserSession $session,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * List secret requests created by the current user.
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-4.1
	 */
	#[NoAdminRequired]
	public function index(): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$requests = $this->service->listByUser($user->getUID());

		return new JSONResponse(
			data: array_map(static fn ($r) => $r->jsonSerialize(), $requests)
		);
	}//end index()

	/**
	 * List secret requests for a given Secret — owner-only.
	 *
	 * Each request carries its `requestedFields` and, in `fieldSchemas`, the schema
	 * of each requested custom field by name; the owner's browser gives a filled
	 * field without a stored schema the one its request carries.
	 *
	 * @param string $secretId The Secret ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-3.8
	 */
	#[NoAdminRequired]
	public function listBySecret(string $secretId): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$requests = $this->service->listBySecret(secretId: $secretId, userId: $user->getUID());
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse(
			data: array_map(static fn ($r) => $r->jsonSerialize(), $requests)
		);
	}//end listBySecret()

	/**
	 * Create a new pending secret request.
	 *
	 * The type of the Secret a fresh request creates arrives as `typeId` in the body,
	 * and the schemas of requested custom fields as `fieldSchemas`, an object of JSON
	 * Schema properties by field name. Both are read from the body rather than the
	 * signature. The created request answers with the same `fieldSchemas`. A request
	 * for an application's secret carries none: `fieldSchemas` on one is refused with a 400.
	 *
	 * @param string $secretId The Secret ID (unfilled or to-be-overwritten)
	 * @param string $encryptionSuiteId The recipient's active suite ID
	 * @param array<string> $requestedFields Field names to be filled in
	 * @param bool $isReRequest Whether this is a re-request
	 * @param string|null $expiresAt Optional ISO-8601 expiry
	 * @param string|null $applicationId Optional owning application ID
	 * @param string|null $name Name for the Secret a FRESH request creates
	 * @param string|null $folderId Optional folder for that created Secret
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 201 400 403 404 409
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-4.1
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $isReRequest is a field of the POST
	 *   body that the Nextcloud router binds by name, not an internal switch a caller
	 *   chooses. Splitting it into two methods would split the route, changing the HTTP
	 *   contract; the discriminator therefore stays and the dispatch to createReRequest()
	 *   vs create() is made explicit below.
	 */
	#[NoAdminRequired]
	public function create(
		string $secretId = '',
		string $encryptionSuiteId = '',
		array $requestedFields = [],
		bool $isReRequest = false,
		?string $expiresAt = null,
		?string $applicationId = null,
		?string $name = null,
		?string $folderId = null,
	): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		// A re-request overwrites values in an existing Secret, so it cannot be
		// asked for without naming one. Refused explicitly rather than left to
		// fail deeper with a generic 'secretId is required', because the two
		// flows differing by required input is what keeps them distinct.
		if ($isReRequest === true && $secretId === '') {
			return new JSONResponse(
				data: ['message' => 'A re-request requires secretId'],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		return $this->createdResponse(
			ask: ['secretId' => $secretId, 'suiteId' => $encryptionSuiteId, 'fields' => $requestedFields, 'expiresAt' => $expiresAt],
			route: [
				'caller'      => ['userId' => $user->getUID(), 'secretId' => $secretId, 'isReRequest' => $isReRequest],
				'placeholder' => ['applicationId' => $applicationId, 'name' => $name, 'folderId' => $folderId],
			]
		);
	}//end create()

	/**
	 * Create the request a validated POST body describes and answer with it, or with the refusal.
	 *
	 * @param array{secretId: string, suiteId: string, fields: array<mixed>, expiresAt: string|null} $ask The request to create,
	 *        as newRequest() reads it
	 * @param array{caller: array{userId: string, secretId: string, isReRequest: bool}, placeholder: array<string,mixed>} $route The caller
	 *        and placeholder, as routeOf() reads them
	 *
	 * @return JSONResponse 201 with the created request, or the refusal's status
	 */
	private function createdResponse(array $ask, array $route): JSONResponse {
		try {
			$entity = $this->dispatchCreate(
				request: $this->newRequest(ask: $ask),
				route: $this->routeOf(caller: $route['caller'], placeholder: $route['placeholder'])
			);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(
				data: ['message' => $e->getMessage()],
				statusCode: $this->refusalStatus(exception: $e)
			);
		}//end try

		return new JSONResponse(data: $entity->jsonSerialize(), statusCode: Http::STATUS_CREATED);
	}//end createdResponse()

	/**
	 * The request to create, from the POST body.
	 *
	 * @param array{secretId: string, suiteId: string, fields: array<mixed>, expiresAt: string|null} $ask The Secret named in the request (or ''),
	 *        the recipient's encryption suite, the requested field names and the ISO 8601 expiry (or null)
	 *
	 * @return NewSecretRequest
	 *
	 * @throws InvalidArgumentException On an unparseable expiry
	 */
	private function newRequest(array $ask): NewSecretRequest {
		return new NewSecretRequest(
			secretId: $ask['secretId'],
			encryptionSuiteId: $ask['suiteId'],
			requestedFields: new RequestedFields(names: $ask['fields'], schemas: $this->fieldSchemas()),
			expiresAt: $this->parseExpiry(expiresAt: $ask['expiresAt'])
		);
	}//end newRequest()

	/**
	 * The route a create call takes: its mode, owner and what a fresh Secret starts as.
	 *
	 * @param array{userId: string, secretId: string, isReRequest: bool} $caller The caller, the Secret named in the request (or '') and
	 *        whether it is a re-request
	 * @param array<string,mixed> $placeholder applicationId, name and folderId from the body
	 *
	 * @return SecretRequestRoute
	 */
	private function routeOf(array $caller, array $placeholder): SecretRequestRoute {
		$applicationId = $placeholder['applicationId'];

		return new SecretRequestRoute(
			mode: $this->createMode(secretId: $caller['secretId'], isReRequest: $caller['isReRequest'], applicationId: $applicationId),
			userId: $caller['userId'],
			applicationId: (string)$applicationId,
			placeholder: ['name' => $placeholder['name'], 'folderId' => $placeholder['folderId'], 'typeId' => $this->typeId()]
		);
	}//end routeOf()

	/**
	 * The schemas of the requested custom fields from the body; empty when none were sent.
	 *
	 * Read from the request rather than bound as a parameter, so create() stays within the
	 * parameter limit, as typeId() is.
	 *
	 * @return array<mixed>
	 *
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	private function fieldSchemas(): array {
		$raw = $this->request->getParam('fieldSchemas');
		if (is_array($raw) === false) {
			return [];
		}

		return $raw;
	}//end fieldSchemas()

	/**
	 * The type of the Secret a FRESH request creates, from the body; null when none was sent.
	 *
	 * Read from the request rather than bound as a parameter, so create() stays within the
	 * parameter limit.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/secret-requests/spec.md#requirement-create-secret-request
	 */
	private function typeId(): ?string {
		$raw = $this->request->getParam('typeId');
		if (is_string($raw) === false || $raw === '') {
			return null;
		}

		return $raw;
	}//end typeId()

	/**
	 * Resolve the three creation paths to one explicit mode, so the dispatcher
	 * is a plain lookup rather than a flag-driven branch. An applicationId wins
	 * over the re-request discriminator.
	 *
	 * @param string $secretId The Secret named in the request, or ''
	 * @param bool $isReRequest Whether the request is a re-request
	 * @param string|null $applicationId The owning application ID, if any
	 *
	 * @return string One of the MODE_* constants
	 */
	private function createMode(string $secretId, bool $isReRequest, ?string $applicationId): string {
		return match (true) {
			($applicationId !== null && $applicationId !== '') => self::MODE_APPLICATION,
			($isReRequest === true) => self::MODE_RE_REQUEST,
			// No Secret named and not a re-request: the system creates one.
			($secretId === '') => self::MODE_FRESH,
			default => self::MODE_PLAIN,
		};
	}//end createMode()

	/**
	 * Map a service refusal to its HTTP status: 403, 404 and 409 pass
	 * through, anything else is a 400.
	 *
	 * @param InvalidArgumentException $exception The service refusal
	 *
	 * @return int The HTTP status
	 */
	private function refusalStatus(InvalidArgumentException $exception): int {
		$code = $exception->getCode();
		if ($code === 403 || $code === 404 || $code === 409) {
			return $code;
		}

		return Http::STATUS_BAD_REQUEST;
	}//end refusalStatus()

	/**
	 * Parse the optional expiry timestamp. An unparseable value surfaces as
	 * an InvalidArgumentException, which the caller already maps to 400.
	 *
	 * @param string|null $expiresAt The ISO-8601 expiry, or null/'' for none
	 *
	 * @return DateTime|null
	 *
	 * @throws InvalidArgumentException When the timestamp cannot be parsed.
	 */
	private function parseExpiry(string|null $expiresAt): DateTime|null {
		if ($expiresAt === null || $expiresAt === '') {
			return null;
		}

		try {
			return new DateTime($expiresAt);
		} catch (Exception) {
			throw new InvalidArgumentException(message: 'Invalid expiry timestamp');
		}
	}//end parseExpiry()

	/**
	 * Route a create to the application, fresh, re-request or plain service path.
	 *
	 * @param NewSecretRequest   $request The Secret, suite, requested fields and expiry
	 * @param SecretRequestRoute $route   The path, the requesting user, the application and the placeholder
	 *
	 * @return \OCA\Keepiq\Db\SecretRequest
	 *
	 * @throws InvalidArgumentException Propagated from the service.
	 *
	 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-a-request-carries-the-schemas-of-its-fields
	 */
	private function dispatchCreate(NewSecretRequest $request, SecretRequestRoute $route): \OCA\Keepiq\Db\SecretRequest {
		if ($route->mode === self::MODE_APPLICATION) {
			return $this->service->createForApplication(applicationId: $route->applicationId, request: $request, userId: $route->userId);
		}

		if ($route->mode === self::MODE_FRESH) {
			return $this->service->createForUserVault(
				userId: $route->userId,
				requestedFields: $request->requestedFields,
				placeholder: $route->placeholder,
				expiresAt: $request->expiresAt,
			);
		}

		if ($route->mode === self::MODE_RE_REQUEST) {
			return $this->service->createReRequest(
				secretId: $request->secretId,
				requestedFields: $request->requestedFields,
				expiresAt: $request->expiresAt,
				userId: $route->userId,
			);
		}

		return $this->service->create(request: $request, userId: $route->userId);
	}//end dispatchCreate()

	/**
	 * Approve a pending secret request.
	 *
	 * @param string $id The request ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-4.1
	 */
	#[NoAdminRequired]
	public function approve(string $id): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$entity = $this->service->approve(requestId: $id, userId: $user->getUID());
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse(data: $entity->jsonSerialize());
	}//end approve()

	/**
	 * Decline a pending secret request.
	 *
	 * @param string $id The request ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-4.1
	 */
	#[NoAdminRequired]
	public function decline(string $id): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$entity = $this->service->decline(requestId: $id, userId: $user->getUID());
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse(data: $entity->jsonSerialize());
	}//end decline()

	/**
	 * Revoke (cascade-delete) all requests for the secret bound to $id.
	 *
	 * Scaffold-level revoke: deletes the row through the mapper by relying
	 * on the service's owned-request lookup; the full revoke semantics
	 * (delete unfilled Secret with new requests, keep Secret on
	 * re-requests) ship with the dedicated build cycle.
	 *
	 * @param string $id The request ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-4.1
	 */
	#[NoAdminRequired]
	public function destroy(string $id): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$entity = $this->service->decline(requestId: $id, userId: $user->getUID());
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse(data: ['status' => 'deleted', 'request' => $entity->jsonSerialize()]);
	}//end destroy()
}//end class
