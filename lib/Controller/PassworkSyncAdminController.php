<?php

/**
 * Keepiq Passwork Sync Admin Controller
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

use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\Passwork\PassworkSyncSettings;
use OCA\Keepiq\Settings\PeopleAdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The Passwork sync's admin settings: sync owners and stop sync
 * (passwork-sync 3.4).
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
 */
class PassworkSyncAdminController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest             $request     The request
	 * @param IUserSession         $userSession The user session
	 * @param PassworkSyncSettings $settings    The sync settings
	 */
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private PassworkSyncSettings $settings,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The current settings.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function show(): JSONResponse {
		return new JSONResponse(data: $this->settings->state());
	}//end show()

	/**
	 * Replace the sync owners.
	 *
	 * @param array<mixed> $owners The user ids
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 409
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function update(array $owners=[]): JSONResponse {
		try {
			$this->settings->updateOwners(owners: $owners);
		} catch (PassworkSyncException $exception) {
			return new JSONResponse(
				data: ['message' => $exception->getMessage(), 'check' => $exception->getCheck()],
				statusCode: $exception->getStatus()
			);
		}

		return new JSONResponse(data: $this->settings->state());
	}//end update()

	/**
	 * Stop the sync at cutover.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function stop(): JSONResponse {
		$this->settings->stop(uid: (string) $this->userSession->getUser()?->getUID());
		return new JSONResponse(data: $this->settings->state());
	}//end stop()
}//end class
