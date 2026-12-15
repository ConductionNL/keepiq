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
use OCA\Keepiq\Service\LinkShareSenderActions;
use OCA\Keepiq\Service\LinkShareStatusReader;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Reads the status chain of an item's link shares and runs the sender's actions on one.
 */
class LinkShareStatusController extends OCSController {
	/**
	 * Constructor.
	 *
	 * @param IRequest              $request     The request object
	 * @param LinkShareStatusReader $reader      Derives each share's status
	 * @param IUserSession          $userSession The user session
	 * @param LinkShareSenderActions $actions    Resend, remind, passphrase read out
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private LinkShareStatusReader $reader,
		private IUserSession $userSession,
		private LinkShareSenderActions $actions,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * What became of each link share of an item.
	 *
	 * Every link share of an item, live or ended,
	 * with its status chain (verstuurd, geopend, getoond, bevestigd, ingetrokken) derived from the audit trail.
	 * Only a user who may share the item can read it; anyone else gets the not-found of an unknown item.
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

	/**
	 * Send a link share mail again.
	 *
	 * Sends a live link share mail to its recipient again. Only a user who may share the item; the audit trail records it.
	 *
	 * @param string $id The link share
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse `{ mailSent }`
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 *
	 * @no-admin-idor-exempt scoped in the service. LinkShareSenderActions checks
	 * ShareAuthorizationService::assertMayReshare() on the share's item.
	 */
	#[NoAdminRequired]
	public function resend(string $id): JSONResponse {
		return $this->run(action: fn (string $uid): array => ['mailSent' => $this->actions->resend(linkShareId: $id, userId: $uid)]);
	}//end resend()

	/**
	 * Remind the recipient of a link share.
	 *
	 * Sends the recipient a reminder of a live link share. Only a user who may share the item; the audit trail records it.
	 *
	 * @param string $id The link share
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse `{ mailSent }`
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 *
	 * @no-admin-idor-exempt scoped in the service. LinkShareSenderActions checks
	 * ShareAuthorizationService::assertMayReshare() on the share's item.
	 */
	#[NoAdminRequired]
	public function remind(string $id): JSONResponse {
		return $this->run(action: fn (string $uid): array => ['mailSent' => $this->actions->remind(linkShareId: $id, userId: $uid)]);
	}//end remind()

	/**
	 * Record that the passphrase was read out by phone.
	 *
	 * Adds an audit entry that the sender read the passphrase out by phone. The passphrase itself never reaches the server.
	 *
	 * @param string $id The link share
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse `{ recorded: true }`
	 *
	 * @openapi-status 404
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 *
	 * @no-admin-idor-exempt scoped in the service. LinkShareSenderActions checks
	 * ShareAuthorizationService::assertMayReshare() on the share's item.
	 */
	#[NoAdminRequired]
	public function passphraseReadOut(string $id): JSONResponse {
		return $this->run(
			action: function (string $uid) use ($id): array {
				$this->actions->recordPassphraseReadOut(linkShareId: $id, userId: $uid);
				return ['recorded' => true];
			}
		);
	}//end passphraseReadOut()

	/**
	 * Run a sender action for the session user; a share they may not act on is not found.
	 *
	 * @param callable(string): array<string, mixed> $action The action, given the user id
	 *
	 * @return JSONResponse
	 */
	private function run(callable $action): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			return new JSONResponse(data: $action($user->getUID()));
		} catch (DoesNotExistException) {
			return new JSONResponse(data: ['message' => 'Link share not found'], statusCode: Http::STATUS_NOT_FOUND);
		}
	}//end run()
}//end class
