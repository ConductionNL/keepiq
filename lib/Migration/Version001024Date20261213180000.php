<?php

/**
 * Keepiq Migration: portal handovers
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
 * Adds `keepiq_handovers` and `keepiq_handover_items` (portal-handover design
 * D2, task 1.1). A handover names the client organisation, the environment and
 * the recipients; each item holds one sealed secret version: AES-256-GCM
 * ciphertext and its nonce, and the content key wrapped with ICrypto. Both
 * ciphertext and wrapped key are nullable, because they are cleared on reveal,
 * revoke and expiry (ADR-008). No secret value is stored in plain text.
 *
 * @psalm-suppress UnusedClass Loaded by the Nextcloud migration framework.
 *
 * @spec openspec/changes/portal-handover/design.md
 */
class Version001024Date20261213180000 extends SimpleMigrationStep {
	/**
	 * The handover table, without prefix in the consolidated schema.
	 *
	 * @var string
	 */
	public const HANDOVERS_TABLE = 'keepiq_handovers';

	/**
	 * The handover item table.
	 *
	 * @var string
	 */
	public const ITEMS_TABLE = 'keepiq_handover_items';

	/**
	 * `keepiq_handovers`, also declared in the consolidated schema
	 * (Version001000Date20260908000000::SCHEMA) so a fresh install and the
	 * backup registry know it.
	 *
	 * @var array<string, list<mixed>>
	 */
	public const HANDOVERS_DEFINITION = [
		'columns' => [
			['id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['client_organisation_id', Types::STRING, ['notnull' => true, 'length' => 255]],
			['client_organisation_name', Types::STRING, ['notnull' => false, 'length' => 255]],
			['environment_ref', Types::STRING, ['notnull' => true, 'length' => 255]],
			['environment_label', Types::STRING, ['notnull' => false, 'length' => 255]],
			['recipients', Types::TEXT, ['notnull' => true]],
			['note', Types::TEXT, ['notnull' => false]],
			['expires_at', Types::DATETIME, ['notnull' => true]],
			['confirmation_required', Types::BOOLEAN, ['notnull' => false, 'default' => false]],
			['rotation_allowed', Types::BOOLEAN, ['notnull' => false, 'default' => false]],
			['created_by', Types::STRING, ['notnull' => true, 'length' => 64]],
			['created_at', Types::DATETIME, ['notnull' => true]],
			['resend_of', Types::STRING, ['notnull' => false, 'length' => 36]],
		],
		'primary' => ['id'],
		'indexes' => [
			['keepiq_ho_client', ['client_organisation_id']],
			['keepiq_ho_expires', ['expires_at']],
		],
		'uniqueIndexes' => [],
	];

	/**
	 * `keepiq_handover_items`, also declared in the consolidated schema.
	 *
	 * @var array<string, list<mixed>>
	 */
	public const ITEMS_DEFINITION = [
		'columns' => [
			['id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['handover_id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['secret_id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['secret_version', Types::INTEGER, ['notnull' => true, 'default' => 1]],
			['label', Types::STRING, ['notnull' => true, 'length' => 255]],
			['type', Types::STRING, ['notnull' => true, 'length' => 20]],
			['field_labels', Types::TEXT, ['notnull' => true]],
			['ciphertext', Types::BLOB, ['notnull' => false]],
			['nonce', Types::STRING, ['notnull' => false, 'length' => 32]],
			['wrapped_key', Types::TEXT, ['notnull' => false]],
			['status', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'sent']],
			['revealed_by', Types::STRING, ['notnull' => false, 'length' => 255]],
			['revealed_by_name', Types::STRING, ['notnull' => false, 'length' => 255]],
			['revealed_at', Types::DATETIME, ['notnull' => false]],
			['revoked_by', Types::STRING, ['notnull' => false, 'length' => 64]],
			['revoked_at', Types::DATETIME, ['notnull' => false]],
			['revoke_reason', Types::TEXT, ['notnull' => false]],
		],
		'primary' => ['id'],
		'indexes' => [
			['keepiq_hoi_handover', ['handover_id']],
			['keepiq_hoi_secret', ['secret_id']],
			['keepiq_hoi_status', ['status']],
		],
		'uniqueIndexes' => [],
	];

	/**
	 * Create the tables that do not exist yet.
	 *
	 * @param IOutput $output The migration output
	 * @param Closure $schemaClosure Returns the current schema
	 * @param array<string, mixed> $options The migration options
	 *
	 * @return ISchemaWrapper|null The changed schema, or null when nothing changed
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Signature fixed by SimpleMigrationStep.
	 *
	 * @spec openspec/changes/portal-handover/design.md
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema  = $schemaClosure();
		$changed = false;

		foreach ([self::HANDOVERS_TABLE => self::HANDOVERS_DEFINITION, self::ITEMS_TABLE => self::ITEMS_DEFINITION] as $tableName => $definition) {
			if ($schema->hasTable($tableName) === true) {
				continue;
			}

			$table = $schema->createTable($tableName);
			foreach ($definition['columns'] as [$column, $type, $columnOptions]) {
				$table->addColumn($column, $type, $columnOptions);
			}

			$table->setPrimaryKey($definition['primary']);
			foreach ($definition['indexes'] as [$indexName, $columns]) {
				$table->addIndex($columns, $indexName);
			}

			$changed = true;
		}

		if ($changed === false) {
			return null;
		}

		return $schema;
	}//end changeSchema()
}//end class
