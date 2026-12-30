<?php

/**
 * Unit tests for HandoverMapper queries.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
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

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The handover lookups read the right table with the right filter.
 */
#[CoversClass(HandoverMapper::class)]
#[UsesClass(Handover::class)]
#[AllowMockObjectsWithoutExpectations]
class HandoverMapperQueriesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * The mapper over a recording connection.
	 *
	 * @return HandoverMapper
	 */
	private function mapper(): HandoverMapper {
		return new HandoverMapper($this->recordingConnection());
	}//end mapper()

	/**
	 * A row of a handover.
	 *
	 * @param string $id The handover id
	 *
	 * @return array<string, string>
	 */
	private function row(string $id): array {
		return ['id' => $id, 'client_organisation_id' => 'org-1', 'recipients' => '[]'];
	}//end row()

	/**
	 * A handover is found by its string id, and a missing one throws.
	 *
	 * @return void
	 */
	public function testFindByIdHydratesOrThrows(): void {
		$mapper = $this->mapper();
		$this->queueRows([$this->row('h-1')]);

		$this->assertSame('h-1', $mapper->findById('h-1')->getId());
		$this->assertContains('from(keepiq_handovers)', $this->opsOf(0));

		$this->expectException(DoesNotExistException::class);
		$mapper->findById('gone');
	}//end testFindByIdHydratesOrThrows()

	/**
	 * Several ids come back keyed by id, and an empty list runs no query.
	 *
	 * @return void
	 */
	public function testFindByIdsKeysByIdAndSkipsEmpty(): void {
		$mapper = $this->mapper();
		$this->assertSame([], $mapper->findByIds([]));

		$this->queueRows([$this->row('h-1'), $this->row('h-2')]);
		$found = $mapper->findByIds(['h-1', 'h-2', 'h-1']);

		$this->assertSame(['h-1', 'h-2'], array_keys($found));
		$this->assertSame(['h-1', 'h-2'], array_values($this->paramsOf(0)[':p0']));
	}//end testFindByIdsKeysByIdAndSkipsEmpty()

	/**
	 * The client, since, before and subject lookups filter and order as named.
	 *
	 * @return void
	 */
	public function testListLookupsFilterAndOrder(): void {
		$mapper = $this->mapper();
		$when = new DateTime('2026-12-01 10:00:00');
		$this->queueRows([$this->row('h-1')]);
		$this->queueRows([$this->row('h-2')]);
		$this->queueRows([$this->row('h-3')]);
		$this->queueRows([$this->row('h-4')]);

		$this->assertSame('h-1', $mapper->findByClient('org-1')[0]->getId());
		$this->assertSame('h-2', $mapper->findCreatedSince($when)[0]->getId());
		$this->assertSame('h-3', $mapper->findCreatedBefore($when, 5)[0]->getId());
		$this->assertSame('h-4', $mapper->findNamingSubject('portal:a')[0]->getId());

		$this->assertContains('where(eq(client_organisation_id, :p0))', $this->opsOf(0));
		$this->assertContains('orderBy(created_at, DESC)', $this->opsOf(0));
		$this->assertContains('orderBy(created_at, DESC)', $this->opsOf(1));
		$this->assertContains('orderBy(created_at, ASC)', $this->opsOf(2));
		$this->assertContains('setMaxResults(5)', $this->opsOf(2));
		$this->assertSame('%portal:a%', array_values($this->paramsOf(3))[0]);
	}//end testListLookupsFilterAndOrder()
}//end class
