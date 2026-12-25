<?php

/**
 * Keepiq Migration Failure Key
 *
 * Which record a migration failure is about: the migration, the store the
 * record lives in and the record's id. A failure is unique by this key.
 *
 * @category Db
 * @package  OCA\Keepiq\Db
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

namespace OCA\Keepiq\Db;

/**
 * The identity of one failed migration record.
 */
final class MigrationFailureKey {

	/**
	 * Constructor.
	 *
	 * @param string $migrationId The migration
	 * @param string $store       The store the record lives in
	 * @param string $recordId    The failing record's id
	 */
	public function __construct(
		public readonly string $migrationId,
		public readonly string $store,
		public readonly string $recordId,
	) {
	}//end __construct()
}//end class
