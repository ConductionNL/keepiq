<?php

/**
 * Unit tests for the FindsByStringId trait.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use OCA\Keepiq\Db\FindsByStringId;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * The shared single-row query selects everything from the mapper's table where id equals the UUID.
 */
class FindsByStringIdTest extends TestCase {
	/**
	 * A mapper-like host for the trait, reading the table name and connection like a QBMapper.
	 *
	 * @param IDBConnection $db The connection.
	 *
	 * @return object
	 */
	private function host(IDBConnection $db): object {
		return new class($db) {
			use FindsByStringId;

			/**
			 * @param IDBConnection $db The connection.
			 */
			public function __construct(protected IDBConnection $db) {
			}//end __construct()

			/**
			 * @return string
			 */
			public function getTableName(): string {
				return 'keepiq_secrets';
			}//end getTableName()

			/**
			 * @param string $id The UUID.
			 *
			 * @return IQueryBuilder
			 */
			public function query(string $id): IQueryBuilder {
				return $this->stringIdQuery($id);
			}//end query()
		};
	}//end host()

	/**
	 * The query selects all columns of the table and filters on the id with the UUID as a bound parameter.
	 *
	 * @return void
	 */
	public function testQuerySelectsTheRowWhoseIdEqualsTheUuid(): void {
		$expr = $this->createMock(IExpressionBuilder::class);
		$qb = $this->createMock(IQueryBuilder::class);
		$db = $this->createStub(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		$qb->method('expr')->willReturn($expr);
		$qb->expects($this->once())->method('createNamedParameter')->with('uuid-1')->willReturn(':p1');
		$expr->expects($this->once())->method('eq')->with('id', ':p1')->willReturn('id = :p1');
		$qb->expects($this->once())->method('select')->with('*')->willReturnSelf();
		$qb->expects($this->once())->method('from')->with('keepiq_secrets')->willReturnSelf();
		$qb->expects($this->once())->method('where')->with('id = :p1')->willReturnSelf();

		$this->assertSame($qb, $this->host($db)->query('uuid-1'));
	}//end testQuerySelectsTheRowWhoseIdEqualsTheUuid()

	/**
	 * Each call asks the connection for a fresh builder, so two lookups never share state.
	 *
	 * @return void
	 */
	public function testEachLookupUsesAFreshBuilder(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->exactly(2))->method('getQueryBuilder')->willReturnCallback(function () {
			$expr = $this->createStub(IExpressionBuilder::class);
			$qb = $this->createStub(IQueryBuilder::class);
			$qb->method('expr')->willReturn($expr);
			$qb->method('select')->willReturnSelf();
			$qb->method('from')->willReturnSelf();
			$qb->method('where')->willReturnSelf();
			return $qb;
		});

		$host = $this->host($db);
		$this->assertNotSame($host->query('a'), $host->query('b'));
	}//end testEachLookupUsesAFreshBuilder()
}//end class
