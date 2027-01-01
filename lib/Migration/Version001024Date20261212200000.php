<?php

/**
 * Keepiq Version001024Date20261212200000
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
 * Client credential handover: the handover, its items and client rotation
 * requests, in keepiq's own tables (ADR-001, ADR-008).
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
 */
class Version001024Date20261212200000 extends SimpleMigrationStep {
	/**
	 * Column definitions per table: name, type, options.
	 *
	 * @var array<string, array<int, array{0: string, 1: string, 2: array<string, mixed>}>>
	 */
	public const TABLES = [
		'keepiq_handovers' => [
			['id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['client_organisation_id', Types::STRING, ['notnull' => true, 'length' => 64]],
			['client_organisation_name', Types::STRING, ['notnull' => true, 'length' => 255]],
			['environment_ref', Types::STRING, ['notnull' => true, 'length' => 255]],
			['environment_label', Types::STRING, ['notnull' => true, 'length' => 255]],
			['recipients', Types::TEXT, ['notnull' => true]],
			['note', Types::TEXT, ['notnull' => false]],
			['expires_at', Types::DATETIME, ['notnull' => true]],
			['confirmation_required', Types::BOOLEAN, ['notnull' => false, 'default' => false]],
			['rotation_allowed', Types::BOOLEAN, ['notnull' => false, 'default' => false]],
			['created_by', Types::STRING, ['notnull' => true, 'length' => 64]],
			['created_by_name', Types::STRING, ['notnull' => true, 'length' => 255]],
			['created_at', Types::DATETIME, ['notnull' => true]],
			['resend_of', Types::STRING, ['notnull' => false, 'length' => 36]],
			['rotation_request_id', Types::STRING, ['notnull' => false, 'length' => 36]],
		],
		'keepiq_handover_items' => [
			['id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['handover_id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['secret_id', Types::STRING, ['notnull' => true, 'length' => 64]],
			['secret_version', Types::INTEGER, ['notnull' => true, 'default' => 0]],
			['label', Types::STRING, ['notnull' => true, 'length' => 255]],
			['type', Types::STRING, ['notnull' => true, 'length' => 32]],
			['field_labels', Types::TEXT, ['notnull' => true]],
			['ciphertext', Types::TEXT, ['notnull' => false]],
			['nonce', Types::STRING, ['notnull' => false, 'length' => 32]],
			['wrapped_key', Types::TEXT, ['notnull' => false]],
			['status', Types::STRING, ['notnull' => true, 'length' => 32]],
			['status_before', Types::STRING, ['notnull' => false, 'length' => 32]],
			['expires_at', Types::DATETIME, ['notnull' => true]],
			['revealed_by', Types::STRING, ['notnull' => false, 'length' => 255]],
			['revealed_by_name', Types::STRING, ['notnull' => false, 'length' => 255]],
			['revealed_at', Types::DATETIME, ['notnull' => false]],
			['confirmed_by', Types::STRING, ['notnull' => false, 'length' => 255]],
			['confirmed_by_name', Types::STRING, ['notnull' => false, 'length' => 255]],
			['confirmed_at', Types::DATETIME, ['notnull' => false]],
			['revoked_by', Types::STRING, ['notnull' => false, 'length' => 64]],
			['revoked_at', Types::DATETIME, ['notnull' => false]],
			['revoke_reason', Types::STRING, ['notnull' => false, 'length' => 500]],
			['expired_at', Types::DATETIME, ['notnull' => false]],
			['expire_reason', Types::STRING, ['notnull' => false, 'length' => 32]],
			['replaced_at', Types::DATETIME, ['notnull' => false]],
			['reminded_at', Types::DATETIME, ['notnull' => false]],
			['client_reminded_at', Types::DATETIME, ['notnull' => false]],
			['staff_reminded_at', Types::DATETIME, ['notnull' => false]],
			['throttled_attempts', Types::INTEGER, ['notnull' => true, 'default' => 0]],
			['created_at', Types::DATETIME, ['notnull' => true]],
		],
		'keepiq_rotation_requests' => [
			['id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['reference', Types::STRING, ['notnull' => true, 'length' => 32]],
			['item_id', Types::STRING, ['notnull' => true, 'length' => 36]],
			['secret_id', Types::STRING, ['notnull' => true, 'length' => 64]],
			['client_organisation_id', Types::STRING, ['notnull' => true, 'length' => 64]],
			['requested_by', Types::STRING, ['notnull' => true, 'length' => 255]],
			['requested_by_name', Types::STRING, ['notnull' => true, 'length' => 255]],
			['reason', Types::STRING, ['notnull' => true, 'length' => 32]],
			['urgency', Types::STRING, ['notnull' => true, 'length' => 32]],
			['note', Types::TEXT, ['notnull' => false]],
			['notify', Types::TEXT, ['notnull' => true]],
			['deadline_at', Types::DATETIME, ['notnull' => false]],
			['agreement_label', Types::STRING, ['notnull' => false, 'length' => 255]],
			['state', Types::STRING, ['notnull' => true, 'length' => 32]],
			['incident', Types::BOOLEAN, ['notnull' => false, 'default' => false]],
			['step_vault_at', Types::DATETIME, ['notnull' => false]],
			['step_vault_by', Types::STRING, ['notnull' => false, 'length' => 64]],
			['step_target_at', Types::DATETIME, ['notnull' => false]],
			['step_target_by', Types::STRING, ['notnull' => false, 'length' => 64]],
			['steps_skipped', Types::BOOLEAN, ['notnull' => false, 'default' => false]],
			['step_handover_at', Types::DATETIME, ['notnull' => false]],
			['follow_up_handover_id', Types::STRING, ['notnull' => false, 'length' => 36]],
			['decline_reason', Types::STRING, ['notnull' => false, 'length' => 1000]],
			['declined_by', Types::STRING, ['notnull' => false, 'length' => 64]],
			['created_at', Types::DATETIME, ['notnull' => true]],
			['closed_at', Types::DATETIME, ['notnull' => false]],
		],
	];

	/**
	 * Indexes per table: name, columns, unique.
	 *
	 * @var array<string, array<int, array{0: string, 1: array<int, string>, 2: bool}>>
	 */
	public const INDEXES = [
		'keepiq_handovers' => [
			['keepiq_ho_client', ['client_organisation_id'], false],
			['keepiq_ho_created', ['created_at'], false],
		],
		'keepiq_handover_items' => [
			['keepiq_hoi_handover', ['handover_id'], false],
			['keepiq_hoi_status_exp', ['status', 'expires_at'], false],
			['keepiq_hoi_secret', ['secret_id'], false],
		],
		'keepiq_rotation_requests' => [
			['keepiq_rr_reference', ['reference'], true],
			['keepiq_rr_item', ['item_id'], false],
			['keepiq_rr_follow_up', ['follow_up_handover_id'], false],
		],
	];

	/**
	 * Create the three tables when they do not exist yet.
	 *
	 * @param IOutput $output        The output
	 * @param Closure $schemaClosure Returns the schema
	 * @param array   $options       The options
	 *
	 * @return ISchemaWrapper|null
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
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
