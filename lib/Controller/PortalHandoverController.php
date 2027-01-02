<?php

/**
 * Keepiq portal API: client credential handovers
 *
 * The endpoints portaliq forwards to, server to server, with an
 * X-Portal-Subject assertion (portal-handover D3, portaliq-contract.md §1).
 * The subject and the client organisation come only from the verified
 * assertion, never from the body. Every refusal answers the same 404, so a
 * guess cannot tell a missing item from a foreign one. Every answer is
 * no-store and carries a policy that allows nothing to run or load.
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
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\PortalHandoverList;
use OCA\Keepiq\Service\Handover\PortalHandoverService;
use OCA\Keepiq\Service\Handover\RotationRequestService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\EmptyContentSecurityPolicy;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Portal endpoints of client handovers.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The portal endpoints admit through the gate and then call the list, the reveal and the
 *   rotation service; the response hardening adds the framework types.
 */
class PortalHandoverController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest               $request  The request
	 * @param PortalRequestGate      $gate     Assertion, trust, role and limits
	 * @param PortalHandoverList     $list     The client list and item log
	 * @param PortalHandoverService  $service  Reveal and confirm
	 * @param RotationRequestService $rotation Rotation requests
	 * @param LoggerInterface        $logger   The logger (ids and checks only)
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
	 * The items of the subject's client and environment where the subject is a recipient.
	 *
	 * @param string $environmentRef The environment, or '' for all
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 429
	 * @openapi-status-unreachable 422
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-client-lists-the-items-of-their-environment-req-pho-006
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function index(string $environmentRef=''): JSONResponse {
		return $this->answer(
			action: PortalRequestGate::ACTION_LIST,
			itemId: '',
			run: fn (PortalSubject $subject): array => $this->list->list(subject: $subject, environmentRef: mb_substr($environmentRef, 0, 255))
		);
	}//end index()

	/**
	 * Reveal an item once.
	 *
	 * @param string $itemId The item id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 429
	 * @openapi-status-unreachable 422
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-recipient-reveals-an-item-once-in-the-portal-without-a-vault-req-pho-004
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function reveal(string $itemId=''): JSONResponse {
		return $this->answer(
			action: PortalRequestGate::ACTION_REVEAL,
			itemId: $itemId,
			run: fn (PortalSubject $subject): array => $this->service->reveal(subject: $subject, itemId: $itemId)
		);
	}//end reveal()

	/**
	 * The item log, the same lines staff read.
	 *
	 * @param string $itemId The item id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 429
	 * @openapi-status-unreachable 422
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-and-client-read-the-same-item-log-req-hst-005
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function log(string $itemId=''): JSONResponse {
		return $this->answer(
			action: PortalRequestGate::ACTION_LOG,
			itemId: $itemId,
			run: fn (PortalSubject $subject): array => ['results' => $this->list->log(subject: $subject, itemId: $itemId)]
		);
	}//end log()

	/**
	 * Confirm receipt; only the recipient who revealed it, with the statement ticked.
	 *
	 * @param string $itemId    The item id
	 * @param mixed  $statement True when the statement is ticked
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 422 429
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-the-contact-who-revealed-an-item-confirms-its-receipt-req-hst-002
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function confirm(string $itemId='', mixed $statement=null): JSONResponse {
		return $this->answer(
			action: PortalRequestGate::ACTION_CONFIRM,
			itemId: $itemId,
			run: fn (PortalSubject $subject): array => $this->service->confirm(
				subject: $subject,
				itemId: $itemId,
				statement: ($statement === true || $statement === 'true')
			)
		);
	}//end confirm()

	/**
	 * Request rotation of a received item.
	 *
	 * @param string             $itemId  The item id
	 * @param string             $reason  The reason
	 * @param string             $urgency today or maintenance_window
	 * @param string             $note    The client's words, never a secret
	 * @param array<int, string> $notify  Subject refs of administrators to tell
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 422 429
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-client-administrator-requests-rotation-of-a-received-item-req-crr-001
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 10, period: 60)]
	public function rotation(string $itemId='', string $reason='', string $urgency='', string $note='', array $notify=[]): JSONResponse {
		return $this->answer(
			action: PortalRequestGate::ACTION_ROTATION,
			itemId: $itemId,
			run: function (PortalSubject $subject) use ($itemId, $reason, $urgency, $note, $notify): array {
				$request = $this->rotation->create(
					subject: $subject,
					itemId: $itemId,
					input: ['reason' => $reason, 'urgency' => $urgency, 'note' => $note, 'notify' => $notify]
				);
				return [
					'requestId' => $request->getId(),
					'reference' => $request->getReference(),
					'state' => $request->getState(),
					'deadlineAt' => $request->getDeadlineAt()?->format(DATE_ATOM),
					'agreementLabel' => $request->getAgreementLabel(),
				];
			}
		);
	}//end rotation()

	/**
	 * Admit the request, run the action, and answer with no-store and a
	 * policy that allows nothing. A refusal answers 404 (or 429, or 422 for
	 * a form error of an admitted subject) and never names the failed check.
	 *
	 * @param string                                       $action The gate action
	 * @param string                                       $itemId The item the request names, for the audit
	 * @param callable(PortalSubject): array<string,mixed> $run    The action
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-reveal-pages-run-only-the-portals-own-script-req-hhd-003
	 */
	private function answer(string $action, string $itemId, callable $run): JSONResponse {
		try {
			$subject  = $this->gate->admit(request: $this->request, action: $action);
			$response = new JSONResponse(data: $run($subject));
		} catch (HandoverException $refused) {
			$response = $this->refused(action: $action, itemId: $itemId, refused: $refused);
		}

		return $this->harden(response: $response, action: $action);
	}//end answer()

	/**
	 * The answer for a refusal, after recording it where it is ours to record.
	 *
	 * @param string            $action  The gate action
	 * @param string            $itemId  The item the request names
	 * @param HandoverException $refused The refusal
	 *
	 * @return JSONResponse
	 */
	private function refused(string $action, string $itemId, HandoverException $refused): JSONResponse {
		$this->logger->info(
			'Keepiq: portal handover ' . $action . ' refused',
			['app' => 'keepiq', 'check' => $refused->getCheck(), 'itemId' => mb_substr($itemId, 0, 36)]
		);

		if ($action === PortalRequestGate::ACTION_REVEAL && $itemId !== '') {
			$this->recordRevealRefusal(itemId: $itemId, refused: $refused);
		}

		return $this->refusalResponse(refused: $refused);
	}//end refused()

	/**
	 * Record a refused or throttled reveal against its item.
	 *
	 * @param string            $itemId  The item the request names
	 * @param HandoverException $refused The refusal
	 *
	 * @return void
	 */
	private function recordRevealRefusal(string $itemId, HandoverException $refused): void {
		if ($refused->getStatus() === Http::STATUS_TOO_MANY_REQUESTS) {
			$this->service->recordThrottledReveal(itemId: $itemId);
			return;
		}

		if ($refused->getContext() !== []) {
			$this->service->recordRefusedReveal(itemId: $itemId, context: $refused->getContext(), check: $refused->getCheck());
		}
	}//end recordRevealRefusal()

	/**
	 * The response for a refusal: too many requests, an unprocessable one, or
	 * a plain not found that says nothing else.
	 *
	 * @param HandoverException $refused The refusal
	 *
	 * @return JSONResponse
	 */
	private function refusalResponse(HandoverException $refused): JSONResponse {
		if ($refused->getStatus() === Http::STATUS_TOO_MANY_REQUESTS) {
			return new JSONResponse(data: ['message' => 'Too many requests'], statusCode: Http::STATUS_TOO_MANY_REQUESTS);
		}

		if ($refused->getStatus() === Http::STATUS_UNPROCESSABLE_ENTITY) {
			return new JSONResponse(data: ['message' => $refused->getMessage()], statusCode: Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new JSONResponse(data: ['message' => 'Not found'], statusCode: Http::STATUS_NOT_FOUND);
	}//end refusalResponse()

	/**
	 * No caching anywhere, no referrer, no sniffing, and a policy that
	 * allows no script, style, frame or connection.
	 *
	 * @param JSONResponse $response The answer
	 * @param string       $action   The gate action
	 *
	 * @return JSONResponse
	 */
	private function harden(JSONResponse $response, string $action): JSONResponse {
		$response->setContentSecurityPolicy(new EmptyContentSecurityPolicy());
		$response->cacheFor(0);
		$response->addHeader('Cache-Control', 'no-store, max-age=0');
		$response->addHeader('Pragma', 'no-cache');
		$response->addHeader('Referrer-Policy', 'no-referrer');
		$response->addHeader('X-Content-Type-Options', 'nosniff');
		if ($action === PortalRequestGate::ACTION_REVEAL) {
			$response->addHeader('X-Keepiq-Sensitive', '1');
		}

		return $response;
	}//end harden()
}//end class
