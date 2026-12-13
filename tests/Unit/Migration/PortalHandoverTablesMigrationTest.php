<?php

/**
 * The portal handover migration creates both tables once.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Migration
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

namespace OCA\Keepiq\Tests\Unit\Migration;

use OCA\Keepiq\Backup\BackupTableRegistry;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Migration\Version001024Date20261213180000 as Step;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * Migration step for keepiq_handovers and keepiq_handover_items (portal-handover 1.1).
 *
 * @spec openspec/changes/portal-handover/design.md
 */
class PortalHandoverTablesMigrationTest extends TestCase {

	/**
	 * On a schema without them, both tables are created with every declared
	 * column, the primary key and the indexes.
	 *
	 * @return void
	 */
	public function testCreatesBothTables(): void {
		$made   = [];
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(false);
		$schema->method('createTable')->willReturnCallback(
			function (string $name) use (&$made): object {
				$made[$name] = ['columns' => [], 'primary' => [], 'indexes' => []];
				return $this->tableDouble(record: $made[$name]);
			}
		);

		$result = (new Step())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertSame([Step::HANDOVERS_TABLE, Step::ITEMS_TABLE], array_keys($made));
		foreach ([Step::HANDOVERS_TABLE => Step::HANDOVERS_DEFINITION, Step::ITEMS_TABLE => Step::ITEMS_DEFINITION] as $table => $definition) {
			$this->assertSame(array_column($definition['columns'], 0), array_keys($made[$table]['columns']), $table);
			$this->assertSame(['id'], $made[$table]['primary'], $table);
			$this->assertSame(array_column($definition['indexes'], 0), $made[$table]['indexes'], $table);
		}

		// The sealed material may be cleared, so it is nullable; nothing else secret is stored.
		$items = $made[Step::ITEMS_TABLE]['columns'];
		$this->assertFalse($items['ciphertext']['notnull']);
		$this->assertFalse($items['wrapped_key']['notnull']);
		$this->assertSame('sent', $items['status']['default']);
	}//end testCreatesBothTables()

	/**
	 * A second run, when both tables exist, changes nothing.
	 *
	 * @return void
	 */
	public function testIsANoopWhenTheTablesExist(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(true);
		$schema->expects($this->never())->method('createTable');

		$this->assertNull((new Step())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []));
	}//end testIsANoopWhenTheTablesExist()

	/**
	 * Index names stay within the identifier length every supported database accepts.
	 *
	 * @return void
	 */
	public function testIndexNamesAreShort(): void {
		foreach ([Step::HANDOVERS_DEFINITION, Step::ITEMS_DEFINITION] as $definition) {
			foreach ($definition['indexes'] as [$name]) {
				$this->assertLessThanOrEqual(27, strlen($name), $name);
			}
		}
	}//end testIndexNamesAreShort()

	/**
	 * A vault backup leaves the handover tables out: a restored item would
	 * come back after it was shown, revoked or expired.
	 *
	 * @return void
	 */
	public function testBackupsLeaveTheHandoverTablesOut(): void {
		$this->assertContains('handovers', BackupTableRegistry::NOT_BACKED_UP);
		$this->assertContains('handover_items', BackupTableRegistry::NOT_BACKED_UP);
		$this->assertNotContains('handovers', BackupTableRegistry::TABLES);
		$this->assertNotContains('handover_items', BackupTableRegistry::TABLES);
	}//end testBackupsLeaveTheHandoverTablesOut()

	/**
	 * A new item starts as sent and carries no sealed material until set.
	 *
	 * @return void
	 */
	public function testANewItemStartsSentWithoutMaterial(): void {
		$item = new HandoverItem();
		$this->assertSame('sent', $item->getStatus());
		$this->assertNull($item->getCiphertext());
		$this->assertNull($item->getWrappedKey());
	}//end testANewItemStartsSentWithoutMaterial()

	/**
	 * A table double recording columns, primary key and indexes.
	 *
	 * @param array<string, mixed> $record Receives what the step declares
	 *
	 * @return object
	 */
	private function tableDouble(array &$record): object {
		$type  = (new \ReflectionMethod(ISchemaWrapper::class, 'createTable'))->getReturnType();
		$class = ($type instanceof \ReflectionNamedType) ? $type->getName() : 'OCP\\DB\\Schema\\ITable';
		$mock  = $this->getMockBuilder($class)->disableOriginalConstructor()->getMock();

		$columnType = (new \ReflectionMethod($class, 'addColumn'))->getReturnType();
		$mock->method('addColumn')->willReturnCallback(
			function (string $name, mixed $colType, array $options = []) use (&$record, $columnType): mixed {
				$record['columns'][$name] = $options;
				if ($columnType instanceof \ReflectionNamedType && $columnType->isBuiltin() === false) {
					return $this->createMock($columnType->getName());
				}

				return null;
			}
		);
		$mock->method('setPrimaryKey')->willReturnCallback(
			function (array $columns) use (&$record, $mock): object {
				$record['primary'] = $columns;
				return $mock;
			}
		);
		$mock->method('addIndex')->willReturnCallback(
			function (array $columns, ?string $name = null) use (&$record, $mock): object {
				$record['indexes'][] = $name;
				return $mock;
			}
		);

		return $mock;
	}//end tableDouble()
}//end class
