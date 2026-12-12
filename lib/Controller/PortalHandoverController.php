<?php

/**
 * Keepiq PortalHandoverController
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
use OCA\Keepiq\Portal\PortalRequestGate;
use OCA\Keepiq\Service\Handover\PortalHandoverList;
use OCA\Keepiq\Service\Handover\PortalHandoverService;
use OCA\Keepiq\Service\Handover\RotationRequestService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The portal endpoints portaliq forwards to, server to server. Public pages
 * without CSRF because the caller is portaliq, authenticated by the
 * `X-Portal-Subject` assertion that PortalRequestGate verifies before any
 * work. The subject and client come only from the assertion; the body adds
 * only the whitelisted fields. Every refusal answers the same 404, a limit
 * 429, and every answer carries `Cache-Control: no-store`.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
 */
class PortalHandoverController extends Controller {
	/**
	 * The one body every refusal carries.
	 *
	 * @var array<string, string>
	 */
	private const NOT_FOUND = ['message' => 'Not found'];

	/**
	 * Constructor.
	 *
	 * @param IRequest               $request  The request
	 * @param PortalRequestGate      $gate     Admits portal requests
	 * @param PortalHandoverList     $list     Lists and logs
	 * @param PortalHandoverService  $service  Reveal and confirm
	 * @param RotationRequestService $rotation Rotation requests
	 * @param LoggerInterface        $logger   The logger
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		IRequest $request,
		private PortalRequestGate $gate,
		private PortalHandoverList $list,
		private PortalHandoverService $service,
		private RotationRequestService $rotation,
		private LoggerInterface $logger,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The subject's items, optionally for one environment.
	 *
	 * @param string $environmentRef The environment ref, or ''
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-client-lists-the-items-of-their-environment-req-pho-006
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function list(string $environmentRef = ''): JSONResponse {
		try {
			$subject = $this->gate->admit(request: $this->request, action: PortalRequestGate::ACTION_LIST);
			return $this->answer(data: $this->list->list(subject: $subject, environmentRef: $environmentRef));
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end list()

	/**
	 * Reveal one item once.
	 *
	 * @param string $itemId The item
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-recipient-reveals-an-item-once-in-the-portal-without-a-vault-req-pho-004
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function reveal(string $itemId = ''): JSONResponse {
		try {
			$subject = $this->gate->admit(request: $this->request, action: PortalRequestGate::ACTION_REVEAL);
			return $this->answer(data: $this->service->reveal(subject: $subject, itemId: $itemId));
		} catch (HandoverException $refusal) {
			if ($refusal->getStatus() === Http::STATUS_TOO_MANY_REQUESTS) {
				$this->service->recordThrottledReveal(itemId: $itemId);
			}

			return $this->refuse(refusal: $refusal);
		}
	}//end reveal()

	/**
	 * One item's log.
	 *
	 * @param string $itemId The item
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-and-client-read-the-same-item-log-req-hst-005
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function log(string $itemId = ''): JSONResponse {
		try {
			$subject = $this->gate->admit(request: $this->request, action: PortalRequestGate::ACTION_LOG);
			return $this->answer(data: ['results' => $this->list->log(subject: $subject, itemId: $itemId)]);
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end log()

	/**
	 * Confirm receipt of a revealed item.
	 *
	 * @param string $itemId    The item
	 * @param mixed  $statement The ticked statement (must be true)
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-the-contact-who-revealed-an-item-confirms-its-receipt-req-hst-002
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function confirm(string $itemId = '', mixed $statement = false): JSONResponse {
		try {
			$subject = $this->gate->admit(request: $this->request, action: PortalRequestGate::ACTION_CONFIRM);
			return $this->answer(data: $this->service->confirm(subject: $subject, itemId: $itemId, statement: $statement));
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end confirm()

	/**
	 * Request rotation of a received item. No value is read from the body.
	 *
	 * @param string             $itemId  The item
	 * @param string             $reason  The reason
	 * @param string             $urgency today or maintenance_window
	 * @param string             $note    The client's note
	 * @param array<int, string> $notify  Administrators to tell
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-client-administrator-requests-rotation-of-a-received-item-req-crr-001
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function rotationRequest(string $itemId = '', string $reason = '', string $urgency = '', string $note = '', array $notify = []): JSONResponse {
		try {
			$subject = $this->gate->admit(request: $this->request, action: PortalRequestGate::ACTION_ROTATION);
			$request = $this->rotation->create(
				subject: $subject,
				itemId: $itemId,
				input: ['reason' => $reason, 'urgency' => $urgency, 'note' => $note, 'notify' => $notify]
			);
			return $this->answer(
				data: [
					'reference' => $request->getReference(),
					'state' => $request->getState(),
					'deadlineAt' => $request->getDeadlineAt()?->format(DATE_ATOM),
					'agreementLabel' => $request->getAgreementLabel(),
				]
			);
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end rotationRequest()

	/**
	 * A 200 answer that no cache keeps.
	 *
	 * @param array<string, mixed> $data The answer
	 *
	 * @return JSONResponse
	 */
	private function answer(array $data): JSONResponse {
		$response = new JSONResponse(data: $data);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}//end answer()

	/**
	 * The uniform refusal: 404 with one body, 429 over a limit, 422 for a
	 * malformed write within the subject's own scope.
	 *
	 * @param HandoverException $refusal The refusal
	 *
	 * @return JSONResponse
	 */
	private function refuse(HandoverException $refusal): JSONResponse {
		$this->logger->debug('Keepiq: portal handover request refused', ['check' => $refusal->getCheck(), 'app' => 'keepiq']);
		$status = $refusal->getStatus();
		$body   = self::NOT_FOUND;
		if ($status === Http::STATUS_TOO_MANY_REQUESTS || $status === Http::STATUS_UNPROCESSABLE_ENTITY) {
			$body = ['message' => $refusal->getMessage()];
		}

		if (in_array($status, [Http::STATUS_NOT_FOUND, Http::STATUS_UNPROCESSABLE_ENTITY, Http::STATUS_TOO_MANY_REQUESTS], true) === false) {
			$status = Http::STATUS_NOT_FOUND;
		}

		$response = new JSONResponse(data: $body, statusCode: $status);
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}//end refuse()
}//end class
