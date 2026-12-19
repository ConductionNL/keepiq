<?php

/**
 * Keepiq Application Manager Guard
 *
 * Whether a user may manage an application: an applications admin, or the
 * user who registered it. An unknown application is managed by no one.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/application-mgmt/spec.md#requirement-the-application-page-lists-the-secrets-in-its-vault
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Db\ApplicationMapper;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Who may manage an application.
 *
 * @spec openspec/specs/application-mgmt/spec.md#requirement-the-application-page-lists-the-secrets-in-its-vault
 */
class ApplicationManagerGuard {
	/**
	 * Constructor for ApplicationManagerGuard.
	 *
	 * @param ApplicationMapper            $applications The application mapper (registrant lookup)
	 * @param AdminAreaAuthorizerInterface $areas        Whether the user holds the Applications admin area
	 *
	 * @return void
	 */
	public function __construct(
		private ApplicationMapper $applications,
		private AdminAreaAuthorizerInterface $areas,
	) {
	}//end __construct()

	/**
	 * Whether the user may manage the application.
	 *
	 * @param string $applicationId The application id
	 * @param string $userId        The user
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/application-mgmt/spec.md#requirement-the-application-page-lists-the-secrets-in-its-vault
	 */
	public function authorizesManager(string $applicationId, string $userId): bool {
		if ($this->areas->holds(userId: $userId, areaClass: AdminAreaAuthorizerInterface::APPLICATIONS) === true) {
			return true;
		}

		try {
			return $this->applications->findById($applicationId)->getRegisteredBy() === $userId;
		} catch (DoesNotExistException) {
			return false;
		}
	}//end authorizesManager()
}//end class
