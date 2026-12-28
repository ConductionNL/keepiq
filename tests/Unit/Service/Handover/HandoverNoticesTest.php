<?php

/**
 * Unit tests for HandoverNotices.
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

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\NoticeObject;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Portal notices and staff notifications for handovers.
 */
class HandoverNoticesTest extends TestCase {
	/**
	 * Build a handover with two recipients.
	 *
	 * @return Handover
	 */
	private function handover(): Handover {
		$handover = new Handover();
		$handover->setId('h-1');
		$handover->setClientOrganisationId('org-1');
		$handover->setEnvironmentRef('env ref/1');
		$handover->setEnvironmentLabel('Production');
		$handover->setRecipients(json_encode([['subjectRef' => 'a', 'name' => 'A'], ['subjectRef' => 'b', 'name' => 'B']]));
		return $handover;
	}//end handover()

	/**
	 * With no refs given the notice goes to every recipient and reports acknowledgement.
	 *
	 * @return void
	 */
	public function testPortalDefaultsToEveryRecipientAndReportsAcknowledged(): void {
		$seen = null;
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (PortalHandoverNoticeEvent $event) use (&$seen): void {
				$seen = $event;
				$event->acknowledge();
			}
		);
		$notices = new HandoverNotices($dispatcher, $this->createMock(IManager::class), $this->createMock(LoggerInterface::class));

		$this->assertTrue($notices->portal(kind: 'waiting', handover: $this->handover(), waiting: 3));
		$this->assertSame(['a', 'b'], $seen->getRecipientRefs());
		$this->assertSame(3, $seen->getWaitingCount());
		$this->assertSame('credentials?environmentRef=env%20ref%2F1', $seen->getPortalPath());
	}//end testPortalDefaultsToEveryRecipientAndReportsAcknowledged()

	/**
	 * An unacknowledged notice is logged and reported as not taken.
	 *
	 * @return void
	 */
	public function testPortalLogsWhenNobodyAcknowledges(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$notices = new HandoverNotices($this->createMock(IEventDispatcher::class), $this->createMock(IManager::class), $logger);

		$this->assertFalse($notices->portal(kind: 'waiting', handover: $this->handover(), waiting: 1, refs: ['a']));
	}//end testPortalLogsWhenNobodyAcknowledges()

	/**
	 * A listener failure never escapes the notice.
	 *
	 * @return void
	 */
	public function testPortalSwallowsListenerFailure(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willThrowException(new RuntimeException('boom'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$notices = new HandoverNotices($dispatcher, $this->createMock(IManager::class), $logger);

		$this->assertFalse($notices->portal(kind: 'waiting', handover: $this->handover(), waiting: 1));
	}//end testPortalSwallowsListenerFailure()

	/**
	 * A staff notification names the subject and object, and an empty uid sends nothing.
	 *
	 * @return void
	 */
	public function testStaffNotifiesAndSkipsEmptyUid(): void {
		$notification = $this->createMock(INotification::class);
		$notification->method('setApp')->willReturnSelf();
		$notification->method('setUser')->with('alice')->willReturnSelf();
		$notification->method('setDateTime')->willReturnSelf();
		$notification->method('setObject')->with(HandoverNotices::OBJECT_ITEM, 'i-1')->willReturnSelf();
		$notification->method('setSubject')->with('shown', ['label' => 'x'])->willReturnSelf();
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($notification);
		$manager->expects($this->once())->method('notify')->with($notification);
		$notices = new HandoverNotices($this->createMock(IEventDispatcher::class), $manager, $this->createMock(LoggerInterface::class));

		$notices->staff(uid: '', subject: 'shown', params: [], object: new NoticeObject(id: 'i-1'));
		$notices->staff(uid: 'alice', subject: 'shown', params: ['label' => 'x'], object: new NoticeObject(id: 'i-1'));
	}//end testStaffNotifiesAndSkipsEmptyUid()

	/**
	 * A failing notification is logged, not thrown.
	 *
	 * @return void
	 */
	public function testStaffIsFailSoft(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willThrowException(new RuntimeException('down'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		$notices = new HandoverNotices($this->createMock(IEventDispatcher::class), $manager, $logger);

		$notices->staff(uid: 'alice', subject: 'shown', params: [], object: new NoticeObject(id: 'i-1'));
		$this->assertTrue(true);
	}//end testStaffIsFailSoft()
}//end class
