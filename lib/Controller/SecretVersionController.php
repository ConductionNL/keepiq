<?php

/**
 * Keepiq Secret Version Controller
 *
 * Authenticated API controller for secret version history
 * (secret-version-history §6.1): metadata list, single-version blob read
 * (client-side decrypt), and restore. All methods #[NoAdminRequired];
 * per-object authorization in SecretVersionService bodies with no
 * existence oracle for inaccessible secrets.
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
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\PrivilegedAccessRequiredException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\ShareSaveRequiredException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\SecretVersionServiceInterface;
use OCA\Keepiq\Support\MessageResponse;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Authenticated API controller for version history.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Each refusal a restore can
 *   meet is an exception of its own, mapped to its own answer here.
 */
class SecretVersionController extends OCSController {
	/**
	 * Constructor for SecretVersionController.
	 *
	 * @param IRequest $request The request object
	 * @param SecretVersionServiceInterface $versionService The version service
	 * @param IUserSession $userSession The user session
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretVersionServiceInterface $versionService,
		private IUserSession $userSession,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Resolve the session user ID or null when unauthenticated.
	 *
	 * @return string|null
	 */
	private function sessionUserId(): ?string {
		return $this->userSession->getUser()?->getUID();
	}//end sessionUserId()

	/**
	 * List a secret's versions (metadata only, newest first).
	 *
	 * @param string $secretId The secret UUID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/secret-version-history/spec.md#requirement-list-view-and-restore-versions
	 */
	#[NoAdminRequired]
	public function index(string $secretId): JSONResponse {
		$userId = $this->sessionUserId();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return new JSONResponse(
			data: array_map(
				static fn ($version) => $version->jsonSerialize(),
				$this->versionService->list(secretId: $secretId, userId: $userId)
			)
		);
	}//end index()

	/**
	 * One version WITH ciphertext blobs for client-side decrypt.
	 *
	 * @param string $id The version UUID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 403 404
	 *
	 * @spec openspec/specs/secret-version-history/spec.md#requirement-list-view-and-restore-versions
	 */
	#[NoAdminRequired]
	public function show(string $id): JSONResponse {
		$userId = $this->sessionUserId();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$version = $this->versionService->getVersion(versionId: $id, userId: $userId);
		} catch (PrivilegedAccessRequiredException $exception) {
			// A privileged copy outside its window carries a code, so the
			// client offers to ask for access (capability-requirements-from-the-matrix 3.1).
			return new JSONResponse(
				data: ['message' => $exception->getMessage(), 'code' => $exception->policyCode()],
				statusCode: Http::STATUS_FORBIDDEN
			);
		} catch (InvalidArgumentException $exception) {
			$status = Http::STATUS_NOT_FOUND;
			if (str_contains($exception->getMessage(), 'locked') === true) {
				$status = Http::STATUS_FORBIDDEN;
			}

			return new JSONResponse(data: ['message' => $exception->getMessage()], statusCode: $status);
		}

		return new JSONResponse(data: $version->jsonSerializeWithBlobs());
	}//end show()

	/**
	 * Restore a version onto this one row. The web app restores through
	 * share-save (`restoredFrom`). A copy whose holder may not write its
	 * source is view-only and its restore is refused, and a restore that
	 * changes the value of a shared secret answers 409 `share_save_required`.
	 *
	 * @param string $id The version UUID
	 * @param string|null $baseUpdatedAt The head version the restore was chosen on
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/specs/secret-version-history/spec.md#requirement-list-view-and-restore-versions
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-value-change-of-a-shared-secret-goes-through-the-share-save
	 */
	#[NoAdminRequired]
	public function restore(string $id, ?string $baseUpdatedAt = null): JSONResponse {
		$userId = $this->sessionUserId();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$secret = $this->versionService->restore(versionId: $id, userId: $userId, baseUpdatedAt: $baseUpdatedAt);
		} catch (StaleWriteException | ShareSaveRequiredException | ForbiddenException $exception) {
			return $this->refusedWriteAnswer(exception: $exception);
		} catch (NotFoundException | InvalidArgumentException $exception) {
			$status = Http::STATUS_BAD_REQUEST;
			if ($exception instanceof NotFoundException) {
				$status = Http::STATUS_NOT_FOUND;
			}

			return new MessageResponse(error: $exception, status: $status);
		}//end try

		return new JSONResponse(data: $secret->jsonSerialize());
	}//end restore()

	/**
	 * The answer for a restore the write rules refused: 409 for a stale head or a value change that
	 * must go through the share save, 403 for a forbidden one.
	 *
	 * @param StaleWriteException|ShareSaveRequiredException|ForbiddenException $exception What the restore refused with.
	 *
	 * @return JSONResponse
	 */
	private function refusedWriteAnswer(StaleWriteException|ShareSaveRequiredException|ForbiddenException $exception): JSONResponse {
		if ($exception instanceof StaleWriteException) {
			return new JSONResponse(
				data: ['message' => $exception->getMessage(), 'current' => $exception->getCurrent()->jsonSerialize()],
				statusCode: Http::STATUS_CONFLICT
			);
		}

		if ($exception instanceof ShareSaveRequiredException) {
			return $this->shareSaveRequiredAnswer(exception: $exception);
		}

		return $this->forbiddenAnswer(exception: $exception);
	}//end refusedWriteAnswer()

	/**
	 * The 409 answer that sends a shared secret's value change through the share save.
	 *
	 * @param ShareSaveRequiredException $exception What the restore refused with.
	 *
	 * @return JSONResponse
	 */
	private function shareSaveRequiredAnswer(ShareSaveRequiredException $exception): JSONResponse {
		$code = ShareSaveRequiredException::CODE;

		return new JSONResponse(data: ['error' => $code, 'code' => $code, 'message' => $exception->getMessage()], statusCode: Http::STATUS_CONFLICT);
	}//end shareSaveRequiredAnswer()

	/**
	 * The 403 answer, with the policy code when the refusal names one.
	 *
	 * @param ForbiddenException $exception What the restore refused with.
	 *
	 * @return JSONResponse
	 */
	private function forbiddenAnswer(ForbiddenException $exception): JSONResponse {
		$body = ['message' => $exception->getMessage()];
		if ($exception->policyCode() !== null) {
			$body['code'] = $exception->policyCode();
		}

		return new JSONResponse(data: $body, statusCode: Http::STATUS_FORBIDDEN);
	}//end forbiddenAnswer()
}//end class
