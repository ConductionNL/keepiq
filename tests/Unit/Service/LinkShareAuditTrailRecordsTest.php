<?php

/**
 * Unit tests for the sender, reminder, failure and revoke records of LinkShareAuditTrail.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\LinkShareAuditTrail;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Every link share record names its object and carries no secret value.
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareAuditTrailRecordsTest extends TestCase {
	/**
	 * The dispatched events.
	 *
	 * @var array<int, AuditEvent>
	 */
	private array $events = [];

	/**
	 * Build the trail over a dispatcher that keeps what it gets.
	 *
	 * @return LinkShareAuditTrail
	 */
	private function trail(): LinkShareAuditTrail {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (AuditEvent $event): void {
				$this->events[] = $event;
			}
		);
		return new LinkShareAuditTrail($dispatcher);
	}//end trail()

	/**
	 * A sender action is recorded for the user, with the metadata given.
	 *
	 * @return void
	 */
	public function testASenderActionIsRecordedForTheUser(): void {
		$this->trail()->recordSenderAction('alice', AuditEventTypes::LINK_SHARE_REMINDED, 'l-1', ['mailSent' => true]);

		$event = $this->events[0];
		$this->assertSame(AuditEvent::ACTOR_USER, $event->getActorType());
		$this->assertSame('alice', $event->getActorId());
		$this->assertSame('link_share', $event->getObjectType());
		$this->assertSame('l-1', $event->getObjectId());
		$this->assertSame(['mailSent' => true], $event->getMetadata());
	}//end testASenderActionIsRecordedForTheUser()

	/**
	 * An automatic reminder is recorded for the application, flagged automatic.
	 *
	 * @return void
	 */
	public function testAnAutomaticReminderIsRecordedForTheApplication(): void {
		$this->trail()->recordAutomaticReminder('l-1', false);

		$event = $this->events[0];
		$this->assertSame(AuditEventTypes::LINK_SHARE_REMINDED, $event->getEventType());
		$this->assertSame('keepiq', $event->getActorId());
		$this->assertSame(['mailSent' => false, 'automatic' => true], $event->getMetadata());
	}//end testAnAutomaticReminderIsRecordedForTheApplication()

	/**
	 * A failed password and an automatic deletion are recorded for the link visitor with their reason.
	 *
	 * @return void
	 */
	public function testVisitorFailuresCarryTheirReason(): void {
		$trail = $this->trail();
		$trail->recordAccessFailed('l-1');
		$trail->recordAutoDeleted('l-1');

		$this->assertSame(AuditEventTypes::LINK_SHARE_ACCESS_FAILED, $this->events[0]->getEventType());
		$this->assertSame(['reason' => 'invalid_password'], $this->events[0]->getMetadata());
		$this->assertSame(AuditEventTypes::LINK_SHARE_AUTO_DELETED, $this->events[1]->getEventType());
		$this->assertSame(['reason' => 'too_many_failed_attempts'], $this->events[1]->getMetadata());
		$this->assertNotSame(AuditEvent::ACTOR_USER, $this->events[0]->getActorType());
		$this->assertSame(AuditEvent::ACTOR_LINK_VISITOR, $this->events[0]->getActorType());
		$this->assertNull($this->events[0]->getActorId());
	}//end testVisitorFailuresCarryTheirReason()

	/**
	 * A revoke is recorded for the user who revoked.
	 *
	 * @return void
	 */
	public function testARevokeIsRecordedForTheUser(): void {
		$this->trail()->recordRevoked('alice', 'l-1');

		$this->assertSame(AuditEventTypes::LINK_SHARE_REVOKED, $this->events[0]->getEventType());
		$this->assertSame('alice', $this->events[0]->getActorId());
	}//end testARevokeIsRecordedForTheUser()
}//end class
