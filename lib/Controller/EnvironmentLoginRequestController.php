<?php

/**
 * Keepiq EnvironmentLoginRequestController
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

use InvalidArgumentException;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\Handover\EnvironmentLoginRequest;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Customer service asks for a client admin login of one environment: a
 * secret request the platform fills once, encrypted, filed in the client's
 * customer-service folder.
 *
 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-the-login-arrives-by-a-filled-secret-request-never-in-plaintext-req-elh-003
 */
class EnvironmentLoginRequestController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest                $request     The request
	 * @param IUserSession            $userSession The session
	 * @param EnvironmentLoginRequest $requests    The deposit requests
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private EnvironmentLoginRequest $requests,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Create the request for the environment named in the body (`environmentRef`).
	 *
	 * @param string $clientId       The client organisation id
	 * @param string $environmentRef The environment ref stackiq answered
	 *
	 * @return JSONResponse The secret request, with its fill token, 201
	 *
	 * @openapi-status 400 403 409 410 422 423
	 *
	 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-the-login-arrives-by-a-filled-secret-request-never-in-plaintext-req-elh-003
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	public function create(string $clientId, string $environmentRef=''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Not found', 'check' => 'staff'], statusCode: Http::STATUS_NOT_FOUND);
		}

		try {
			$request = $this->requests->create(staffUid: $user->getUID(), clientOrganisationId: $clientId, environmentRef: $environmentRef);
		} catch (HandoverException $refused) {
			return new JSONResponse(data: ['message' => $refused->getMessage(), 'check' => $refused->getCheck()], statusCode: $refused->getStatus());
		} catch (InvalidArgumentException $refused) {
			$status = $refused->getCode();
			if (in_array($status, [400, 403, 404, 409, 410, 422, 423], true) === false) {
				$status = 400;
			}

			return new JSONResponse(data: ['message' => $refused->getMessage()], statusCode: $status);
		}

		return new JSONResponse(data: $request->jsonSerialize(), statusCode: Http::STATUS_CREATED);
	}//end create()
}//end class
