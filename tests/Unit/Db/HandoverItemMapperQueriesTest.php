<?php

/**
 * Unit tests for HandoverItemMapper queries.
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
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The handover item lookups and the status-guarded update.
 */
#[CoversClass(HandoverItemMapper::class)]
#[UsesClass(HandoverItem::class)]
#[AllowMockObjectsWithoutExpectations]
class HandoverItemMapperQueriesTest extends TestCase {
	use RecordingDatabase;

	/**
	 * The mapper over a recording connection.
	 *
	 * @return HandoverItemMapper
	 */
	private function mapper(): HandoverItemMapper {
		return new HandoverItemMapper($this->recordingConnection());
	}//end mapper()

	/**
	 * A row of an item.
	 *
	 * @param string $id The item id
	 *
	 * @return array<string, string>
	 */
	private function row(string $id): array {
		return ['id' => $id, 'handover_id' => 'h-1', 'status' => 'sent'];
	}//end row()

	/**
	 * An item is found by id, and a missing one throws.
	 *
	 * @return void
	 */
	public function testFindByIdHydratesOrThrows(): void {
		$mapper = $this->mapper();
		$this->queueRows([$this->row('i-1')]);

		$this->assertSame('i-1', $mapper->findById('i-1')->getId());
		$this->assertContains('from(keepiq_handover_items)', $this->opsOf(0));

		$this->expectException(DoesNotExistException::class);
		$mapper->findById('gone');
	}//end testFindByIdHydratesOrThrows()

	/**
	 * Existence is one row of the id column.
	 *
	 * @return void
	 */
	public function testExists(): void {
		$mapper = $this->mapper();
		$this->queueRows([['id' => 'i-1']]);
		$this->queueRows([]);

		$this->assertTrue($mapper->exists('i-1'));
		$this->assertFalse($mapper->exists('i-2'));
		$this->assertContains('setMaxResults(1)', $this->opsOf(0));
	}//end testExists()

	/**
	 * Items of handovers come newest first, and no handovers means no query.
	 *
	 * @return void
	 */
	public function testFindByHandoverIds(): void {
		$mapper = $this->mapper();
		$this->assertSame([], $mapper->findByHandoverIds([]));

		$this->queueRows([$this->row('i-1')]);
		$this->assertCount(1, $mapper->findByHandoverIds(['h-1', 'h-1']));
		$this->assertSame(['h-1'], array_values($this->paramsOf(0)[':p0']));
		$this->assertContains('orderBy(created_at, DESC)', $this->opsOf(0));
	}//end testFindByHandoverIds()

	/**
	 * The expiry window is open at the start only when a start is given.
	 *
	 * @return void
	 */
	public function testFindExpiringBetween(): void {
		$mapper = $this->mapper();
		$until = new DateTime('2026-12-10 10:00:00');
		$this->queueRows([$this->row('i-1')]);
		$this->queueRows([$this->row('i-2')]);

		$this->assertSame('i-1', $mapper->findExpiringBetween(['sent'], null, $until)[0]->getId());
		$this->assertSame('i-2', $mapper->findExpiringBetween(['sent'], new DateTime('2026-12-01'), $until)[0]->getId());
		$this->assertCount(2, array_filter($this->opsOf(0), static fn (string $op): bool => str_starts_with($op, 'where(') || str_starts_with($op, 'andWhere(')));
		$this->assertCount(3, array_filter($this->opsOf(1), static fn (string $op): bool => str_starts_with($op, 'where(') || str_starts_with($op, 'andWhere(')));
	}//end testFindExpiringBetween()

	/**
	 * Shown items awaiting a staff reminder, and the items a subject touched.
	 *
	 * @return void
	 */
	public function testFindShownBeforeAndBySubject(): void {
		$mapper = $this->mapper();
		$this->queueRows([$this->row('i-1')]);
		$this->queueRows([$this->row('i-2')]);

		$this->assertSame('i-1', $mapper->findShownBefore(new DateTime('2026-12-01'))[0]->getId());
		$this->assertContains('andWhere(isNull(staff_reminded_at))', $this->opsOf(0));
		$this->assertSame('i-2', $mapper->findBySubject('portal:a')[0]->getId());
		$this->assertSame(['portal:a', 'portal:a'], array_values($this->paramsOf(1)));
	}//end testFindShownBeforeAndBySubject()

	/**
	 * The guarded update sets each column typed by its value and answers the affected rows.
	 *
	 * @return void
	 */
	public function testUpdateWhereStatusTypesEachValue(): void {
		$mapper = $this->mapper();
		$this->affected = [1];
		$moment = new DateTime('2026-12-01 10:00:00');

		$changed = $mapper->updateWhereStatus('i-1', ['sent'], ['status' => 'shown', 'ciphertext' => null, 'throttled_attempts' => 2, 'revealed_at' => $moment]);

		$this->assertSame(1, $changed);
		$this->assertSame('statement', $this->ranOf(0));
		$this->assertContains('update(keepiq_handover_items)', $this->opsOf(0));
		$this->assertSame('shown', $this->paramsOf(0)[':p0']);
		$this->assertNull($this->paramsOf(0)[':p1']);
		$this->assertSame(2, $this->paramsOf(0)[':p2']);
		$this->assertSame($moment, $this->paramsOf(0)[':p3']);
		$this->assertSame(['sent'], $this->paramsOf(0)[':p5']);
	}//end testUpdateWhereStatusTypesEachValue()

	/**
	 * Deleting by handover runs one statement.
	 *
	 * @return void
	 */
	public function testDeleteByHandover(): void {
		$mapper = $this->mapper();
		$this->affected = [3];

		$this->assertSame(3, $mapper->deleteByHandover('h-1'));
		$this->assertContains('delete(keepiq_handover_items)', $this->opsOf(0));
	}//end testDeleteByHandover()
}//end class
