<?php

/**
 * Keepiq Link Share Status Controller
 *
 * The sender's "Delen" tab: what became of each link share of an item.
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
use OCA\Keepiq\Service\LinkShareStatusReader;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Reads the status chain of an item's link shares.
 */
class LinkShareStatusController extends OCSController {
	/**
	 * Constructor.
	 *
	 * @param IRequest              $request     The request object
	 * @param LinkShareStatusReader $reader      Derives each share's status
	 * @param IUserSession          $userSession The user session
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private LinkShareStatusReader $reader,
		private IUserSession $userSession,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Every link share of an item with its status chain.
	 *
	 * @param string $secretId The item
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 *
	 * @no-admin-idor-exempt scoped in the service. LinkShareStatusReader::forSecret()
	 * calls ShareAuthorizationService::assertMayReshare() with the session
	 * user and answers not-found for an item the caller may not share.
	 */
	#[NoAdminRequired]
	public function index(string $secretId): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$shares = $this->reader->forSecret(secretId: $secretId, userId: $user->getUID());
		} catch (DoesNotExistException) {
			return new JSONResponse(data: ['message' => 'Secret not found'], statusCode: Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(data: $shares);
	}//end index()
}//end class
