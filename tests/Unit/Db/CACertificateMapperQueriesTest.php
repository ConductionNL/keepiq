<?php

/**
 * CACertificateMapper against a recording connection.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\CACertificate;
use OCA\Keepiq\Db\CACertificateMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * The active-intermediate and newest-root lookups and the expiring-soon listing.
 */
#[CoversClass(CACertificateMapper::class)]
#[UsesClass(CACertificate::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class CACertificateMapperQueriesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * The mapper over a recording connection.
	 *
	 * @return CACertificateMapper
	 */
	private function mapper(): CACertificateMapper {
		return new CACertificateMapper($this->recordingConnection());
	}//end mapper()

	/**
	 * The active intermediate is the intermediate flagged active.
	 *
	 * @return void
	 */
	public function testFindActiveIntermediate(): void {
		$this->queueRows([['id' => 'c1', 'type' => 'intermediate']]);

		$this->assertSame('c1', $this->mapper()->findActiveIntermediate()->getId());
		$this->assertSame(
			['select(*)', 'from(keepiq_ca_certs)', 'where(eq(type, :p0))', 'andWhere(eq(is_active, :p1))'],
			$this->opsOf(0)
		);
		$this->assertSame([':p0' => 'intermediate', ':p1' => true], $this->paramsOf(0));
		$this->assertSame(IQueryBuilder::PARAM_BOOL, $this->queries[0]['types'][':p1']);
	}//end testFindActiveIntermediate()

	/**
	 * The root is the newest root certificate.
	 *
	 * @return void
	 */
	public function testFindRootIsTheNewestRoot(): void {
		$this->queueRows([['id' => 'r2', 'type' => 'root']]);

		$this->assertSame('r2', $this->mapper()->findRoot()->getId());
		$this->assertSame(
			['select(*)', 'from(keepiq_ca_certs)', 'where(eq(type, :p0))', 'orderBy(created_at, DESC)', 'setMaxResults(1)'],
			$this->opsOf(0)
		);
		$this->assertSame([':p0' => 'root'], $this->paramsOf(0));
	}//end testFindRootIsTheNewestRoot()

	/**
	 * Expiring-soon is unrevoked certificates expiring within the given days.
	 *
	 * @return void
	 */
	public function testFindExpiringSoon(): void {
		$this->queueRows([['id' => 'c3']]);
		$before = new DateTime('+30 days');

		$rows = $this->mapper()->findExpiringSoon(days: 30);

		$after = new DateTime('+30 days');
		$this->assertCount(1, $rows);
		$this->assertSame(
			['select(*)', 'from(keepiq_ca_certs)', 'where(lte(expires_at, :p0))', 'andWhere(isNull(revoked_at))'],
			$this->opsOf(0)
		);
		$threshold = $this->paramsOf(0)[':p0'];
		$this->assertInstanceOf(DateTime::class, $threshold);
		$this->assertGreaterThanOrEqual($before->getTimestamp(), $threshold->getTimestamp());
		$this->assertLessThanOrEqual($after->getTimestamp(), $threshold->getTimestamp());
	}//end testFindExpiringSoon()

	/**
	 * The predecessor of a root is the root whose successor it is, or null.
	 *
	 * @return void
	 */
	public function testFindPredecessorOf(): void {
		$this->queueRows([['id' => 'r1', 'type' => 'root', 'successor_id' => 'r2']]);
		$mapper = $this->mapper();

		$this->assertSame('r1', $mapper->findPredecessorOf(rootId: 'r2')?->getId());
		$this->assertSame(
			['select(*)', 'from(keepiq_ca_certs)', 'where(eq(type, :p0))', 'andWhere(eq(successor_id, :p1))', 'setMaxResults(1)'],
			$this->opsOf(0)
		);
		$this->assertSame([':p0' => 'root', ':p1' => 'r2'], $this->paramsOf(0));

		$this->assertNull($mapper->findPredecessorOf(rootId: 'r1'));
	}//end testFindPredecessorOf()
}//end class
