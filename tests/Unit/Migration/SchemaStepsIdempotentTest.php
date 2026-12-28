<?php

/**
 * Schema migration steps without their own test: each creates or extends its
 * tables once and is a no-op on a second run.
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

use OCA\Keepiq\Migration\Version001001Date20260930000000;
use OCA\Keepiq\Migration\Version001002Date20260930120000;
use OCA\Keepiq\Migration\Version001003Date20261002000000;
use OCA\Keepiq\Migration\Version001004Date20261002120000;
use OCA\Keepiq\Migration\Version001004Date20261002130000;
use OCA\Keepiq\Migration\Version001007Date20261002180000;
use OCA\Keepiq\Migration\Version001009Date20261002182000;
use OCA\Keepiq\Migration\Version001010Date20261002183000;
use OCA\Keepiq\Migration\Version001011Date20261002230000;
use OCA\Keepiq\Migration\Version001013Date20261013120000;
use OCA\Keepiq\Migration\Version001014Date20261019120000;
use OCA\Keepiq\Migration\Version001020Date20261114090000;
use OCA\Keepiq\Migration\Version001020Date20261114120000;
use OCA\Keepiq\Migration\Version001021Date20261115090000;
use OCA\Keepiq\Migration\Version001022Date20261117120000;
use OCA\Keepiq\Migration\Version001022Date20261117160000;
use OCA\Keepiq\Migration\Version001024Date20261212200000;
use OCA\Keepiq\Migration\Version001025Date20261213200000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A table stand-in that remembers what a step added, for servers whose
 * ISchemaWrapper::getTable() declares no return type.
 */
final class RememberingTable {

	/** @var array<string,true> */
	public array $columns = [];

	/** @var array<string,true> */
	public array $indexes = [];

	public function hasColumn(string $name): bool {
		return isset($this->columns[$name]);
	}

	public function hasIndex(string $name): bool {
		return isset($this->indexes[$name]);
	}

	/**
	 * @param array<string,mixed> $options
	 */
	public function addColumn(string $name, mixed $type, array $options = []): self {
		$this->columns[$name] = true;
		return $this;
	}

	/**
	 * @param array<int,string> $columns
	 */
	public function addIndex(array $columns, ?string $name = null): self {
		$this->indexes[$name ?? implode('_', $columns)] = true;
		return $this;
	}

	/**
	 * @param array<int,string> $columns
	 */
	public function addUniqueIndex(array $columns, ?string $name = null): self {
		$this->indexes[$name ?? implode('_', $columns)] = true;
		return $this;
	}

	/**
	 * @param array<int,string> $columns
	 */
	public function setPrimaryKey(array $columns): self {
		return $this;
	}
}//end class

/**
 * The create-or-extend migration steps behave the same way on every table.
 *
 * @spec exclude Migration plumbing: every schema step builds its table once and leaves a second run alone; no domain behaviour.
 */
class SchemaStepsIdempotentTest extends TestCase {

	/**
	 * What the steps built so far in a test: "table x", "column x", "index x".
	 *
	 * @var array<int,string>
	 */
	private array $log = [];

	/**
	 * Every step, by class name.
	 *
	 * @return array<string,array{0:class-string<SimpleMigrationStep>}>
	 */
	public static function steps(): array {
		$classes = [
			Version001001Date20260930000000::class,
			Version001002Date20260930120000::class,
			Version001003Date20261002000000::class,
			Version001004Date20261002120000::class,
			Version001004Date20261002130000::class,
			Version001007Date20261002180000::class,
			Version001009Date20261002182000::class,
			Version001010Date20261002183000::class,
			Version001011Date20261002230000::class,
			Version001013Date20261013120000::class,
			Version001014Date20261019120000::class,
			Version001020Date20261114090000::class,
			Version001020Date20261114120000::class,
			Version001021Date20261115090000::class,
			Version001022Date20261117120000::class,
			Version001022Date20261117160000::class,
			Version001024Date20261212200000::class,
			Version001025Date20261213200000::class,
		];
		$cases = [];
		foreach ($classes as $class) {
			$cases[substr($class, strrpos($class, '\\') + 1)] = [$class];
		}

		return $cases;
	}//end steps()

	/**
	 * On a schema that has the tables, a step builds something once and a
	 * second run builds nothing more.
	 *
	 * @param class-string<SimpleMigrationStep> $class The step under test
	 *
	 *
	 * @return void
	 */
	#[DataProvider('steps')]
	public function testAnExistingTableIsExtendedOnceThenLeftAlone(string $class): void {
		$tables = [];
		$wrapper = $this->wrapper(tables: $tables, seeded: true);
		$step = new $class();

		$step->changeSchema($this->createMock(IOutput::class), fn () => $wrapper, []);
		$built = $this->log;
		$step->changeSchema($this->createMock(IOutput::class), fn () => $wrapper, []);

		$this->assertSame($built, $this->log, $class . ' builds nothing on a second run');
	}//end testAnExistingTableIsExtendedOnceThenLeftAlone()

	/**
	 * On an empty schema a step either builds its tables or, when it only
	 * extends tables an earlier step builds, leaves the schema alone; a second
	 * run builds nothing more.
	 *
	 * @param class-string<SimpleMigrationStep> $class The step under test
	 *
	 *
	 * @return void
	 */
	#[DataProvider('steps')]
	public function testAnEmptySchemaIsBuiltOrSkippedAndThenStable(string $class): void {
		$tables = [];
		$wrapper = $this->wrapper(tables: $tables, seeded: false);
		$step = new $class();

		$first = $step->changeSchema($this->createMock(IOutput::class), fn () => $wrapper, []);
		$this->assertTrue($first === null || $first === $wrapper);
		$built = $this->log;
		$this->assertTrue($tables === [] || $first === $wrapper, $class . ' reports the schema when it built a table');

		$step->changeSchema($this->createMock(IOutput::class), fn () => $wrapper, []);
		$this->assertSame($built, $this->log, $class . ' builds nothing on a second run');
	}//end testAnEmptySchemaIsBuiltOrSkippedAndThenStable()

	/**
	 * An empty table of the type getTable() declares, remembering what is added.
	 *
	 * @return object
	 */
	private function table(): object {
		$type = (new \ReflectionMethod(ISchemaWrapper::class, 'getTable'))->getReturnType();
		if ($type instanceof \ReflectionNamedType === false) {
			return new RememberingTable();
		}

		$memory = new RememberingTable();
		$mock = $this->createMock($type->getName());
		$mock->method('hasColumn')->willReturnCallback(fn (string $n): bool => $memory->hasColumn($n));
		$mock->method('hasIndex')->willReturnCallback(fn (string $n): bool => $memory->hasIndex($n));
		$mock->method('addColumn')->willReturnCallback(
			function (string $name, mixed $colType, array $options = []) use ($memory) {
				$this->log[] = 'column ' . $name;
				$memory->addColumn($name, $colType, $options);
				return $this->createMock(\OCP\DB\Schema\IColumn::class);
			}
		);
		$mock->method('addIndex')->willReturnCallback(
			function (array $columns, ?string $name = null) use ($memory, $mock) {
				$this->log[] = 'index ' . implode(',', $columns);
				$memory->addIndex($columns, $name);
				return $mock;
			}
		);
		$mock->method('addUniqueIndex')->willReturnCallback(
			function (array $columns, ?string $name = null) use ($memory, $mock) {
				$this->log[] = 'unique ' . implode(',', $columns);
				$memory->addUniqueIndex($columns, $name);
				return $mock;
			}
		);
		$mock->method('setPrimaryKey')->willReturnSelf();

		return $mock;
	}//end table()

	/**
	 * A schema wrapper over an in-memory set of tables.
	 *
	 * @param array<string,object> $tables Receives the tables by name
	 * @param bool $seeded Whether every named table already exists
	 *
	 * @return ISchemaWrapper
	 */
	private function wrapper(array &$tables, bool $seeded): ISchemaWrapper {
		$wrapper = $this->createMock(ISchemaWrapper::class);
		$wrapper->method('hasTable')->willReturnCallback(
			function (string $name) use (&$tables, $seeded): bool {
				if ($seeded === true && isset($tables[$name]) === false) {
					// A seeded schema holds the table the step asks about, empty.
					$tables[$name] = $this->table();
				}

				return isset($tables[$name]);
			}
		);
		$wrapper->method('getTable')->willReturnCallback(
			function (string $name) use (&$tables) {
				return $tables[$name];
			}
		);
		$wrapper->method('createTable')->willReturnCallback(
			function (string $name) use (&$tables) {
				$this->log[] = 'table ' . $name;
				$tables[$name] = $this->table();
				return $tables[$name];
			}
		);

		return $wrapper;
	}//end wrapper()
}//end class
