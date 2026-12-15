<?php

/**
 * Keepiq migration: what the recipient of a link share reads before the passphrase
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
 * Adds the plain-text metadata of a link share to `keepiq_link_shares`: the
 * recipient's name and e-mail, the environment and the sender's note. None of
 * them is a secret; the value stays in the encrypted snapshot. All nullable,
 * so links made before this migration keep working and show less.
 *
 * @psalm-suppress UnusedClass Loaded by the Nextcloud migration framework.
 *
 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
 */
class Version001026Date20261214120000 extends SimpleMigrationStep {
	/**
	 * The columns this step adds, name => options.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public const COLUMNS = [
		'recipient_name'  => ['notnull' => false, 'length' => 255],
		'recipient_email' => ['notnull' => false, 'length' => 255],
		'environment'     => ['notnull' => false, 'length' => 255],
		'note'            => ['notnull' => false],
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
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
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
