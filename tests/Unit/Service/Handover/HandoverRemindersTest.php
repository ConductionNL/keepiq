<?php

/**
 * Unit tests for HandoverReminders: the client and staff reminders, once each.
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

use DateInterval;
use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverReminders;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Asserts who is reminded, about what, and that nobody is reminded twice.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
 */
class HandoverRemindersTest extends TestCase {

	/**
	 * The mapper of items.
	 *
	 * @var HandoverItemMapper&MockObject
	 */
	private HandoverItemMapper $items;

	/**
	 * The mapper of handovers.
	 *
	 * @var HandoverMapper&MockObject
	 */
	private HandoverMapper $handovers;

	/**
	 * The notices.
	 *
	 * @var HandoverNotices&MockObject
	 */
	private HandoverNotices $notices;

	/**
	 * The service under test.
	 *
	 * @var HandoverReminders
	 */
	private HandoverReminders $reminders;

	/**
	 * Build the service over mocked mappers and notices.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->items     = $this->createMock(originalClassName: HandoverItemMapper::class);
		$this->handovers = $this->createMock(originalClassName: HandoverMapper::class);
		$this->notices   = $this->createMock(originalClassName: HandoverNotices::class);
		$this->reminders = new HandoverReminders(items: $this->items, handovers: $this->handovers, notices: $this->notices);
	}//end setUp()

	/**
	 * A handover whose items were given the stated number of hours.
	 *
	 * @param string $id            The handover id
	 * @param int    $lifetimeHours How long its items were given
	 * @param bool   $confirmation  Whether it asks for a confirmation
	 *
	 * @return Handover
	 */
	private function handover(string $id, int $lifetimeHours, bool $confirmation = true): Handover {
		$created  = new DateTime('2026-12-01 09:00:00');
		$handover = new Handover();
		$handover->setId($id);
		$handover->setCreatedAt($created);
		$handover->setExpiresAt((clone $created)->add(new DateInterval('PT' . $lifetimeHours . 'H')));
		$handover->setConfirmationRequired($confirmation);
		$handover->setCreatedBy('alice');
		$handover->setClientOrganisationName('Gemeente Zuiddrecht');

		return $handover;
	}//end handover()

	/**
	 * An item of a handover.
	 *
	 * @param string $id         The item id
	 * @param string $handoverId The handover it belongs to
	 *
	 * @return HandoverItem
	 */
	private function item(string $id, string $handoverId): HandoverItem {
		$item = new HandoverItem();
		$item->setId($id);
		$item->setHandoverId($handoverId);
		$item->setLabel('Router login');

		return $item;
	}//end item()

	/**
	 * Make the handover mapper find the given handovers by id.
	 *
	 * @param Handover[] $known The handovers that exist
	 *
	 * @return void
	 */
	private function knowHandovers(array $known): void {
		$this->handovers->method('findById')->willReturnCallback(
			static function (string $id) use ($known): Handover {
				foreach ($known as $handover) {
					if ($handover->getId() === $id) {
						return $handover;
					}
				}

				throw new DoesNotExistException('gone');
			}
		);
	}//end knowHandovers()

	/**
	 * Items about to expire are marked and their handover gets one reminder with the number waiting.
	 *
	 * @return void
	 */
	public function testClientsGetOneReminderPerHandoverCountingItsWaitingItems(): void {
		$now    = new DateTime('2026-12-02 09:00:00');
		$first  = $this->item(id: 'i1', handoverId: 'h1');
		$second = $this->item(id: 'i2', handoverId: 'h1');
		$this->knowHandovers(known: [$this->handover(id: 'h1', lifetimeHours: 72)]);
		$this->items->method('findExpiringBetween')->willReturn([$first, $second]);
		$this->items->expects($this->exactly(count: 2))->method('update');
		$this->notices->expects($this->once())->method('portal')->with(
			PortalHandoverNoticeEvent::KIND_REMINDER,
			$this->callback(callback: static fn (Handover $handover): bool => $handover->getId() === 'h1'),
			2
		);

		$this->assertSame(expected: 1, actual: $this->reminders->remindClients(now: $now));
		$this->assertSame(expected: $now, actual: $first->getClientRemindedAt());
		$this->assertSame(expected: $now, actual: $second->getClientRemindedAt());
	}//end testClientsGetOneReminderPerHandoverCountingItsWaitingItems()

	/**
	 * The window the client reminder looks at is the next 48 hours, for items still sent.
	 *
	 * @return void
	 */
	public function testTheClientWindowIsTheNextFortyEightHoursOfSentItems(): void {
		$now = new DateTime('2026-12-02 09:00:00');
		$this->items->expects($this->once())->method('findExpiringBetween')->with(
			statuses: [HandoverStatus::SENT],
			from: $now,
			until: new DateTime('2026-12-04 09:00:00')
		)->willReturn([]);
		$this->notices->expects($this->never())->method('portal');

		$this->assertSame(expected: 0, actual: $this->reminders->remindClients(now: $now));
	}//end testTheClientWindowIsTheNextFortyEightHoursOfSentItems()

	/**
	 * A reminded item, a gone handover and a 24 hour handover are left alone.
	 *
	 * @return void
	 */
	public function testNoClientReminderForAnItemAlreadyRemindedAGoneHandoverOrAShortOne(): void {
		$now      = new DateTime('2026-12-02 09:00:00');
		$reminded = $this->item(id: 'i1', handoverId: 'h1');
		$reminded->setClientRemindedAt(new DateTime('2026-12-01 12:00:00'));
		$orphan = $this->item(id: 'i2', handoverId: 'missing');
		$short  = $this->item(id: 'i3', handoverId: 'h-short');
		$this->knowHandovers(known: [$this->handover(id: 'h1', lifetimeHours: 72), $this->handover(id: 'h-short', lifetimeHours: 24)]);
		$this->items->method('findExpiringBetween')->willReturn([$reminded, $orphan, $short]);
		$this->items->expects($this->never())->method('update');
		$this->notices->expects($this->never())->method('portal');

		$this->assertSame(expected: 0, actual: $this->reminders->remindClients(now: $now));
	}//end testNoClientReminderForAnItemAlreadyRemindedAGoneHandoverOrAShortOne()

	/**
	 * Staff are reminded of a shown item only when its handover asks for a confirmation.
	 *
	 * @return void
	 */
	public function testStaffAreRemindedOnlyWhenTheHandoverAsksForAConfirmation(): void {
		$now      = new DateTime('2026-12-04 09:00:00');
		$asked    = $this->item(id: 'i1', handoverId: 'h1');
		$asked->setRevealedByName('Fatima');
		$asked->setRevealedAt(new DateTime('2026-12-02 08:00:00'));
		$notAsked = $this->item(id: 'i2', handoverId: 'h2');
		$orphan   = $this->item(id: 'i3', handoverId: 'missing');
		$this->knowHandovers(known: [$this->handover(id: 'h1', lifetimeHours: 72), $this->handover(id: 'h2', lifetimeHours: 72, confirmation: false)]);
		$this->items->expects($this->once())->method('findShownBefore')->with(
			shownBefore: new DateTime('2026-12-02 09:00:00')
		)->willReturn([$asked, $notAsked, $orphan]);
		$this->items->expects($this->once())->method('update')->with($asked);
		$this->notices->expects($this->once())->method('staff')->with(
			'alice',
			'handover_unconfirmed',
			[
				'label' => 'Router login',
				'client' => 'Gemeente Zuiddrecht',
				'contact' => 'Fatima',
				'at' => (new DateTime('2026-12-02 08:00:00'))->format(DATE_ATOM),
			],
			$this->anything()
		);

		$this->assertSame(expected: 1, actual: $this->reminders->remindStaff(now: $now));
		$this->assertSame(expected: $now, actual: $asked->getStaffRemindedAt());
		$this->assertNull(actual: $notAsked->getStaffRemindedAt());
	}//end testStaffAreRemindedOnlyWhenTheHandoverAsksForAConfirmation()
}//end class
