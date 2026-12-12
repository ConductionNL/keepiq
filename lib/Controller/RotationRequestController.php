<?php

/**
 * Keepiq RotationRequestController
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

use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\Handover\RotationApprovalService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Staff endpoints for client rotation requests. Every method first checks
 * that the caller is handover staff and answers 404 otherwise.
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
 */
class RotationRequestController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest                $request    The request
	 * @param IUserSession            $session    The user session
	 * @param HandoverPermission      $permission Who is handover staff
	 * @param RotationApprovalService $approval   The approval steps
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private HandoverPermission $permission,
		private RotationApprovalService $approval,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The running requests.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function index(): JSONResponse {
		if ($this->staff() === null) {
			return $this->notFound();
		}

		return new JSONResponse(data: ['results' => $this->approval->listOpen()]);
	}//end index()

	/**
	 * One request with the vault state and timeline.
	 *
	 * @param string $id The request id
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function show(string $id): JSONResponse {
		if ($this->staff() === null) {
			return $this->notFound();
		}

		try {
			return new JSONResponse(data: $this->approval->detail(requestId: $id));
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end show()

	/**
	 * Step 1: the vault holds a new version.
	 *
	 * @param string $id The request id
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function vault(string $id): JSONResponse {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->notFound();
		}

		try {
			return $this->state(request: $this->approval->markVault(requestId: $id, uid: $staff->getUID()));
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end vault()

	/**
	 * Step 2: replaced on the target system and tested.
	 *
	 * @param string $id        The request id
	 * @param mixed  $statement The ticked statement (must be true)
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function target(string $id, mixed $statement = false): JSONResponse {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->notFound();
		}

		if ($statement !== true) {
			return new JSONResponse(data: ['message' => 'Tick that the old value no longer works and the test passed'], statusCode: Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		try {
			return $this->state(request: $this->approval->markTarget(requestId: $id, uid: $staff->getUID()));
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end target()

	/**
	 * Skip steps 1 and 2 for an item that expired unseen.
	 *
	 * @param string $id The request id
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-recipient-asks-again-for-an-item-seen-too-late-or-expired-req-crr-001b
	 */
	#[NoAdminRequired]
	public function skip(string $id): JSONResponse {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->notFound();
		}

		try {
			return $this->state(request: $this->approval->skipSteps(requestId: $id, uid: $staff->getUID()));
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end skip()

	/**
	 * Decline with a reason the client reads.
	 *
	 * @param string $id     The request id
	 * @param string $reason The reason
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	#[NoAdminRequired]
	public function decline(string $id, string $reason = ''): JSONResponse {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->notFound();
		}

		try {
			return $this->state(request: $this->approval->decline(requestId: $id, uid: $staff->getUID(), name: $staff->getDisplayName(), reason: $reason));
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end decline()

	/**
	 * A request's state after a step.
	 *
	 * @param RotationRequest $request The request
	 *
	 * @return JSONResponse
	 */
	private function state(RotationRequest $request): JSONResponse {
		return new JSONResponse(data: $this->approval->detail(requestId: $request->getId()));
	}//end state()

	/**
	 * The caller when they are handover staff, or null.
	 *
	 * @return IUser|null
	 */
	private function staff(): ?IUser {
		$user = $this->session->getUser();
		if ($user === null || $this->permission->isHandoverStaff(uid: $user->getUID()) === false) {
			return null;
		}

		return $user;
	}//end staff()

	/**
	 * The answer for anything the caller may not see.
	 *
	 * @return JSONResponse
	 */
	private function notFound(): JSONResponse {
		return new JSONResponse(data: ['message' => 'Not found'], statusCode: Http::STATUS_NOT_FOUND);
	}//end notFound()

	/**
	 * A refusal with its status and safe message.
	 *
	 * @param HandoverException $refusal The refusal
	 *
	 * @return JSONResponse
	 */
	private function refuse(HandoverException $refusal): JSONResponse {
		return new JSONResponse(data: ['message' => $refusal->getMessage(), 'check' => $refusal->getCheck()], statusCode: $refusal->getStatus());
	}//end refuse()
}//end class
