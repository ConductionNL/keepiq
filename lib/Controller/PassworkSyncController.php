<?php

/**
 * Keepiq PassworkSyncController
 *
 * The sync owner's side of the Passwork sync: the narrow call proxy (design D2)
 * and the vault and item mapping (design D4).
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
 */

declare(strict_types=1);

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\Passwork\PassworkCallProxy;
use OCA\Keepiq\Service\Passwork\PassworkSyncMaps;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Passes a sync owner's Passwork reads to integriq.
 */
class PassworkSyncController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest          $request     The request.
	 * @param IUserSession      $userSession The signed-in user.
	 * @param PassworkCallProxy $proxy       The checked call to integriq.
	 * @param PassworkSyncMaps  $maps        The vault and item mapping.
	 */
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private PassworkCallProxy $proxy,
		private PassworkSyncMaps $maps,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * One Passwork read: `{ method, path, query, body, masterKeyHash }`.
	 *
	 * Answers integriq's `{ status, body }` (Passwork's own status and body) or
	 * its refusal `{ code, reason }`; 403, 409, 400 and 503 carry
	 * `{ code, message }` when Keepiq itself refuses.
	 *
	 * @param string       $method        GET, or POST for the batch path.
	 * @param string       $path          The Passwork path.
	 * @param array<mixed> $query         Query parameters.
	 * @param mixed        $body          The batch body.
	 * @param string       $masterKeyHash Sent to Passwork as the X-Master-Key-Hash header.
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 409 503
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	#[NoAdminRequired]
	public function call(
		string $method='GET',
		string $path='',
		array $query=[],
		mixed $body=null,
		string $masterKeyHash='',
	): JSONResponse {
		$request = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'masterKeyHash' => $masterKeyHash];
		return $this->answer(work: fn (string $uid): array => $this->proxy->call(uid: $uid, request: $request));
	}//end call()

	/**
	 * Every vault map.
	 *
	 * @return JSONResponse `{ results: [...] }`
	 *
	 * @openapi-status 403
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	#[NoAdminRequired]
	public function vaults(): JSONResponse {
		return $this->answer(work: fn (string $uid): array => ['results' => $this->maps->vaultMaps(uid: $uid)]);
	}//end vaults()

	/**
	 * Map a Passwork vault to a team folder, or leave it out with `enabled: false`.
	 *
	 * @param string $passworkVaultId The Passwork vault id.
	 * @param string $teamFolderId    The team folder the vault lands in; `enabled: false` in the body leaves the vault out.
	 *
	 * @return JSONResponse The map.
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	#[NoAdminRequired]
	public function saveVault(string $passworkVaultId, string $teamFolderId=''): JSONResponse {
		$map = ['teamFolderId' => $teamFolderId, 'enabled' => filter_var($this->request->getParam('enabled', true), FILTER_VALIDATE_BOOLEAN)];
		return $this->answer(
			work: fn (string $uid): array => $this->maps->saveVaultMap(
				uid: $uid,
				passworkVaultId: $passworkVaultId,
				map: $map
			)->jsonSerialize()
		);
	}//end saveVault()

	/**
	 * The item maps of one vault map.
	 *
	 * @param string $vaultMapId The vault map id.
	 *
	 * @return JSONResponse `{ results: [...] }`
	 *
	 * @openapi-status 403 404
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-the-owner-sees-each-run-and-can-resume-it-req-pws-008
	 */
	#[NoAdminRequired]
	public function items(string $vaultMapId): JSONResponse {
		return $this->answer(work: fn (string $uid): array => ['results' => $this->maps->itemMaps(uid: $uid, vaultMapId: $vaultMapId)]);
	}//end items()

	/**
	 * Write one synced item's mapping.
	 *
	 * @param string       $passworkItemId The Passwork item id.
	 * @param string       $vaultMapId     Its vault map.
	 * @param string       $secretId       The Keepiq secret it became.
	 * @param string       $fingerprint    SHA-256 over the item's Passwork payload, from the browser.
	 * @param array<mixed> $attachments    `[{ passwork, keepiq }]` attachment id pairs.
	 *
	 * @return JSONResponse The item map.
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	#[NoAdminRequired]
	public function saveItem(
		string $passworkItemId,
		string $vaultMapId='',
		string $secretId='',
		string $fingerprint='',
		array $attachments=[],
	): JSONResponse {
		$item = ['vaultMapId' => $vaultMapId, 'secretId' => $secretId, 'fingerprint' => $fingerprint, 'attachments' => $attachments];
		return $this->answer(
			work: fn (string $uid): array => $this->maps->saveItemMap(uid: $uid, passworkItemId: $passworkItemId, item: $item)->jsonSerialize()
		);
	}//end saveItem()

	/**
	 * Run one piece of work for the signed-in user; a refusal becomes `{ code, message }` with its status.
	 *
	 * @param callable(string): array<mixed> $work The work, given the user id.
	 *
	 * @return JSONResponse
	 */
	private function answer(callable $work): JSONResponse {
		$uid = (string) $this->userSession->getUser()?->getUID();
		try {
			$data = $work($uid);
		} catch (PassworkSyncException $exception) {
			return new JSONResponse(
				data: ['code' => $exception->getCheck(), 'message' => $exception->getMessage()],
				statusCode: $exception->getStatus()
			);
		}

		return new JSONResponse(data: $data);
	}//end answer()
}//end class
