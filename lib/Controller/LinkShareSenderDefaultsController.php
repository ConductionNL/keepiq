<?php

/**
 * Keepiq Link Share Sender Defaults Controller
 *
 * What the "Deel via link met een klant" dialog starts from.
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

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\LinkShareSenderSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Serves the share dialog its defaults: the expiry choices, the reminder delay and the passphrase word list.
 *
 * @spec openspec/specs/link-sharing/spec.md#requirement-create-link-share
 */
class LinkShareSenderDefaultsController extends OCSController {
	/**
	 * Constructor.
	 *
	 * @param IRequest                $request     The request object
	 * @param LinkShareSenderSettings $settings    The sender's app config
	 * @param IUserSession            $userSession The user session
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private LinkShareSenderSettings $settings,
		private IUserSession $userSession,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The share dialog's defaults.
	 *
	 * The expiry choices (`expiryChoices`: `24h`, `7d` and `30d`) and the default expiry among them (`defaultExpiry`),
	 * the reminder delay in hours (`reminderHours`) and the passphrase word list (`passphraseWords`) the 'share via link' dialog starts from.
	 * App-wide configuration: the same for every signed-in user.
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse `{ defaultExpiry, expiryChoices, reminderHours, passphraseWords }`
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 *
	 * @no-admin-idor-exempt app-wide configuration, no object id and no per-user data.
	 */
	#[NoAdminRequired]
	public function index(): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return new JSONResponse(data: $this->settings->forDialog());
	}//end index()
}//end class
