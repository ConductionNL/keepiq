<?php

/**
 * Keepiq PassworkSyncController
 *
 * The sync owner's side of the Passwork sync: the narrow call proxy (design D2).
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
	 */
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private PassworkCallProxy $proxy,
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
		$uid = (string) $this->userSession->getUser()?->getUID();
		try {
			$answer = $this->proxy->call(
				uid: $uid,
				request: ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'masterKeyHash' => $masterKeyHash]
			);
		} catch (PassworkSyncException $exception) {
			return new JSONResponse(
				data: ['code' => $exception->getCheck(), 'message' => $exception->getMessage()],
				statusCode: $exception->getStatus()
			);
		}

		return new JSONResponse(data: $answer);
	}//end call()
}//end class
