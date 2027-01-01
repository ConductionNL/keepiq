<?php

/**
 * Keepiq Secret Update Controller
 *
 * `PUT /api/v1/secrets/{id}`: a partial update of one secret. Encrypted fields
 * are passed through as ciphertext; the server never decrypts them (ADR-003).
 * An offline edit names the version it was made from (`baseUpdatedAt`); when
 * the secret changed since, nothing is written and the answer is 409 with
 * the current row (offline-edit-queue). An update without a base tries once
 * more when a save lands while it is processed.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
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
use OCA\Keepiq\Exception\ShareSaveRequiredException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Exception\WriteLockedException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\SecretUrlService;
use OCA\Keepiq\Kernel\Contracts\SecretServiceInterface;
use OCA\Keepiq\Service\PrivilegedAccess\PrivilegedCopyGate;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;
use Throwable;

/**
 * Updates one secret.
 *
 * @spec openspec/specs/secrets/spec.md#requirement-update-secret
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Thin transport layer: each
 *   type is a request, a response or a refusal it maps to a status, and the
 *   extra website addresses of a login (vault-website-addresses) add one.
 */
class SecretUpdateController extends OCSController {
	/**
	 * HTTP 423 Locked status code.
	 *
	 * @var int
	 */
	private const STATUS_LOCKED = 423;

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request object
	 * @param SecretServiceInterface $secretService The secret service
	 * @param IUserSession $userSession The user session
	 * @param SecretUrlService|null $urls The extra website addresses of a login
	 * @param PrivilegedCopyGate|null $privilegedGate Withholds a privileged copy outside its approved window
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretServiceInterface $secretService,
		private IUserSession $userSession,
		private ?SecretUrlService $urls = null,
		private ?PrivilegedCopyGate $privilegedGate = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Update a secret. Only the fields present in the request change: `name`,
	 * `url`, `typeId`, `folderId`, the ciphertext `key`, `login`, `additionalFields`,
	 * `totp` and `passkeys`, plus `mergedPending` (request-filled blobs the client merged, keepiq#750)
	 * and `baseUpdatedAt` (the version an offline edit was made from).
	 * A field the request leaves out keeps its stored value, and an empty string clears it.
	 * A JSON null counts as left out, as Nextcloud's getParam() reads it.
	 * A value change of a shared secret answers 409 `share_save_required`: it
	 * goes through the share-save, which writes every copy (keepiq#1300).
	 *
	 * @param string $id The secret ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409 423
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-update-secret
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-value-change-of-a-shared-secret-goes-through-the-share-save
	 */
	#[NoAdminRequired]
	public function update(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$data = $this->updatedData(id: $id, userId: $user->getUID());
		} catch (
			StaleWriteException | ShareSaveRequiredException | NotFoundException
			| ForbiddenException | WriteLockedException | InvalidArgumentException $e
		) {
			return $this->refusal(exception: $e, userId: $user->getUID());
		}//end try

		return new JSONResponse(data: $data);
	}//end update()

	/**
	 * The response of an update that was refused, by the kind of refusal.
	 *
	 * @param Throwable $exception The refusal
	 * @param string    $userId    The requesting user
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-update-secret
	 */
	private function refusal(Throwable $exception, string $userId): JSONResponse {
		if ($exception instanceof StaleWriteException) {
			return $this->staleWrite(exception: $exception, userId: $userId);
		}

		if ($exception instanceof ShareSaveRequiredException) {
			$code = ShareSaveRequiredException::CODE;
			return new JSONResponse(data: ['error' => $code, 'code' => $code, 'message' => $exception->getMessage()], statusCode: Http::STATUS_CONFLICT);
		}

		if ($exception instanceof ForbiddenException) {
			return $this->forbidden(exception: $exception);
		}

		return $this->plainRefusal(exception: $exception);
	}//end refusal()

	/**
	 * The conflict response of a write against a newer server copy, with that copy.
	 *
	 * @param StaleWriteException $exception The refusal
	 * @param string              $userId    The requesting user
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	private function staleWrite(StaleWriteException $exception, string $userId): JSONResponse {
		return new JSONResponse(
			data: ['message' => $exception->getMessage(), 'current' => $this->serialised(secret: $exception->getCurrent(), userId: $userId)],
			statusCode: Http::STATUS_CONFLICT
		);
	}//end staleWrite()

	/**
	 * The response of a refusal that carries only its message.
	 *
	 * @param Throwable $exception The refusal
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-update-secret
	 */
	private function plainRefusal(Throwable $exception): JSONResponse {
		$status = Http::STATUS_BAD_REQUEST;
		if ($exception instanceof NotFoundException) {
			$status = Http::STATUS_NOT_FOUND;
		}

		if ($exception instanceof WriteLockedException) {
			$status = self::STATUS_LOCKED;
		}

		return new JSONResponse(data: ['message' => $exception->getMessage()], statusCode: $status);
	}//end plainRefusal()

	/**
	 * Apply the requested changes and return the serialised secret.
	 *
	 * @param string $id     The secret ID
	 * @param string $userId The requesting user
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-update-secret
	 */
	private function updatedData(string $id, string $userId): array {
		// The extra addresses are checked before anything is written (vault-website-addresses).
		$extraUrls = $this->extraUrls(id: $id, userId: $userId);
		$secret = $this->updateOnCurrent(id: $id, changes: $this->requestedChanges(), userId: $userId);
		// A privileged copy outside its window is returned without its
		// ciphertext (capability-requirements-from-the-matrix 3.1).
		return $this->withExtraUrls(
			data: $this->serialised(secret: $secret, userId: $userId),
			secret: $secret,
			userId: $userId,
			extraUrls: $extraUrls
		);
	}//end updatedData()

	/**
	 * The 403 of a refused update. A vault policy refusal carries its code
	 * (admin-vault-policies D4).
	 *
	 * @param ForbiddenException $exception The refusal
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-update-secret
	 */
	private function forbidden(ForbiddenException $exception): JSONResponse {
		$body = ['message' => $exception->getMessage()];
		if ($exception->policyCode() !== null) {
			$body['code'] = $exception->policyCode();
		}

		return new JSONResponse(data: $body, statusCode: Http::STATUS_FORBIDDEN);
	}//end forbidden()

	/**
	 * The extra addresses the request carries, normalised, or null when it
	 * carries none. Only the owner of a login changes them; a recipient's
	 * copy is refused before the update writes anything.
	 *
	 * @param string $id     The secret ID
	 * @param string $userId The requesting user
	 *
	 * @return list<string>|null
	 *
	 * @throws InvalidArgumentException When the list cannot be stored
	 * @throws ForbiddenException When the login is not the caller's own
	 * @throws NotFoundException When the secret does not exist
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function extraUrls(string $id, string $userId): array|null {
		$urls = $this->request->getParam('additionalUrls');
		if ($urls === null || $this->urls === null) {
			return null;
		}

		$list = $this->urls->normalise(urls: $urls);
		$this->assertOwnLogin(id: $id, userId: $userId);

		return $list;
	}//end extraUrls()

	/**
	 * Refuse unless the secret is a login the caller owns as a user.
	 *
	 * @param string $id     The secret ID
	 * @param string $userId The requesting user
	 *
	 * @return void
	 *
	 * @throws ForbiddenException When the login is not the caller's own
	 * @throws NotFoundException When the secret does not exist
	 */
	private function assertOwnLogin(string $id, string $userId): void {
		$secret = $this->secretService->get($id, $userId);
		if ($secret->getOwnerType() !== 'user' || $secret->getOwnerId() !== $userId) {
			throw new ForbiddenException(message: 'Only the owner of a login changes its addresses');
		}
	}//end assertOwnLogin()

	/**
	 * Store the extra addresses the request carries and add them to the
	 * returned row. Without them, the row is returned as it is.
	 *
	 * @param array<string,mixed> $data      The row as it is returned
	 * @param Secret              $secret    The updated secret
	 * @param string              $userId    The requesting user
	 * @param list<string>|null   $extraUrls The normalised extra addresses, or null when the request carries none
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function withExtraUrls(array $data, Secret $secret, string $userId, ?array $extraUrls): array {
		if ($extraUrls !== null && $this->urls !== null) {
			$data['additionalUrls'] = $this->urls->replace(secret: $secret, userId: $userId, urls: $extraUrls);
		}

		return $data;
	}//end withExtraUrls()

	/**
	 * Run the update. One with a base is refused at once when the secret
	 * moved on. One without a base is refused only by a save that lands
	 * between the server's read and its write; it runs once more on the row
	 * as it is now, which keeps that save as a version, and a second
	 * refusal stands.
	 *
	 * @param string $id The secret ID
	 * @param array<string,mixed> $changes The changes the request carries
	 * @param string $userId The requesting Nextcloud user ID
	 *
	 * @return Secret
	 *
	 * @throws StaleWriteException When the secret moved on from the base, or twice during the update
	 * @throws ShareSaveRequiredException When a value change must go through the share-save
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-value-change-of-a-shared-secret-goes-through-the-share-save
	 */
	private function updateOnCurrent(string $id, array $changes, string $userId): Secret {
		try {
			return $this->secretService->updateAlone(id: $id, data: $changes, userId: $userId);
		} catch (StaleWriteException $e) {
			if (array_key_exists('baseUpdatedAt', $changes) === true) {
				throw $e;
			}

			return $this->secretService->updateAlone(id: $id, data: $changes, userId: $userId);
		}
	}//end updateOnCurrent()

	/**
	 * The changes the request carries: each updatable field that is present
	 * (an empty string clears it; getParam() reads a JSON null as absent), and
	 * the merge count and base version when given.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-update-secret
	 */
	private function requestedChanges(): array {
		$data = array_merge($this->presentFields(), $this->mergeFlags());

		$baseUpdatedAt = $this->request->getParam('baseUpdatedAt');
		if ($baseUpdatedAt !== null && $baseUpdatedAt !== '') {
			$data['baseUpdatedAt'] = (string)$baseUpdatedAt;
		}

		return $data;
	}//end requestedChanges()

	/**
	 * Each updatable field the request carries, as a string (an empty string
	 * clears it; getParam() reads a JSON null as absent).
	 *
	 * @return array<string,string>
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-update-secret
	 */
	private function presentFields(): array {
		$data = [];
		foreach (SecretServiceInterface::UPDATABLE_FIELDS as $field) {
			$value = $this->request->getParam($field, '__unset__');
			if ($value !== '__unset__') {
				$data[$field] = (string)$value;
			}
		}

		return $data;
	}//end presentFields()

	/**
	 * The merge count and the re-prompt flag, when the request gives them.
	 *
	 * @return array<string,int|bool>
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-update-secret
	 */
	private function mergeFlags(): array {
		$data = [];
		$mergedPending = $this->request->getParam('mergedPending');
		if ($mergedPending !== null) {
			$data['mergedPending'] = (int)$mergedPending;
		}

		// The re-prompt flag is a boolean, not a string field (crypto-item-reprompt D1).
		$reprompt = $this->request->getParam('reprompt');
		if ($reprompt !== null) {
			$data['reprompt'] = filter_var($reprompt, FILTER_VALIDATE_BOOLEAN);
		}

		return $data;
	}//end mergeFlags()

	/**
	 * A row as it is returned to the caller: without its ciphertext when it
	 * is a privileged copy outside its approved window.
	 *
	 * @param Secret $secret The row
	 * @param string $userId The caller
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-use-of-a-privileged-login-needs-an-approved-time-window
	 */
	private function serialised(Secret $secret, string $userId): array {
		return $this->privilegedGate?->serialisedFor(secret: $secret, userId: $userId) ?? $secret->jsonSerialize();
	}//end serialised()
}//end class
