<?php

/**
 * Unit tests for HandoverRetention.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverRetention;
use OCP\IAppConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Handover records are kept for the configured number of days (at least the
 * minimum) and then purged with their items and rotation requests; a portal
 * account that is deleted is renamed in every record that names it.
 *
 * @covers \OCA\Keepiq\Service\Handover\HandoverRetention
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverRetentionTest extends TestCase {

	private HandoverMapper&MockObject $handovers;
	private HandoverItemMapper&MockObject $items;
	private RotationRequestMapper&MockObject $requests;
	private HandoverExpiry&MockObject $expiry;
	private IAppConfig&MockObject $appConfig;
	private IDBConnection&MockObject $db;

	protected function setUp(): void {
		$this->handovers = $this->createMock(HandoverMapper::class);
		$this->items     = $this->createMock(HandoverItemMapper::class);
		$this->requests  = $this->createMock(RotationRequestMapper::class);
		$this->expiry    = $this->createMock(HandoverExpiry::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->db        = $this->createMock(IDBConnection::class);
	}

	private function retention(int $days = HandoverRetention::DEFAULT_DAYS): HandoverRetention {
		$this->appConfig->method('getValueInt')
			->with('keepiq', 'audit_retention_days', HandoverRetention::DEFAULT_DAYS)
			->willReturn($days);

		return new HandoverRetention($this->handovers, $this->items, $this->requests, $this->expiry, $this->appConfig, $this->db);
	}

	private static function handover(string $id, string $recipients = '[]'): Handover {
		$handover = new Handover();
		$handover->setId($id);
		$handover->setRecipients($recipients);

		return $handover;
	}

	private static function item(string $id): HandoverItem {
		$item = new HandoverItem();
		$item->setId($id);

		return $item;
	}

	public function testTheConfiguredDaysAreKept(): void {
		$this->assertSame(90, $this->retention(90)->days());
	}

	public function testFewerDaysThanTheMinimumKeepTheMinimum(): void {
		$this->assertSame(HandoverRetention::MINIMUM_DAYS, $this->retention(3)->days());
	}

	public function testPurgeExpiresDueHandoversAndDeletesOlderOnesWithTheirItemsAndRequests(): void {
		$now = new DateTime('2026-12-29T12:00:00+00:00');
		$this->expiry->expects($this->once())->method('expireDue')->with($now);
		$this->handovers->expects($this->once())
			->method('findCreatedBefore')
			->with(
				$this->callback(static fn (DateTime $before): bool => $before->format(DATE_ATOM) === '2026-09-30T12:00:00+00:00'),
				HandoverRetention::BATCH,
			)
			->willReturn([self::handover('h-1')]);
		$this->items->method('findByHandoverIds')->with(['h-1'])->willReturn([self::item('i-1'), self::item('i-2')]);
		$this->requests->expects($this->once())->method('deleteByItemIds')->with(['i-1', 'i-2']);
		$this->items->expects($this->once())->method('deleteByHandover')->with('h-1');
		$this->handovers->expects($this->once())->method('delete');
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');

		$this->assertSame(1, $this->retention(90)->purge($now));
		$this->assertSame('2026-12-29T12:00:00+00:00', $now->format(DATE_ATOM));
	}

	public function testAFullBatchIsFollowedByAnotherRead(): void {
		$full = array_map(static fn (int $n): Handover => self::handover('h-' . $n), range(1, HandoverRetention::BATCH));
		$this->handovers->expects($this->exactly(2))
			->method('findCreatedBefore')
			->willReturnOnConsecutiveCalls($full, [self::handover('h-last')]);
		$this->items->method('findByHandoverIds')->willReturn([]);

		$this->assertSame(HandoverRetention::BATCH + 1, $this->retention()->purge(new DateTime()));
	}

	public function testAFailedDeleteRollsBackAndStops(): void {
		$this->handovers->method('findCreatedBefore')->willReturn([self::handover('h-1'), self::handover('h-2')]);
		$this->items->method('findByHandoverIds')->willReturn([]);
		$this->items->method('deleteByHandover')->willThrowException(new RuntimeException('database gone'));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('database gone');
		$this->retention()->purge(new DateTime());
	}

	public function testAnEmptySubjectAnonymisesNothing(): void {
		$this->handovers->expects($this->never())->method('findNamingSubject');

		$this->assertSame(0, $this->retention()->anonymise(''));
	}

	public function testEveryRecordNamingTheSubjectIsRenamed(): void {
		$handover = self::handover('h-1', (string)json_encode([
			['subjectRef' => 'portal-7', 'name' => 'Jan'],
			['subjectRef' => 'portal-8', 'name' => 'Piet'],
		]));
		$this->handovers->method('findNamingSubject')->with('portal-7')->willReturn([$handover]);
		$this->handovers->expects($this->once())->method('update')->with($handover);

		$revealed = self::item('i-1');
		$revealed->setRevealedBy('portal-7');
		$revealed->setRevealedByName('Jan');
		$revealed->setConfirmedBy('portal-8');
		$revealed->setConfirmedByName('Piet');
		$confirmed = self::item('i-2');
		$confirmed->setConfirmedBy('portal-7');
		$confirmed->setConfirmedByName('Jan');
		$this->items->method('findBySubject')->with('portal-7')->willReturn([$revealed, $confirmed]);
		$this->items->expects($this->exactly(2))->method('update');

		$request = new RotationRequest();
		$request->setRequestedBy('portal-7');
		$request->setRequestedByName('Jan');
		$request->setNotify((string)json_encode([['subjectRef' => 'portal-7', 'name' => 'Jan'], ['subjectRef' => 'staff', 'name' => 'Ann']]));
		$other = new RotationRequest();
		$other->setRequestedBy('staff');
		$other->setRequestedByName('Ann');
		$other->setNotify((string)json_encode([['subjectRef' => 'portal-7', 'name' => 'Jan']]));
		$this->requests->method('findNamingSubject')->with('portal-7')->willReturn([$request, $other]);
		$this->requests->expects($this->exactly(2))->method('update');

		$this->assertSame(5, $this->retention()->anonymise('portal-7'));

		$this->assertSame([
			['subjectRef' => 'portal-7', 'name' => HandoverRetention::ANONYMOUS],
			['subjectRef' => 'portal-8', 'name' => 'Piet'],
		], $handover->getRecipientsList());
		$this->assertSame(HandoverRetention::ANONYMOUS, $revealed->getRevealedByName());
		$this->assertSame('Piet', $revealed->getConfirmedByName());
		$this->assertSame(HandoverRetention::ANONYMOUS, $confirmed->getConfirmedByName());
		$this->assertSame(HandoverRetention::ANONYMOUS, $request->getRequestedByName());
		$this->assertSame(
			[['subjectRef' => 'portal-7', 'name' => HandoverRetention::ANONYMOUS], ['subjectRef' => 'staff', 'name' => 'Ann']],
			$request->getNotifyList(),
		);
		$this->assertSame('Ann', $other->getRequestedByName());
		$this->assertSame([['subjectRef' => 'portal-7', 'name' => HandoverRetention::ANONYMOUS]], $other->getNotifyList());
	}
}
