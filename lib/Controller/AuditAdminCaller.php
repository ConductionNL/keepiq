<?php

/**
 * Keepiq AuditAdminCaller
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

use OCA\Keepiq\Settings\AuditAdminSettings;

/**
 * The Audit admin-area gate shared by the compliance-report and SIEM-sink
 * controllers, which run it before any of their logic.
 *
 * Used by a controller with an `IUserSession $userSession` and an
 * `AdminAreaAuthorizerInterface $areas`.
 *
 * @spec exclude Admin-area gate shared by the audit admin controllers
 */
trait AuditAdminCaller {

	/**
	 * The caller's uid when they hold the Audit admin area, else null.
	 *
	 * @return string|null
	 *
	 * @spec exclude Admin-area gate shared by the audit admin controllers
	 */
	private function adminUid(): ?string {
		$user = $this->userSession->getUser();
		if ($user === null || $this->areas->holds(userId: $user->getUID(), areaClass: AuditAdminSettings::class) === false) {
			return null;
		}

		return $user->getUID();
	}//end adminUid()
}//end trait
