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

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\ApplicationManagerGuard;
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
	 * @param IRequest                $request      The request object
	 * @param SecretMapper            $secretMapper The secret mapper
	 * @param ApplicationManagerGuard $managers     Who may manage an application
	 * @param IUserSession            $userSession  The user session
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private SecretMapper $secretMapper,
		private ApplicationManagerGuard $managers,
		private IUserSession $userSession,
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

		if ($this->managers->authorizesManager(applicationId: $id, userId: $userId) === false) {
			return new JSONResponse(data: []);
		}

		return new JSONResponse(data: array_map(self::metadata(...), $this->liveSecretsOf(applicationId: $id)));
	}//end index()

	/**
	 * The live secrets owned by the application.
	 *
	 * @param string $applicationId The application id
	 *
	 * @return Secret[]
	 */
	private function liveSecretsOf(string $applicationId): array {
		return $this->secretMapper->findByOwner(
			filter: new SecretListFilter(ownerType: 'application', ownerId: $applicationId, state: SecretMapper::STATE_LIVE)
		);
	}//end liveSecretsOf()

	/**
	 * What the application page shows of a secret: never a value.
	 *
	 * @param Secret $secret The secret
	 *
	 * @return array<string,string|null>
	 */
	private static function metadata(Secret $secret): array {
		return [
			'id'         => $secret->getId(),
			'name'       => $secret->getName(),
			'url'        => $secret->getUrl(),
			'typeId'     => $secret->getTypeId(),
			'created_at' => $secret->getCreatedAt()?->format(DATE_ATOM),
		];
	}//end metadata()
}//end class
