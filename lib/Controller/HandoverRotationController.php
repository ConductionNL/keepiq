<?php

/**
 * Keepiq staff API: client rotation requests
 *
 * Staff handle a client's rotation request in three recorded steps or
 * decline it with a reason the client reads. The follow-up handover itself
 * is created through the handover create endpoint with rotationRequestId.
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

use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\Handover\RotationApprovalService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Staff endpoints of client rotation requests.
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
 */
class HandoverRotationController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest                $request     The request
	 * @param IUserSession            $userSession The session
	 * @param HandoverPermission      $permission  Who is handover staff
	 * @param RotationApprovalService $approval    The approval steps
	 */
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private HandoverPermission $permission,
		private RotationApprovalService $approval,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The open rotation requests.
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function index(): JSONResponse {
		return $this->guarded(action: fn (): array => ['results' => $this->approval->listOpen()]);
	}//end index()

	/**
	 * One request with its steps, the secret's version and the item timeline.
	 *
	 * @param string $requestId The request id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function show(string $requestId): JSONResponse {
		return $this->guarded(action: fn (): array => $this->approval->detail(requestId: $requestId));
	}//end show()

	/**
	 * Step 1: a new version is in the vault, proven by its changed key.
	 *
	 * @param string $requestId The request id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 409
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function vault(string $requestId): JSONResponse {
		return $this->guarded(
			action: function (IUser $staff) use ($requestId): array {
				$this->approval->markVault(requestId: $requestId, uid: $staff->getUID());
				return $this->approval->detail(requestId: $requestId);
			}
		);
	}//end vault()

	/**
	 * Step 2: staff state the old value was replaced on the target and tested.
	 *
	 * @param string $requestId The request id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 409
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function target(string $requestId): JSONResponse {
		return $this->guarded(
			action: function (IUser $staff) use ($requestId): array {
				$this->approval->markTarget(requestId: $requestId, uid: $staff->getUID());
				return $this->approval->detail(requestId: $requestId);
			}
		);
	}//end target()

	/**
	 * Skip steps 1 and 2 for an item that expired unseen.
	 *
	 * @param string $requestId The request id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 409
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function skip(string $requestId): JSONResponse {
		return $this->guarded(
			action: function (IUser $staff) use ($requestId): array {
				$this->approval->skipSteps(requestId: $requestId, uid: $staff->getUID());
				return $this->approval->detail(requestId: $requestId);
			}
		);
	}//end skip()

	/**
	 * Decline with a reason the client reads.
	 *
	 * @param string $requestId The request id
	 * @param string $reason    The reason
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 409 422
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function decline(string $requestId, string $reason=''): JSONResponse {
		return $this->guarded(
			action: function (IUser $staff) use ($requestId, $reason): array {
				$this->approval->decline(requestId: $requestId, uid: $staff->getUID(), name: $staff->getDisplayName(), reason: $reason);
				return $this->approval->detail(requestId: $requestId);
			}
		);
	}//end decline()

	/**
	 * Run an action for handover staff and map refusals to their status.
	 *
	 * @param callable(IUser): array<string, mixed> $action The action
	 *
	 * @return JSONResponse
	 */
	private function guarded(callable $action): JSONResponse {
		$user = $this->userSession->getUser();
		try {
			if ($user === null || $this->permission->isHandoverStaff(uid: $user->getUID()) === false) {
				throw new HandoverException(message: 'Not found', check: 'staff');
			}

			return new JSONResponse(data: $action($user));
		} catch (HandoverException $exception) {
			return new JSONResponse(
				data: ['message' => $exception->getMessage(), 'check' => $exception->getCheck()],
				statusCode: $exception->getStatus()
			);
		}
	}//end guarded()
}//end class
