<?php

/**
 * Keepiq DepositFoldersController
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
use OCA\Keepiq\Service\Handover\DepositFolders;
use OCA\Keepiq\Settings\PeopleAdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * The customer-service team folder per client organisation that environment
 * logins are deposited in, set by an administrator of the People area.
 *
 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
 */
class DepositFoldersController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest      $request The request
	 * @param DepositFolders $folders The deposit folder store
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private DepositFolders $folders,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Every client's deposit folder.
	 *
	 * @return JSONResponse The folders by client organisation id
	 *
	 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function index(): JSONResponse {
		return new JSONResponse(data: ['folders' => (object)$this->folders->all()]);
	}//end index()

	/**
	 * Set or clear (empty folder id) the deposit folder of a client.
	 *
	 * @param string $clientId The client organisation id
	 * @param string $folderId The team folder id; empty clears it
	 *
	 * @return JSONResponse The folders by client organisation id
	 *
	 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function update(string $clientId, string $folderId=''): JSONResponse {
		if (trim($clientId) === '' || mb_strlen($clientId) > 64 || mb_strlen($folderId) > 64) {
			return new JSONResponse(data: ['message' => 'Invalid client or folder', 'check' => 'input'], statusCode: Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		$folder = null;
		if ($folderId !== '') {
			$folder = $folderId;
		}

		$this->folders->set(clientOrganisationId: $clientId, folderId: $folder);

		return new JSONResponse(data: ['folders' => (object)$this->folders->all()]);
	}//end update()
}//end class
