<?php

/**
 * Unit tests for the handover reminder cases that send nothing, and for grouping.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
 *
 * @author    Conduction Development Team <info@conduction.nl>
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
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverReminders;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Covers who is not reminded, and one notice per handover for several waiting items.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverRemindersGapsTest extends TestCase {

	/**
	 * A handover with a lifetime and a confirmation flag.
	 *
	 * @param string $expires              Expiry offset.
	 * @param bool   $confirmationRequired Whether a confirmation is required.
	 *
	 * @return Handover
	 */
	private function handover(string $expires = '+2 days', bool $confirmationRequired = true): Handover {
		$handover = new Handover();
		$handover->setId('handover-1');
		$handover->setClientOrganisationName('Gemeente Zuiddrecht');
		$handover->setCreatedBy('noor');
		$handover->setCreatedAt(new DateTime('-5 days'));
		$handover->setExpiresAt(new DateTime($expires));
		$handover->setConfirmationRequired($confirmationRequired);

		return $handover;
	}//end handover()

	/**
	 * An item of handover-1.
	 *
	 * @param string $id The id.
	 *
	 * @return HandoverItem
	 */
	private function item(string $id): HandoverItem {
		$item = new HandoverItem();
		$item->setId($id);
		$item->setHandoverId('handover-1');
		$item->setLabel('Key ' . $id);
		$item->setStatus('sent');

		return $item;
	}//end item()

	/**
	 * Several waiting items of one handover give one notice that counts them all.
	 *
	 * @return void
	 */
	public function testItemsOfOneHandoverGiveOneNotice(): void {
		$first  = $this->item('item-1');
		$second = $this->item('item-2');
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findById')->willReturn($this->handover());
		$items = $this->createMock(HandoverItemMapper::class);
		$items->method('findExpiringBetween')->willReturn([$first, $second]);
		$notices = $this->createMock(HandoverNotices::class);
		$notices->expects($this->once())->method('portal')->with($this->anything(), $this->anything(), 2);

		$reminders = new HandoverReminders(items: $items, handovers: $handovers, notices: $notices);

		$this->assertSame(1, $reminders->remindClients(now: new DateTime()));
		$this->assertNotNull($first->getClientRemindedAt());
		$this->assertNotNull($second->getClientRemindedAt());
	}//end testItemsOfOneHandoverGiveOneNotice()

	/**
	 * An item that was already reminded is skipped.
	 *
	 * @return void
	 */
	public function testAnAlreadyRemindedItemIsSkipped(): void {
		$item = $this->item('item-1');
		$item->setClientRemindedAt(new DateTime('-1 hour'));
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findById')->willReturn($this->handover());
		$items = $this->createMock(HandoverItemMapper::class);
		$items->method('findExpiringBetween')->willReturn([$item]);
		$items->expects($this->never())->method('update');
		$notices = $this->createMock(HandoverNotices::class);
		$notices->expects($this->never())->method('portal');

		$this->assertSame(0, (new HandoverReminders(items: $items, handovers: $handovers, notices: $notices))->remindClients(now: new DateTime()));
	}//end testAnAlreadyRemindedItemIsSkipped()

	/**
	 * An item whose handover is gone is skipped for the client and for staff.
	 *
	 * @return void
	 */
	public function testAMissingHandoverIsSkipped(): void {
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$items = $this->createMock(HandoverItemMapper::class);
		$items->method('findExpiringBetween')->willReturn([$this->item('item-1')]);
		$items->method('findShownBefore')->willReturn([$this->item('item-2')]);
		$items->expects($this->never())->method('update');
		$notices = $this->createMock(HandoverNotices::class);
		$notices->expects($this->never())->method('portal');
		$notices->expects($this->never())->method('staff');

		$reminders = new HandoverReminders(items: $items, handovers: $handovers, notices: $notices);

		$this->assertSame(0, $reminders->remindClients(now: new DateTime()));
		$this->assertSame(0, $reminders->remindStaff(now: new DateTime()));
	}//end testAMissingHandoverIsSkipped()

	/**
	 * A handover without a confirmation requirement never reminds its creator.
	 *
	 * @return void
	 */
	public function testStaffIsNotRemindedWithoutAConfirmationRequirement(): void {
		$item = $this->item('item-1');
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findById')->willReturn($this->handover(confirmationRequired: false));
		$items = $this->createMock(HandoverItemMapper::class);
		$items->method('findShownBefore')->willReturn([$item]);
		$items->expects($this->never())->method('update');
		$notices = $this->createMock(HandoverNotices::class);
		$notices->expects($this->never())->method('staff');

		$this->assertSame(0, (new HandoverReminders(items: $items, handovers: $handovers, notices: $notices))->remindStaff(now: new DateTime()));
		$this->assertNull($item->getStaffRemindedAt());
	}//end testStaffIsNotRemindedWithoutAConfirmationRequirement()
}//end class
