<?php

/**
 * Keepiq staff API: client credential handovers
 *
 * The staff side of portal handovers: the client directory (asked from the
 * apps that own it), create, the list "Overdrachten aan klanten", revoke,
 * remind, the item log and the CSV export. Every endpoint answers only to
 * handover staff; a sealed payload is never returned to staff.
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
use OCA\Keepiq\Service\Handover\ClientDirectory;
use OCA\Keepiq\Service\Handover\HandoverDraft;
use OCA\Keepiq\Service\Handover\HandoverListService;
use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\Handover\HandoverService;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Staff endpoints of portal handovers.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) One controller holds the staff side of one capability: directory, create, list, item,
 *   export, revoke and remind; splitting it would scatter one staff guard over several classes.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The staff endpoints call the directory, the gate, the permission check, the service and
 *   the list, each a separate concern of the handover capability.
 */
class HandoverController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest            $request     The request
	 * @param IUserSession        $userSession The session
	 * @param HandoverSettings    $settings    The gate and staff settings
	 * @param HandoverPermission  $permission  Who is handover staff
	 * @param ClientDirectory     $directory   Clients, environments and contacts
	 * @param HandoverService     $service     Create, revoke, remind
	 * @param HandoverListService $list        The staff list
	 */
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private HandoverSettings $settings,
		private HandoverPermission $permission,
		private ClientDirectory $directory,
		private HandoverService $service,
		private HandoverListService $list,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Whether handovers are on and whether the caller is handover staff.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[NoAdminRequired]
	public function context(): JSONResponse {
		$user = $this->userSession->getUser();
		return new JSONResponse(
			data: [
				'enabled' => $this->settings->isEnabled(),
				'isStaff' => ($user !== null && $this->permission->isHandoverStaff(uid: $user->getUID()) === true),
				'minTrust' => $this->settings->minTrust(),
				'types' => HandoverDraft::TYPES,
				'expiryHours' => HandoverDraft::EXPIRY_HOURS,
				'statuses' => HandoverStatus::ALL,
			]
		);
	}//end context()

	/**
	 * The client organisations this staff member may hand over to (pipelinq).
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	#[NoAdminRequired]
	public function organisations(): JSONResponse {
		return $this->guarded(
			action: fn (IUser $staff): JSONResponse => new JSONResponse(data: ['results' => $this->directory->organisations(staffUid: $staff->getUID())])
		);
	}//end organisations()

	/**
	 * The environments of one client organisation (stackiq).
	 *
	 * @param string $clientId The client organisation id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
	 */
	#[NoAdminRequired]
	public function environments(string $clientId): JSONResponse {
		return $this->guarded(
			action: function (IUser $staff) use ($clientId): JSONResponse {
				$this->assertClient(staff: $staff, clientId: $clientId);
				return new JSONResponse(data: ['results' => $this->directory->environments(clientOrganisationId: $clientId)]);
			}
		);
	}//end environments()

	/**
	 * The contacts of one client organisation with their portal role (portaliq).
	 *
	 * @param string $clientId The client organisation id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
	 */
	#[NoAdminRequired]
	public function contacts(string $clientId): JSONResponse {
		return $this->guarded(
			action: function (IUser $staff) use ($clientId): JSONResponse {
				$this->assertClient(staff: $staff, clientId: $clientId);
				return new JSONResponse(data: ['results' => $this->directory->contacts(clientOrganisationId: $clientId)]);
			}
		);
	}//end contacts()

	/**
	 * Create a handover from items sealed in the staff browser.
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 409 422 429
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-payload-is-sealed-in-the-staff-browser-and-wrapped-with-icrypto-req-pho-003
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	public function create(): JSONResponse {
		return $this->guarded(
			action: function (IUser $staff): JSONResponse {
				$draft = new HandoverDraft(body: $this->request->getParams());
				[
					'handover' => $handover,
					'items' => $items,
				] = $this->service->create(draft: $draft, staff: $staff);
				$rows  = [];
				foreach ($items as $item) {
					$rows[] = [
						'id' => $item->getId(),
						'label' => $item->getLabel(),
						'status' => $item->getStatus(),
						'expiresAt' => $item->getExpiresAt()?->format(DATE_ATOM),
					];
				}

				return new JSONResponse(data: ['handoverId' => $handover->getId(), 'items' => $rows], statusCode: Http::STATUS_CREATED);
			}
		);
	}//end create()

	/**
	 * The staff list with tabs, search, filters, paging and key figures.
	 *
	 * @param string $tab    The tab
	 * @param string $search Free text
	 * @param string $client A client organisation id
	 * @param string $type   An item type
	 * @param int    $page   The page, from 1
	 * @param int    $limit  Rows per page
	 * @param int    $offset Rows to skip; when above 0 it names the page instead of $page (the manifest index pages by offset)
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
	 */
	#[NoAdminRequired]
	public function index(string $tab='all', string $search='', string $client='', string $type='', int $page=1, int $limit=8, int $offset=0): JSONResponse {
		if ($offset > 0 && $limit > 0) {
			$page = (intdiv($offset, $limit) + 1);
		}

		return $this->guarded(
			action: fn (): JSONResponse => new JSONResponse(
				data: $this->list->page(query: ['tab' => $tab, 'search' => $search, 'client' => $client, 'type' => $type, 'page' => $page, 'limit' => $limit])
			)
		);
	}//end index()

	/**
	 * One item with its log, the same lines the client reads.
	 *
	 * @param string $itemId The item id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-and-client-read-the-same-item-log-req-hst-005
	 */
	#[NoAdminRequired]
	public function show(string $itemId): JSONResponse {
		return $this->guarded(action: fn (): JSONResponse => new JSONResponse(data: $this->list->detail(itemId: $itemId)));
	}//end show()

	/**
	 * The handover log as CSV, without any value.
	 *
	 * @return Response
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-key-figures-cover-the-last-90-days-req-hst-007
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function export(): Response {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->error(exception: new HandoverException(message: 'Not found', check: 'staff'));
		}

		return new DataDownloadResponse(data: $this->list->csv(), filename: 'keepiq-handovers.csv', contentType: 'text/csv; charset=utf-8');
	}//end export()

	/**
	 * Revoke an item while it is still waiting.
	 *
	 * @param string $itemId The item id
	 * @param string $reason Why
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 409
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-revoke-before-the-reveal-and-only-then-req-pho-007
	 */
	#[NoAdminRequired]
	public function revoke(string $itemId, string $reason=''): JSONResponse {
		return $this->guarded(
			action: function (IUser $staff) use ($itemId, $reason): JSONResponse {
				$item = $this->service->revoke(itemId: $itemId, reason: $reason, staff: $staff);
				return new JSONResponse(data: ['status' => $item->getStatus(), 'revokeReason' => $item->getRevokeReason()]);
			}
		);
	}//end revoke()

	/**
	 * Remind the recipients, at most once per 24 hours per item.
	 *
	 * @param string $itemId The item id
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 404 409 429
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-resend-from-the-vault-and-remind-req-pho-009
	 */
	#[NoAdminRequired]
	public function remind(string $itemId): JSONResponse {
		return $this->guarded(
			action: fn (IUser $staff): JSONResponse => new JSONResponse(data: $this->service->remind(itemId: $itemId, staff: $staff))
		);
	}//end remind()

	/**
	 * The signed-in user when they are handover staff.
	 *
	 * @return IUser|null
	 */
	private function staff(): ?IUser {
		$user = $this->userSession->getUser();
		if ($user === null || $this->permission->isHandoverStaff(uid: $user->getUID()) === false) {
			return null;
		}

		return $user;
	}//end staff()

	/**
	 * A client organisation must be one the staff member may hand over to.
	 *
	 * @param IUser  $staff    The staff member
	 * @param string $clientId The client organisation id
	 *
	 * @return void
	 *
	 * @throws HandoverException 404 otherwise
	 */
	private function assertClient(IUser $staff, string $clientId): void {
		if ($this->directory->organisation(staffUid: $staff->getUID(), clientOrganisationId: $clientId) === null) {
			throw new HandoverException(message: 'Not found', check: 'client');
		}
	}//end assertClient()

	/**
	 * Run an action for handover staff and map refusals to their status.
	 *
	 * @param callable(IUser): JSONResponse $action The action
	 *
	 * @return JSONResponse
	 */
	private function guarded(callable $action): JSONResponse {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->error(exception: new HandoverException(message: 'Not found', check: 'staff'));
		}

		try {
			return $action($staff);
		} catch (HandoverException $exception) {
			return $this->error(exception: $exception);
		}
	}//end guarded()

	/**
	 * The answer for a refusal: its message and the failed check, nothing else.
	 *
	 * @param HandoverException $exception The refusal
	 *
	 * @return JSONResponse
	 */
	private function error(HandoverException $exception): JSONResponse {
		return new JSONResponse(
			data: ['message' => $exception->getMessage(), 'check' => $exception->getCheck()],
			statusCode: $exception->getStatus()
		);
	}//end error()
}//end class
