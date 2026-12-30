<?php

/**
 * Unit tests for the FindsByColumn and RepointsPartners mapper traits.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FindsByColumn;
use OCA\Keepiq\Db\RepointsPartners;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The shared single-column lookup and the partner repoint, run against a
 * recording query builder.
 */
#[CoversTrait(FindsByColumn::class)]
#[CoversTrait(RepointsPartners::class)]
#[UsesClass(FederatedShare::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class MapperQueryTraitsTest extends TestCase {

	/**
	 * A query builder that returns itself from the fluent calls and records the clauses.
	 *
	 * @param array<string,array<int,mixed>> $calls The recorded calls, by method name.
	 *
	 * @return IQueryBuilder&MockObject
	 */
	private function builder(array &$calls): IQueryBuilder {
		$expr = $this->createStub(IExpressionBuilder::class);
		$expr->method('eq')->willReturnCallback(
			static fn ($a, $b) => "eq($a,$b)"
		);
		$expr->method('notIn')->willReturnCallback(
			static fn ($a, $b) => "notIn($a,$b)"
		);

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnCallback(
			static function ($value) use (&$calls): string {
				$calls['param'][] = $value;
				return ':p' . count($calls['param']);
			}
		);
		foreach (['select', 'from', 'where', 'andWhere', 'update', 'set'] as $method) {
			$qb->method($method)->willReturnCallback(
				function (...$args) use (&$calls, $method, $qb) {
					$calls[$method][] = array_values(array_filter($args, static fn ($a): bool => $a !== null));
					return $qb;
				}
			);
		}

		return $qb;
	}//end builder()

	/**
	 * A mapper stand-in using both traits over the given query builder.
	 *
	 * @param IQueryBuilder $qb The builder its connection hands out.
	 *
	 * @return object
	 */
	private function mapper(IQueryBuilder $qb): object {
		$db = $this->createStub(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return new class($db) {
			use FindsByColumn;
			use RepointsPartners;

			/**
			 * Constructor.
			 *
			 * @param IDBConnection $db The connection.
			 */
			public function __construct(
				protected IDBConnection $db,
			) {
			}

			/**
			 * The table the traits query.
			 *
			 * @return string
			 */
			public function getTableName(): string {
				return 'keepiq_shares';
			}

			/**
			 * Expose the lookup query.
			 *
			 * @param string $column The column.
			 * @param string $value The value.
			 *
			 * @return IQueryBuilder
			 */
			public function lookup(string $column, string $value): IQueryBuilder {
				return $this->columnQuery($column, $value);
			}

			/**
			 * Expose the partnerless query.
			 *
			 * @param string[] $ids The partners that exist.
			 *
			 * @return IQueryBuilder
			 */
			public function without(array $ids): IQueryBuilder {
				return $this->withoutPartnerQuery($ids);
			}
		};
	}//end mapper()

	/**
	 * The lookup selects every column of the table where the column equals the value.
	 *
	 * @return void
	 */
	public function testTheLookupSelectsTheRowsWhoseColumnEqualsTheValue(): void {
		$calls = [];
		$qb = $this->builder(calls: $calls);

		$result = $this->mapper(qb: $qb)->lookup(column: 'secret_id', value: 's-1');

		$this->assertSame(expected: $qb, actual: $result);
		$this->assertSame(expected: [['*']], actual: $calls['select']);
		$this->assertSame(expected: [['keepiq_shares']], actual: $calls['from']);
		$this->assertSame(expected: [['eq(secret_id,:p1)']], actual: $calls['where']);
		$this->assertSame(expected: ['s-1'], actual: $calls['param']);
	}//end testTheLookupSelectsTheRowsWhoseColumnEqualsTheValue()

	/**
	 * With no partners left every row is orphaned, so there is no where clause.
	 *
	 * @return void
	 */
	public function testWithNoPartnersEveryRowCountsAsPartnerless(): void {
		$calls = [];
		$this->mapper(qb: $this->builder(calls: $calls))->without(ids: []);

		$this->assertArrayNotHasKey(key: 'where', array: $calls);
	}//end testWithNoPartnersEveryRowCountsAsPartnerless()

	/**
	 * With partners, only rows naming none of them are selected.
	 *
	 * @return void
	 */
	public function testRowsNamingNoExistingPartnerAreSelected(): void {
		$calls = [];
		$this->mapper(qb: $this->builder(calls: $calls))->without(ids: [3 => 'p-a', 7 => 'p-b']);

		$this->assertSame(expected: [['p-a', 'p-b']], actual: $calls['param']);
		$this->assertSame(expected: [['notIn(partner_id,:p1)']], actual: $calls['where']);
	}//end testRowsNamingNoExistingPartnerAreSelected()

	/**
	 * A repoint only changes the row while it still names the partner it was read with.
	 *
	 * @return void
	 */
	public function testARepointOnlyTouchesTheRowWhileItNamesTheOldPartner(): void {
		$calls = [];
		$qb = $this->builder(calls: $calls);
		$qb->method('executeStatement')->willReturn(1);

		$row = new FederatedShare();
		$row->setId('row-1');
		$row->setPartnerId('old');

		$changed = $this->mapper(qb: $qb)->repointPartner(row: $row, to: 'new');

		$this->assertSame(expected: 1, actual: $changed);
		$this->assertSame(expected: [['keepiq_shares']], actual: $calls['update']);
		$this->assertSame(expected: [['partner_id', ':p1']], actual: $calls['set']);
		$this->assertSame(expected: [['eq(id,:p2)']], actual: $calls['where']);
		$this->assertSame(expected: [['eq(partner_id,:p3)']], actual: $calls['andWhere']);
		$this->assertSame(expected: ['new', 'row-1', 'old'], actual: $calls['param']);
	}//end testARepointOnlyTouchesTheRowWhileItNamesTheOldPartner()
}//end class
