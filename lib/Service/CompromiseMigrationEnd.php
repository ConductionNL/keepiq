<?php

/**
 * Keepiq Compromise Migration End
 *
 * The migration a compromise force-revoke ends: the migration still in
 * progress, its end the administrator did not name, the administrator's
 * reason and who they are.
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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Db\SuiteMigration;

/**
 * The context of ending a migration during AdminSuiteRevocationService::revokeAsCompromise().
 *
 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
 */
final class CompromiseMigrationEnd {

	/**
	 * Capture the migration end.
	 *
	 * @param SuiteMigration $migration The migration still in progress
	 * @param string         $otherId   Its end the administrator did not name
	 * @param string         $reason    The administrator's reason
	 * @param string         $adminUid  The acting administrator
	 *
	 * @return void
	 */
	public function __construct(
		public readonly SuiteMigration $migration,
		public readonly string $otherId,
		public readonly string $reason,
		public readonly string $adminUid,
	) {
	}//end __construct()
}//end class
