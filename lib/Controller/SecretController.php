<?php

/**
 * Keepiq Secret Controller
 *
 * Authenticated API controller for Secret CRUD, listing (paginated,
 * filtered, sorted) and fuzzy search. Encrypted fields are passed through
 * as ciphertext — the server never decrypts them (ADR-003).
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

use InvalidArgumentException;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\SuiteBlockedException;
use OCA\Keepiq\Exception\WriteLockedException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\SecretServiceInterface;
use OCA\Keepiq\Service\Passwork\PassworkSyncMaps;
use OCA\Keepiq\Service\SecretListQuery;
use OCA\Keepiq\Service\SecretUrlService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Authenticated API controller for Secret CRUD.
 *
 * Its 403 refusals leave as 428 with the policy code as `error`: Nextcloud's
 * OCSMiddleware would turn a 403 of an OCSController into an HTTP 200 OCS
 * envelope, so OcsRefusalMiddleware re-statuses it first.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Thin transport layer: each
 *   type is a request, a response or a refusal it maps to a status, and the
 *   extra website addresses of a login (vault-website-addresses) add one.
 */
class SecretController extends OCSController {
	/**
	 * HTTP 423 Locked status code.
	 *
	 * @var int
	 */
	private const STATUS_LOCKED = 423;

	/**
	 * Constructor for SecretController.
	 *
	 * @param IRequest $request The request object
	 * @param SecretServiceInterface $secretService The secret service
	 * @param IUserSession $userSession The user session
	 * @param SecretUrlService|null $urls The extra website addresses of a login
	 * @param PassworkSyncMaps|null $passworkMaps Which secrets came from Passwork
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretServiceInterface $secretService,
		private IUserSession $userSession,
		private ?SecretUrlService $urls = null,
		private ?PassworkSyncMaps $passworkMaps = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Resolve the current user's UID or return null.
	 *
	 * @return string|null
	 */
	private function uid(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		return $user->getUID();
	}//end uid()

	/**
	 * List or search the current user's secrets.
	 *
	 * The list is paged by `page` (1-based) and `limit`. `limit` is at most
	 * 100: a larger value answers 100 items, and 0 or less answers the
	 * default of 50. The answer's `limit` field is the page size actually
	 * used. There is no `offset` parameter: read the next page with `page`.
	 *
	 * @param string|null $folderId Filter by folder (omit = all)
	 * @param string|null $search Fuzzy search term
	 * @param string|null $sort Sort column
	 * @param string $direction Sort direction (asc/desc)
	 * @param int $page Page number (1-based)
	 * @param int $limit Items per page, 1 to 100 (capped at 100)
	 * @param string|null $typeId Filter by secret-type ID (omit = all types)
	 * @param string $state live (default), trashed, archived or kept (live and archived)
	 * @param string|null $favourite '1' or 'true' for only the user's starred secrets
	 * @param string|null $tag Only secrets the user tagged with this tag
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.1
	 * @spec openspec/changes/passkey-item-type/specs/passkey-item-type/spec.md#requirement-passkey-listing-filtering-and-site-associated-presentation
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-favourite-items-per-holder
	 *
	 * @no-admin-idor-exempt Reads no object by a caller-chosen id: `folderId` only narrows a listing that is
	 *   already scoped to the session user's own secrets (SecretService::list() filters by that user id).
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) The parameters are the
	 *   route's query string, bound by the framework one by one.
	 */
	#[NoAdminRequired]
	public function index(
		?string $folderId = null,
		?string $search = null,
		?string $sort = null,
		string $direction = 'asc',
		int $page = 1,
		int $limit = SecretServiceInterface::DEFAULT_LIMIT,
		?string $typeId = null,
		string $state = 'live',
		?string $favourite = null,
		?string $tag = null,
	): JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$query = (new SecretListQuery())->ofRoute(route: compact('folderId', 'sort', 'direction', 'page', 'limit', 'typeId', 'state', 'favourite', 'tag'));
			$result = $this->secretService->list(userId: $userId, query: $query);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

		$result = $this->searchLive(listing: ['userId' => $userId, 'search' => $search, 'query' => $query], result: $result);

		return new JSONResponse(data: $this->withExtraUrls(result: $result));
	}//end index()

	/**
	 * Narrow a live list to the secrets matching a search term; other states and empty terms keep the list.
	 *
	 * @param array{userId: string, search: string|null, query: SecretListQuery} $listing The user listing, the fuzzy search term (if any)
	 *        and the list query; only a live state is searched.
	 * @param array                                                               $result  The unfiltered list answer.
	 *
	 * @return array The list answer, searched when it applies.
	 */
	private function searchLive(array $listing, array $result): array {
		$search = $listing['search'];
		if ($listing['query']->state !== 'live' || $search === null || trim($search) === '') {
			return $result;
		}

		return $this->secretService->search(userId: $listing['userId'], term: $search, query: $listing['query']);
	}//end searchLive()

	/**
	 * A list answer with each row's extra website addresses, so the vault
	 * export and the detail views have them without one request per row.
	 *
	 * @param array<string,mixed> $result The list answer
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function withExtraUrls(array $result): array {
		if ($this->urls === null || is_array($result['items'] ?? null) === false) {
			return $result;
		}

		$items = $this->urls->withUrls(items: array_values($result['items']));
		$result['items'] = $this->passworkMaps?->withOrigin(items: $items) ?? $items;
		return $result;
	}//end withExtraUrls()


	/**
	 * Get a single secret (returns encrypted blobs; never decrypts).
	 *
	 * @param string $id The secret ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 403 404
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.1
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
	 */
	#[NoAdminRequired]
	public function show(string $id): JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return $this->shownResponse(id: $id, userId: $userId);
	}//end show()

	/**
	 * The secret a signed-in user reads, or the refusal: 404 when it does not exist, 403 when it is not theirs to read.
	 *
	 * @param string $id     The secret ID
	 * @param string $userId The reading user
	 *
	 * @return JSONResponse
	 */
	private function shownResponse(string $id, string $userId): JSONResponse {
		try {
			$secret = $this->secretService->get($id, $userId);
		} catch (NotFoundException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_NOT_FOUND);
		} catch (ForbiddenException|SuiteBlockedException $e) {
			// A privileged copy outside its window carries a code, so the
			// client offers to ask for access (capability-requirements-from-the-matrix 3.1).
			return $this->forbidden(exception: $e);
		}

		return new JSONResponse(data: $this->shownData(secret: $secret, userId: $userId));
	}//end shownResponse()

	/**
	 * The secret as the edit dialog reads it: its holder's tags and website addresses ride along.
	 *
	 * @param Secret $secret The secret
	 * @param string $userId The viewing user
	 *
	 * @return array<string, mixed>
	 */
	private function shownData(Secret $secret, string $userId): array {
		// The holder's tags ride along for the edit dialog (vault-favourites-tags-and-last-used).
		$data   = $secret->jsonSerialize();
		$tagged = $this->secretService->withTags([$data], $userId);
		$data   = ($tagged[0] ?? $data);
		if ($this->urls !== null) {
			$data = $this->urls->withUrls([$data])[0];
		}

		return $data;
	}//end shownData()

	/**
	 * Create a secret. The key, login, additionalFields, totp and passkeys arrive as ciphertext.
	 *
	 * @param string $name The plaintext name
	 * @param string $key The RSA-encrypted key blob (base64)
	 * @param string|null $url The plaintext URL
	 * @param string|null $typeId The type ID (null = login default)
	 * @param string|null $folderId The folder ID (null = root)
	 * @param string|null $login The RSA-encrypted login blob
	 * @param string|null $additionalFields The RSA-encrypted additional fields blob
	 * @param string|null $ownerType The owner type (null = user; 'application' for app-owned)
	 * @param string|null $ownerId The owner ID (required when ownerType=application)
	 * @param string|null $totp The RSA-encrypted TOTP seed blob; refused for an application-owned secret
	 * @param string|null $passkeys The RSA-encrypted passkeys blob; refused for an application-owned secret
	 * @param bool        $reprompt Whether to ask for the master password again before the item is shown or filled
	 * @param mixed $additionalUrls Up to 20 extra plain-text website addresses (vault-website-addresses); not for an application-owned secret
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 423
	 *
	 * @spec openspec/changes/implement-secrets/tasks.md#task-4.1
	 * @spec openspec/changes/archive/2026-11-17-crypto-item-reprompt/tasks.md#task-1.1
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) The parameters are the
	 *   route's request body, bound by the framework one by one.
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $reprompt is a request body
	 *   field; only a flagged create carries it to the item.
	 */
	#[NoAdminRequired]
	public function create(
		?string $name = null,
		?string $key = null,
		?string $url = null,
		?string $typeId = null,
		?string $folderId = null,
		?string $login = null,
		?string $additionalFields = null,
		?string $ownerType = null,
		?string $ownerId = null,
		?string $totp = null,
		?string $passkeys = null,
		bool $reprompt = false,
		mixed $additionalUrls = null,
	): JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$body = compact(
			'name',
			'key',
			'url',
			'typeId',
			'folderId',
			'login',
			'additionalFields',
			'ownerType',
			'ownerId',
			'totp',
			'passkeys',
			'reprompt',
			'additionalUrls'
		);

		try {
			$data = $this->createdData(body: $body, userId: $userId);
		} catch (NotFoundException|ForbiddenException|SuiteBlockedException|WriteLockedException|InvalidArgumentException $e) {
			return $this->createFailure(exception: $e);
		}//end try

		return new JSONResponse(data: $data, statusCode: Http::STATUS_CREATED);
	}//end create()

	/**
	 * Map a refused create to its response.
	 *
	 * @param NotFoundException|ForbiddenException|SuiteBlockedException|WriteLockedException|InvalidArgumentException $exception The refusal
	 *
	 * @return JSONResponse
	 */
	private function createFailure(
		NotFoundException|ForbiddenException|SuiteBlockedException|WriteLockedException|InvalidArgumentException $exception
	): JSONResponse {
		// ForbiddenException: the folder belongs to another user (keepiq#795), or a vault policy refused the write (admin-vault-policies D4).
		if ($exception instanceof ForbiddenException || $exception instanceof SuiteBlockedException) {
			return $this->forbidden(exception: $exception);
		}

		// NotFoundException: the folder named in the request does not exist (keepiq#795).
		$status = match (true) {
			$exception instanceof NotFoundException => Http::STATUS_NOT_FOUND,
			$exception instanceof WriteLockedException => self::STATUS_LOCKED,
			default => Http::STATUS_BAD_REQUEST,
		};

		return new JSONResponse(data: ['message' => $exception->getMessage()], statusCode: $status);
	}//end createFailure()

	/**
	 * Create the secret a request body describes and return its response data.
	 *
	 * @param array<string,mixed> $body   The create request body, keyed by parameter name
	 * @param string              $userId The writing user
	 *
	 * @return array<string,mixed>
	 *
	 * @throws InvalidArgumentException When a required parameter is absent or the payload is refused
	 * @throws NotFoundException When the named folder does not exist
	 * @throws ForbiddenException When the folder belongs to another user or a vault policy refuses the write
	 * @throws SuiteBlockedException When the owner has no active suite
	 * @throws WriteLockedException When a compromise-recovery migration is in progress
	 */
	private function createdData(array $body, string $userId): array {
		$this->assertCreatable(name: $body['name'], key: $body['key'], ownerType: $body['ownerType'], ownerId: $body['ownerId']);
		$extraUrls = $this->extraUrls(urls: $body['additionalUrls'], ownerType: $body['ownerType']);

		$payload = $this->encryptedPayload(body: $body);
		$secret  = $this->createOwnedSecret(ownerType: $body['ownerType'], ownerId: (string)$body['ownerId'], data: $payload, userId: $userId);
		$data    = $secret->jsonSerialize();
		if ($extraUrls !== null && $this->urls !== null) {
			$data['additionalUrls'] = $this->urls->replace(secret: $secret, userId: $userId, urls: $extraUrls);
		}

		return $data;
	}//end createdData()

	/**
	 * The ciphertext fields of a create body; only a flagged create carries reprompt (crypto-item-reprompt D1).
	 *
	 * @param array<string,mixed> $body The create request body
	 *
	 * @return array<string,mixed>
	 */
	private function encryptedPayload(array $body): array {
		$keys  = ['name', 'key', 'url', 'typeId', 'folderId', 'login', 'additionalFields', 'totp', 'passkeys'];
		$input = array_intersect_key($body, array_flip($keys));
		if ($body['reprompt'] === true) {
			$input['reprompt'] = true;
		}

		return $input;
	}//end encryptedPayload()

	/**
	 * The extra addresses a create carries, normalised, or null when it carries none.
	 *
	 * @param mixed       $urls      The `additionalUrls` of the request
	 * @param string|null $ownerType The owner type ('application' or null/user)
	 *
	 * @return list<string>|null
	 *
	 * @throws InvalidArgumentException When the list cannot be stored, or names addresses for an application-owned secret
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function extraUrls(mixed $urls, string|null $ownerType): array|null {
		if ($urls === null || $this->urls === null) {
			return null;
		}

		if ($ownerType === 'application') {
			throw new InvalidArgumentException(message: 'additionalUrls is not accepted for an application-owned secret');
		}

		return $this->urls->normalise(urls: $urls);
	}//end extraUrls()

	/**
	 * Validate the required create params HERE so a missing body returns 400,
	 * not a 500 from the framework dispatcher failing to bind non-nullable
	 * arguments. Both rejections surface as InvalidArgumentException, which
	 * the caller already maps to 400.
	 *
	 * @param string|null $name The secret name
	 * @param string|null $key The client-encrypted key blob
	 * @param string|null $ownerType The owner type ('application' or null/user)
	 * @param string|null $ownerId The owning application's ID
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a required parameter is absent.
	 */
	private function assertCreatable(?string $name, ?string $key, ?string $ownerType, ?string $ownerId): void {
		$this->assertNameAndKey(name: $name, key: $key);
		$this->assertApplicationOwner(ownerType: $ownerType, ownerId: $ownerId);
	}//end assertCreatable()

	/**
	 * A secret needs a name and a client-encrypted key.
	 *
	 * @param string|null $name The secret name
	 * @param string|null $key The client-encrypted key blob
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When either is blank.
	 */
	private function assertNameAndKey(?string $name, ?string $key): void {
		if ($this->isBlank(value: $name) === true || $this->isBlank(value: $key) === true) {
			throw new InvalidArgumentException(
				message: 'Missing required parameters: name and key are required'
			);
		}
	}//end assertNameAndKey()

	/**
	 * An application-owned secret names its owning application.
	 *
	 * @param string|null $ownerType The owner type ('application' or null/user)
	 * @param string|null $ownerId The owning application's ID
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the owner is an application without an ID.
	 */
	private function assertApplicationOwner(?string $ownerType, ?string $ownerId): void {
		if ($ownerType === 'application' && $this->isBlank(value: $ownerId) === true) {
			throw new InvalidArgumentException(message: 'ownerId is required when ownerType=application');
		}
	}//end assertApplicationOwner()

	/**
	 * Whether a request value is absent or an empty string.
	 *
	 * @param string|null $value The request value
	 *
	 * @return bool
	 */
	private function isBlank(?string $value): bool {
		return $value === null || $value === '';
	}//end isBlank()

	/**
	 * Route a create to the application-owned or user-owned service path.
	 * The caller has already rejected an application create without an
	 * ownerId, so $ownerId is non-empty whenever it is read here.
	 *
	 * @param string|null $ownerType The owner type ('application' or null/user)
	 * @param string $ownerId The owning application's ID
	 * @param array<string,mixed> $data The encrypted payload
	 * @param string $userId The writing user
	 *
	 * @return \OCA\Keepiq\Db\Secret
	 *
	 * @throws InvalidArgumentException When an application-owned secret is sent a totp or passkeys value, or a field is missing
	 * @throws NotFoundException When the named folder does not exist
	 * @throws ForbiddenException When the folder belongs to another user or a vault policy refuses the write
	 * @throws SuiteBlockedException When the owner has no active suite
	 * @throws WriteLockedException When a compromise-recovery migration is in progress
	 */
	private function createOwnedSecret(
		?string $ownerType,
		string $ownerId,
		array $data,
		string $userId,
	): \OCA\Keepiq\Db\Secret {
		if ($ownerType === 'application') {
			return $this->secretService->createForApplication(
				data: $data,
				applicationId: $ownerId,
				writingUserId: $userId,
			);
		}

		return $this->secretService->create($data, $userId);
	}//end createOwnedSecret()

	/**
	 * A 403 for a refused write, with the policy code when a vault policy
	 * refused it (admin-vault-policies D4).
	 *
	 * @param ForbiddenException|SuiteBlockedException $exception The refusal
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/vault-policies/spec.md#requirement-work-logins-are-kept-in-team-folders
	 */
	private function forbidden(ForbiddenException|SuiteBlockedException $exception): JSONResponse {
		$data = ['message' => $exception->getMessage()];
		if ($exception instanceof ForbiddenException && $exception->policyCode() !== null) {
			$data['code'] = $exception->policyCode();
		}

		return new JSONResponse(data: $data, statusCode: Http::STATUS_FORBIDDEN);
	}//end forbidden()
}//end class
