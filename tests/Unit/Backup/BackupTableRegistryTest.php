<?php

/**
 * Keepiq BackupTableRegistry Test
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Backup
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

namespace OCA\Keepiq\Tests\Unit\Backup;

use OCA\Keepiq\Backup\BackupTableRegistry;
use OCA\Keepiq\Migration\Version001000Date20260908000000;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * The backup table list matches the consolidated schema, so a new table can
 * never be left out of a backup without a decision.
 */
#[CoversClass(BackupTableRegistry::class)]
class BackupTableRegistryTest extends TestCase {

	/**
	 * The full target schema of the consolidated migration, keyed by unprefixed table.
	 *
	 * @return array<string, array{columns: list<array{0: string, 1: string, 2: array<string, mixed>}>}>
	 */
	private function schema(): array {
		$constant = new ReflectionClassConstant(Version001000Date20260908000000::class, 'SCHEMA');

		return $constant->getValue();
	}//end schema()

	/**
	 * Every table of the schema is either backed up or left out on purpose, and nothing else is listed.
	 *
	 * @return void
	 */
	public function testEveryTableIsBackedUpOrLeftOutOnPurpose(): void {
		$schemaTables = array_keys($this->schema());
		sort($schemaTables);

		$listed = array_merge(BackupTableRegistry::TABLES, BackupTableRegistry::NOT_BACKED_UP);
		sort($listed);

		$this->assertSame($schemaTables, $listed);
	}//end testEveryTableIsBackedUpOrLeftOutOnPurpose()

	/**
	 * A table is never both backed up and left out, and none is listed twice.
	 *
	 * @return void
	 */
	public function testTheListsHaveNoOverlapOrDuplicates(): void {
		$this->assertSame([], array_values(array_intersect(BackupTableRegistry::TABLES, BackupTableRegistry::NOT_BACKED_UP)));
		$this->assertSame(BackupTableRegistry::TABLES, array_values(array_unique(BackupTableRegistry::TABLES)));
		$this->assertSame(BackupTableRegistry::NOT_BACKED_UP, array_values(array_unique(BackupTableRegistry::NOT_BACKED_UP)));
	}//end testTheListsHaveNoOverlapOrDuplicates()

	/**
	 * The backed-up tables come in a stable, sorted order, so an archive's file list does not depend on edit history.
	 *
	 * @return void
	 */
	public function testTablesAreInSortedOrder(): void {
		$sorted = BackupTableRegistry::TABLES;
		sort($sorted, SORT_STRING);

		$this->assertSame($sorted, BackupTableRegistry::TABLES);
	}//end testTablesAreInSortedOrder()

	/**
	 * Client handovers and share-save stages are never written to an archive (ADR-008).
	 *
	 * @return void
	 */
	public function testShortLivedStateIsLeftOut(): void {
		foreach (['share_save_stages', 'handovers', 'handover_items', 'rotation_requests'] as $table) {
			$this->assertContains($table, BackupTableRegistry::NOT_BACKED_UP);
			$this->assertNotContains($table, BackupTableRegistry::TABLES);
		}
	}//end testShortLivedStateIsLeftOut()

	/**
	 * The sequences a restore resets are exactly the backed-up tables whose `id` autoincrements.
	 *
	 * @return void
	 */
	public function testAutoincrementListsExactlyTheTablesWithASequence(): void {
		$withSequence = [];
		foreach ($this->schema() as $table => $definition) {
			foreach ($definition['columns'] as $column) {
				if ($column[0] === 'id' && ($column[2]['autoincrement'] ?? false) === true) {
					$withSequence[] = $table;
				}
			}
		}

		sort($withSequence);
		$listed = BackupTableRegistry::AUTOINCREMENT;
		sort($listed);

		$this->assertSame($withSequence, $listed);
		$this->assertSame([], array_values(array_diff(BackupTableRegistry::AUTOINCREMENT, BackupTableRegistry::TABLES)));
	}//end testAutoincrementListsExactlyTheTablesWithASequence()

	/**
	 * Every Keepiq table carries the app prefix.
	 *
	 * @return void
	 */
	public function testPrefixIsTheAppPrefix(): void {
		$this->assertSame('keepiq_', BackupTableRegistry::PREFIX);
	}//end testPrefixIsTheAppPrefix()
}//end class
