<?php

/**
 * Keepiq migration: how a link share's passphrase is passed on
 *
 * @category Migration
 * @package  OCA\Keepiq\Migration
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

namespace OCA\Keepiq\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds `passphrase_delivery` to `keepiq_link_shares`: how the sender passes
 * the passphrase on (`phone`: read out by phone, `known`: the recipient knows
 * it already). Plain text; the passphrase itself never reaches the server
 * (keepiq-share-sender design D1).
 *
 * @spec openspec/changes/keepiq-share-sender/design.md
 */
class Version001027Date20261214140000 extends SimpleMigrationStep {
	/**
	 * The columns this step adds, name => options.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public const COLUMNS = [
		'passphrase_delivery' => ['notnull' => false, 'length' => 16],
	];

	/**
	 * Add the columns where they are missing.
	 *
	 * @param IOutput $output        The migration output
	 * @param Closure $schemaClosure Returns the current schema
	 * @param array   $options       Migration options
	 *
	 * @return ISchemaWrapper|null
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Signature fixed by SimpleMigrationStep.
	 *
	 * @spec openspec/changes/keepiq-share-sender/design.md
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('keepiq_link_shares') === false) {
			return null;
		}

		$table   = $schema->getTable('keepiq_link_shares');
		$changed = false;
		foreach (self::COLUMNS as $column => $columnOptions) {
			if ($table->hasColumn($column) === true) {
				continue;
			}

			$type = Types::STRING;
			if ($column === 'note') {
				$type = Types::TEXT;
			}

			$table->addColumn($column, $type, $columnOptions);
			$changed = true;
		}

		if ($changed === false) {
			return null;
		}

		return $schema;
	}//end changeSchema()
}//end class
