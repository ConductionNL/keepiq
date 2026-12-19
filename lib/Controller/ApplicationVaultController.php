<?php

/**
 * Keepiq Application Vault Controller
 *
 * Lists the secrets in an application's vault for the application page: name,
 * address, type and creation date only. Only an applications admin and the
 * user who registered the application see them; anyone else gets an empty
 * list, as for an application with no secrets.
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

use OCA\Keepiq\Db\ApplicationMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The secrets an application holds, as metadata, for those who manage it.
 *
 * @spec openspec/specs/application-mgmt/spec.md#requirement-the-application-page-lists-the-secrets-in-its-vault
 */
class ApplicationVaultController extends OCSController {
	/**
	 * Constructor for ApplicationVaultController.
	 *
	 * @param IRequest                     $request           The request object
	 * @param SecretMapper                 $secretMapper      The secret mapper
	 * @param ApplicationMapper            $applicationMapper The application mapper (registrant guard)
	 * @param IUserSession                 $userSession       The user session
	 * @param AdminAreaAuthorizerInterface $areas             Whether the caller holds the Applications admin area
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretMapper $secretMapper,
		private ApplicationMapper $applicationMapper,
		private IUserSession $userSession,
		private AdminAreaAuthorizerInterface $areas,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The live secrets in an application's vault, without any value.
	 *
	 * @param string $id The application id
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/application-mgmt/spec.md#requirement-the-application-page-lists-the-secrets-in-its-vault
	 */
	#[NoAdminRequired]
	public function index(string $id): JSONResponse {
		$userId = $this->userSession->getUser()?->getUID();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		if ($this->mayManageApplication(applicationId: $id, userId: $userId) === false) {
			return new JSONResponse(data: []);
		}

		$secrets = $this->secretMapper->findByOwner(
			ownerType: 'application',
			ownerId: $id,
			state: SecretMapper::STATE_LIVE
		);

		return new JSONResponse(
			data: array_map(
				static fn (Secret $secret): array => [
					'id'         => $secret->getId(),
					'name'       => $secret->getName(),
					'url'        => $secret->getUrl(),
					'typeId'     => $secret->getTypeId(),
					'created_at' => $secret->getCreatedAt()?->format(DATE_ATOM),
				],
				$secrets
			)
		);
	}//end index()

	/**
	 * Whether the user may see the application's vault: an applications
	 * admin, or the user who registered it.
	 *
	 * @param string $applicationId The application id
	 * @param string $userId        The session user
	 *
	 * @return bool
	 */
	private function mayManageApplication(string $applicationId, string $userId): bool {
		if ($this->areas->holds(userId: $userId, areaClass: AdminAreaAuthorizerInterface::APPLICATIONS) === true) {
			return true;
		}

		try {
			$application = $this->applicationMapper->findById($applicationId);
		} catch (DoesNotExistException) {
			return false;
		}

		return $application->getRegisteredBy() === $userId;
	}//end mayManageApplication()
}//end class
