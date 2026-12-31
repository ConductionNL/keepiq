<?php

/**
 * Unit tests for EmergencyAccessAuditTrail.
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

use OCA\Keepiq\Db\EmergencyContact;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\EmergencyAccessAuditTrail;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * Every emergency-access entry names the relationship, its two parties and
 * the right actor, and carries no key material.
 */
#[CoversClass(EmergencyAccessAuditTrail::class)]
#[UsesClass(AuditEvent::class)]
#[UsesClass(AuditEventFactory::class)]
#[UsesClass(EmergencyContact::class)]
#[UsesTrait(StringPrimaryKey::class)]
class EmergencyAccessAuditTrailTest extends TestCase {
	/**
	 * The relationship every test records: alice granted bob.
	 *
	 * @return EmergencyContact
	 */
	private function contact(): EmergencyContact {
		$contact = new EmergencyContact();
		$contact->setId(7);
		$contact->setGrantorUserId('alice');
		$contact->setGranteeUserId('bob');
		$contact->setAccessLevel('view');
		$contact->setWaitPeriodDays(3);
		$contact->setGrantorSuiteId('suite-new');
		$contact->setRecoveryEnvelope('envelope-bytes');

		return $contact;
	}//end contact()

	/**
	 * Run one record call and return the single event it dispatched.
	 *
	 * @param callable(EmergencyAccessAuditTrail): void $record The call
	 *
	 * @return AuditEvent
	 */
	private function recorded(callable $record): AuditEvent {
		$captured = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(static function (AuditEvent $event) use (&$captured): void {
				$captured[] = $event;
			});

		$record(new EmergencyAccessAuditTrail($dispatcher));

		return $captured[0];
	}//end recorded()

	/**
	 * Assert the parts every entry shares.
	 *
	 * @param AuditEvent $event The dispatched event
	 * @param string $type The expected event type
	 * @param string|null $actorId The expected actor (null: the system)
	 *
	 * @return void
	 */
	private function assertRelationEntry(AuditEvent $event, string $type, ?string $actorId): void {
		$this->assertSame($type, $event->getEventType());
		$this->assertSame($actorId, $event->getActorId());
		$this->assertSame($actorId === null ? AuditEvent::ACTOR_SYSTEM : AuditEvent::ACTOR_USER, $event->getActorType());
		$this->assertSame(EmergencyAccessAuditTrail::OBJECT_TYPE, $event->getObjectType());
		$this->assertSame('7', $event->getObjectId());
		$this->assertSame('bob', $event->getObjectName());
		$this->assertSame('alice', $event->getMetadata()['grantorUserId']);
		$this->assertSame('bob', $event->getMetadata()['granteeUserId']);
		$this->assertNotContains('envelope-bytes', $event->getMetadata());
	}//end assertRelationEntry()

	public function testGrantedIsByTheGrantorWithLevelAndWait(): void {
		$event = $this->recorded(fn (EmergencyAccessAuditTrail $trail) => $trail->recordGranted($this->contact()));

		$this->assertRelationEntry($event, AuditEventTypes::EMERGENCY_ACCESS_GRANTED, 'alice');
		$this->assertSame('view', $event->getMetadata()['accessLevel']);
		$this->assertSame(3, $event->getMetadata()['waitPeriodDays']);
	}

	public function testGrantedCarriesOnlyTheRelationAndNeverKeyMaterial(): void {
		$event = $this->recorded(fn (EmergencyAccessAuditTrail $trail) => $trail->recordGranted($this->contact()));

		$metadata = $event->getMetadata();
		$keys = array_keys($metadata);
		sort($keys);
		$this->assertSame(['accessLevel', 'granteeUserId', 'grantorUserId', 'waitPeriodDays'], $keys);
		$this->assertSame('7', $event->getObjectId());
		$this->assertStringNotContainsString('envelope-bytes', json_encode($metadata));
		$this->assertStringNotContainsString('suite-new', json_encode($metadata));
	}//end testGrantedCarriesOnlyTheRelationAndNeverKeyMaterial()

	public function testCarriedNamesBothSuites(): void {
		$event = $this->recorded(fn (EmergencyAccessAuditTrail $trail) => $trail->recordCarried($this->contact(), 'suite-old'));

		$this->assertRelationEntry($event, AuditEventTypes::EMERGENCY_ACCESS_CARRIED, 'alice');
		$this->assertSame('suite-old', $event->getMetadata()['fromSuiteId']);
		$this->assertSame('suite-new', $event->getMetadata()['toSuiteId']);
	}

	public function testRevokedIsByTheGrantor(): void {
		$event = $this->recorded(fn (EmergencyAccessAuditTrail $trail) => $trail->recordRevoked($this->contact()));

		$this->assertRelationEntry($event, AuditEventTypes::EMERGENCY_ACCESS_REVOKED, 'alice');
		$this->assertCount(2, $event->getMetadata());
	}

	public function testRequestedIsByTheGranteeWithTheWaitPeriod(): void {
		$event = $this->recorded(fn (EmergencyAccessAuditTrail $trail) => $trail->recordRequested($this->contact()));

		$this->assertRelationEntry($event, AuditEventTypes::EMERGENCY_ACCESS_REQUESTED, 'bob');
		$this->assertSame(3, $event->getMetadata()['waitPeriodDays']);
	}

	public function testDeclinedIsByTheGrantor(): void {
		$event = $this->recorded(fn (EmergencyAccessAuditTrail $trail) => $trail->recordDeclined($this->contact()));

		$this->assertRelationEntry($event, AuditEventTypes::EMERGENCY_ACCESS_DECLINED, 'alice');
	}

	public function testAccessedIsByTheGrantee(): void {
		$event = $this->recorded(fn (EmergencyAccessAuditTrail $trail) => $trail->recordAccessed($this->contact()));

		$this->assertRelationEntry($event, AuditEventTypes::EMERGENCY_ACCESS_ACCESSED, 'bob');
	}

	public function testApprovedIsASystemEvent(): void {
		$event = $this->recorded(fn (EmergencyAccessAuditTrail $trail) => $trail->recordApproved($this->contact()));

		$this->assertRelationEntry($event, AuditEventTypes::EMERGENCY_ACCESS_APPROVED, null);
	}

	public function testInvalidatedIsASystemEventWithTheReason(): void {
		$event = $this->recorded(fn (EmergencyAccessAuditTrail $trail) => $trail->recordInvalidated($this->contact(), 'key_rotated'));

		$this->assertRelationEntry($event, AuditEventTypes::EMERGENCY_ACCESS_INVALIDATED, null);
		$this->assertSame('key_rotated', $event->getMetadata()['reason']);
	}
}//end class
