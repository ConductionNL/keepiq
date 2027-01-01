<?php

/**
 * Tests for the link share recipient metadata migration.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Migration
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Migration;

use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Migration\Version001026Date20261214120000;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The four plain-text columns are added once, nullable, and reach the entity.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareRecipientColumnsMigrationTest extends TestCase {

	public function testAddsTheFourNullableColumns(): void {
		$added   = [];
		$wrapper = $this->wrapper(added: $added, exists: false);

		$result = (new Version001026Date20261214120000())->changeSchema($this->createStub(IOutput::class), fn () => $wrapper, []);

		$this->assertSame($wrapper, $result);
		$this->assertSame(['recipient_name', 'recipient_email', 'environment', 'note'], array_keys($added));
		foreach ($added as $options) {
			$this->assertFalse($options['notnull']);
		}
	}//end testAddsTheFourNullableColumns()

	public function testIsANoopWhenTheColumnsExist(): void {
		$added   = [];
		$wrapper = $this->wrapper(added: $added, exists: true);

		$this->assertNull((new Version001026Date20261214120000())->changeSchema($this->createStub(IOutput::class), fn () => $wrapper, []));
		$this->assertSame([], $added);
	}//end testIsANoopWhenTheColumnsExist()

	public function testIsANoopWithoutTheTable(): void {
		$wrapper = $this->createStub(ISchemaWrapper::class);
		$wrapper->method('hasTable')->willReturn(false);

		$this->assertNull((new Version001026Date20261214120000())->changeSchema($this->createStub(IOutput::class), fn () => $wrapper, []));
	}//end testIsANoopWithoutTheTable()

	public function testTheEntityCarriesTheMetadataAndNeverTheSnapshot(): void {
		$share = new LinkShare();
		$share->setRecipientName('Fatima el Idrissi');
		$share->setRecipientEmail('fatima@zuiddrecht.nl');
		$share->setEnvironment('Zuiddrecht productie');
		$share->setNote('De login voor de nieuwe omgeving.');
		$share->setEncryptedSecretSnapshot('ciphertext');

		$json = $share->jsonSerialize();
		$this->assertSame('Fatima el Idrissi', $json['recipientName']);
		$this->assertSame('fatima@zuiddrecht.nl', $json['recipientEmail']);
		$this->assertSame('Zuiddrecht productie', $json['environment']);
		$this->assertSame('De login voor de nieuwe omgeving.', $json['note']);
		$this->assertArrayNotHasKey('encryptedSecretSnapshot', $json);

		$this->assertNull((new LinkShare())->getNote());
	}//end testTheEntityCarriesTheMetadataAndNeverTheSnapshot()

	/**
	 * A schema whose link share table records addColumn() calls.
	 *
	 * @param array<string,array<string,mixed>> $added  Receives name => options
	 * @param bool                              $exists Whether hasColumn() answers true
	 *
	 * @return ISchemaWrapper
	 */
	private function wrapper(array &$added, bool $exists): ISchemaWrapper {
		$wrapper = $this->createStub(ISchemaWrapper::class);
		$wrapper->method('hasTable')->willReturn(true);
		$wrapper->method('getTable')->willReturn($this->tableDouble(added: $added, exists: $exists));
		return $wrapper;
	}//end wrapper()

	/**
	 * A table double that records addColumn() calls: a mock of the declared
	 * return type where getTable() has one, a plain object where it has none.
	 *
	 * @param array<string,array<string,mixed>> $added  Receives name => options
	 * @param bool                              $exists Whether hasColumn() answers true
	 *
	 * @return object
	 */
	private function tableDouble(array &$added, bool $exists): object {
		$type = (new \ReflectionMethod(ISchemaWrapper::class, 'getTable'))->getReturnType();
		if ($type instanceof \ReflectionNamedType === false) {
			return new class($added, $exists) {
				/** @var array<string,array<string,mixed>> */
				private array $added;

				/**
				 * @param array<string,array<string,mixed>> $added
				 */
				public function __construct(array &$added, private bool $exists) {
					$this->added = &$added;
				}

				public function hasColumn(string $name): bool {
					return $this->exists;
				}

				/**
				 * @param array<string,mixed> $options
				 */
				public function addColumn(string $name, mixed $type, array $options = []): void {
					$this->added[$name] = $options;
				}
			};
		}

		$class = $type->getName();
		$mock  = $this->getMockBuilder($class)->disableOriginalConstructor()->getMock();
		$mock->method('hasColumn')->willReturn($exists);
		$addReturn = (new \ReflectionMethod($class, 'addColumn'))->getReturnType();
		$mock->method('addColumn')->willReturnCallback(
			function (string $name, mixed $colType, array $options = []) use (&$added, $addReturn): mixed {
				$added[$name] = $options;
				if ($addReturn instanceof \ReflectionNamedType && $addReturn->isBuiltin() === false) {
					return $this->createStub($addReturn->getName());
				}

				return null;
			}
		);
		return $mock;
	}//end tableDouble()
}//end class
