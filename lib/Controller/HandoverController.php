<?php

/**
 * Keepiq HandoverController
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
use OCA\Keepiq\Service\Handover\HandoverLog;
use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\Handover\HandoverService;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Staff endpoints for client handovers. Every method first checks that the
 * caller is handover staff (a group an admin named) and answers 404
 * otherwise; creating also checks, per secret, the link-share rule.
 *
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
 */
class HandoverController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest            $request    The request
	 * @param IUserSession        $session    The user session
	 * @param HandoverPermission  $permission Who may hand over
	 * @param HandoverSettings    $settings   The settings
	 * @param ClientDirectory     $directory  The client directory
	 * @param HandoverService     $service    Create, revoke, remind
	 * @param HandoverListService $list       The staff list
	 * @param PortalItemScope     $scope      Loads items
	 * @param HandoverLog         $log        The item log
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		IRequest $request,
		private IUserSession $session,
		private HandoverPermission $permission,
		private HandoverSettings $settings,
		private ClientDirectory $directory,
		private HandoverService $service,
		private HandoverListService $list,
		private PortalItemScope $scope,
		private HandoverLog $log,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Whether handovers are on, and the client organisations the caller may hand over to.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-client-organisations-from-the-app-that-owns-them-req-cos-001
	 */
	#[NoAdminRequired]
	public function directory(): JSONResponse {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->notFound();
		}

		return new JSONResponse(
			data: [
				'enabled' => $this->settings->isEnabled(),
				'organisations' => $this->directory->organisations(staffUid: $staff->getUID()),
			]
		);
	}//end directory()

	/**
	 * The environments of a client organisation the caller may hand over to.
	 *
	 * @param string $clientId The client uuid
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-keepiq-resolves-the-environments-of-a-client-organisation-from-stackiq-req-cos-002
	 */
	#[NoAdminRequired]
	public function environments(string $clientId): JSONResponse {
		$staff = $this->staff();
		if ($staff === null || $this->directory->organisation(staffUid: $staff->getUID(), clientOrganisationId: $clientId) === null) {
			return $this->notFound();
		}

		return new JSONResponse(data: ['results' => $this->directory->environments(clientOrganisationId: $clientId)]);
	}//end environments()

	/**
	 * The contacts of a client organisation, with whether each may receive.
	 *
	 * @param string $clientId The client uuid
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
	 */
	#[NoAdminRequired]
	public function contacts(string $clientId): JSONResponse {
		$staff = $this->staff();
		if ($staff === null || $this->directory->organisation(staffUid: $staff->getUID(), clientOrganisationId: $clientId) === null) {
			return $this->notFound();
		}

		return new JSONResponse(data: ['results' => $this->directory->contacts(clientOrganisationId: $clientId)]);
	}//end contacts()

	/**
	 * Create a handover from the sealed items the browser posts.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	public function create(): JSONResponse {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->notFound();
		}

		try {
			$created = $this->service->create(draft: new HandoverDraft(body: $this->request->getParams()), staff: $staff);
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}

		return new JSONResponse(
			data: [
				'id' => $created['handover']->getId(),
				'expiresAt' => $created['handover']->getExpiresAt()?->format(DATE_ATOM),
				'items' => array_map(static fn ($item): array => ['id' => $item->getId(), 'label' => $item->getLabel(), 'status' => $item->getStatus()], $created['items']),
			],
			statusCode: Http::STATUS_CREATED
		);
	}//end create()

	/**
	 * The staff list: tabs, search, filters, paging, waiting work and figures.
	 *
	 * @param string  $tab    all, unconfirmed, rotation, expired or done
	 * @param string  $search Search text
	 * @param string  $client Client uuid filter
	 * @param string  $type   Type filter
	 * @param integer $page   Page
	 * @param integer $limit  Page size
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
	 */
	#[NoAdminRequired]
	public function index(string $tab = 'all', string $search = '', string $client = '', string $type = '', int $page = 1, int $limit = 8): JSONResponse {
		if ($this->staff() === null) {
			return $this->notFound();
		}

		return new JSONResponse(
			data: $this->list->page(query: ['tab' => $tab, 'search' => $search, 'client' => $client, 'type' => $type, 'page' => $page, 'limit' => $limit])
		);
	}//end index()

	/**
	 * One item with its handover and log, for details and a resend.
	 *
	 * @param string $id The item id
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-resend-from-the-vault-and-remind-req-pho-009
	 */
	#[NoAdminRequired]
	public function show(string $id): JSONResponse {
		if ($this->staff() === null) {
			return $this->notFound();
		}

		try {
			[$item, $handover] = $this->scope->load(itemId: $id);
		} catch (HandoverException) {
			return $this->notFound();
		}

		return new JSONResponse(
			data: [
				'itemId' => $item->getId(),
				'secretId' => $item->getSecretId(),
				'label' => $item->getLabel(),
				'type' => $item->getType(),
				'status' => $item->getStatus(),
				'fieldLabels' => $item->getFieldLabelsList(),
				'secretVersion' => $item->getSecretVersion(),
				'clientOrganisationId' => $handover->getClientOrganisationId(),
				'clientOrganisationName' => $handover->getClientOrganisationName(),
				'environmentRef' => $handover->getEnvironmentRef(),
				'environmentLabel' => $handover->getEnvironmentLabel(),
				'recipients' => $handover->getRecipientsList(),
				'note' => $handover->getNote(),
				'log' => $this->log->lines(item: $item, handover: $handover),
			]
		);
	}//end show()

	/**
	 * Revoke an item before it is shown.
	 *
	 * @param string $id     The item id
	 * @param string $reason Why
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-revoke-before-the-reveal-and-only-then-req-pho-007
	 */
	#[NoAdminRequired]
	public function revoke(string $id, string $reason = ''): JSONResponse {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->notFound();
		}

		try {
			$item = $this->service->revoke(itemId: $id, reason: $reason, staff: $staff);
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}

		return new JSONResponse(data: ['itemId' => $item->getId(), 'status' => $item->getStatus()]);
	}//end revoke()

	/**
	 * Remind the recipients of an item.
	 *
	 * @param string $id The item id
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-resend-from-the-vault-and-remind-req-pho-009
	 */
	#[NoAdminRequired]
	public function remind(string $id): JSONResponse {
		$staff = $this->staff();
		if ($staff === null) {
			return $this->notFound();
		}

		try {
			return new JSONResponse(data: $this->service->remind(itemId: $id, staff: $staff));
		} catch (HandoverException $refusal) {
			return $this->refuse(refusal: $refusal);
		}
	}//end remind()

	/**
	 * The handover log as CSV, without any value.
	 *
	 * @return DataDownloadResponse|JSONResponse
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-key-figures-cover-the-last-90-days-req-hst-007
	 */
	#[NoAdminRequired]
	public function export(): DataDownloadResponse|JSONResponse {
		if ($this->staff() === null) {
			return $this->notFound();
		}

		return new DataDownloadResponse($this->list->csv(), 'overdrachten.csv', 'text/csv');
	}//end export()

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
