<?php

/**
 * Keepiq Version001025Date20261213200000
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
 * Passwork sync: the vault to team folder map and the item to secret map, in
 * keepiq's own tables (passwork-sync design D4). Neither holds a secret value
 * or a name: ids, a fingerprint, attachment id pairs and run times only.
 *
 * @spec openspec/changes/passwork-sync/tasks.md#task-3.2
 */
class Version001025Date20261213200000 extends SimpleMigrationStep {
	/**
	 * Column definitions per table: name, type, options.
	 *
	 * @var array<string, array<int, array{0: string, 1: string, 2: array<string, mixed>}>>
	 */
	public const TABLES = [
		'keepiq_passwork_vault_map' => [
			['id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['passwork_vault_id', Types::STRING, ['notnull' => true, 'length' => 64]],
			['team_folder_id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['sync_owner', Types::STRING, ['notnull' => true, 'length' => 64]],
			['enabled', Types::BOOLEAN, ['notnull' => false, 'default' => true]],
			['created_at', Types::DATETIME, ['notnull' => true]],
			['updated_at', Types::DATETIME, ['notnull' => false]],
		],
		'keepiq_passwork_item_map' => [
			['id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['vault_map_id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['passwork_item_id', Types::STRING, ['notnull' => true, 'length' => 64]],
			['secret_id', Types::STRING, ['notnull' => true, 'length' => 64]],
			['fingerprint', Types::STRING, ['notnull' => true, 'length' => 64]],
			['attachments', Types::TEXT, ['notnull' => false]],
			['last_run_at', Types::DATETIME, ['notnull' => true]],
		],
	];

	/**
	 * Indexes per table: name, columns, unique.
	 *
	 * @var array<string, array<int, array{0: string, 1: array<int, string>, 2: bool}>>
	 */
	public const INDEXES = [
		'keepiq_passwork_vault_map' => [
			['keepiq_pwv_vault', ['passwork_vault_id'], true],
		],
		'keepiq_passwork_item_map' => [
			['keepiq_pwi_item', ['passwork_item_id'], true],
			['keepiq_pwi_vault_map', ['vault_map_id'], false],
			['keepiq_pwi_secret', ['secret_id'], false],
		],
	];

	/**
	 * Create the two tables when they do not exist yet.
	 *
	 * @param IOutput $output        The output
	 * @param Closure $schemaClosure Returns the schema
	 * @param array   $options       The options
	 *
	 * @return ISchemaWrapper|null
	 *
	 * @spec openspec/changes/passwork-sync/tasks.md#task-3.2
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema  = $schemaClosure();
		$changed = false;

		foreach (self::TABLES as $tableName => $columns) {
			if ($schema->hasTable($tableName) === true) {
				continue;
			}

			$table = $schema->createTable($tableName);
			foreach ($columns as [$column, $type, $columnOptions]) {
				$table->addColumn($column, $type, $columnOptions);
			}

			$table->setPrimaryKey(['id']);
			foreach (self::INDEXES[$tableName] as [$indexName, $indexColumns, $unique]) {
				if ($unique === true) {
					$table->addUniqueIndex($indexColumns, $indexName);
					continue;
				}

				$table->addIndex($indexColumns, $indexName);
			}

			$changed = true;
		}

		if ($changed === false) {
			return null;
		}

		return $schema;
	}//end changeSchema()
}//end class
