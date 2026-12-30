<?php

/**
 * The audit event a granted emergency access request dispatches: the owner,
 * the contact and the request, never the wrapped key or a secret.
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

use DateTime;
use OCA\Keepiq\Db\EmergencyContact;
use OCA\Keepiq\Db\EmergencyContactMapper;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\EmergencyAccessAuditTrail;
use OCA\Keepiq\Service\EmergencyAccessService;
use OCA\Keepiq\Service\NotificationService;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A request whose wait has passed is granted with one typed event that holds
 * no key material.
 *
 * @spec openspec/specs/emergency-access/spec.md#scenario-grant-dispatches-a-typed-event-with-no-key-material
 */
#[CoversClass(EmergencyAccessService::class)]
#[CoversClass(EmergencyAccessAuditTrail::class)]
#[UsesClass(EmergencyContact::class)]
#[UsesClass(AuditEvent::class)]
#[UsesClass(AuditEventFactory::class)]
#[AllowMockObjectsWithoutExpectations]
class EmergencyAccessApprovedAuditTest extends TestCase {

	/**
	 * The wrapped key on the relationship; it must not reach the event.
	 */
	private const ENVELOPE = 'wrapped-key-7f3a9c2e-do-not-log';

	/**
	 * The events dispatched.
	 *
	 * @var AuditEvent[]
	 */
	private array $dispatched = [];

	/**
	 * Promote an elapsed request and return what was dispatched.
	 *
	 * @return AuditEvent[]
	 */
	private function grantElapsedRequest(): array {
		$contact = new EmergencyContact();
		$contact->setId('ec-42');
		$contact->setGrantorUserId('alice');
		$contact->setGranteeUserId('bob');
		$contact->setWaitPeriodDays(1);
		$contact->setState(EmergencyContact::STATE_REQUESTED);
		$contact->setRequestedAt(new DateTime('-2 days'));
		$contact->setRecoveryEnvelope(self::ENVELOPE);

		$mapper = $this->createMock(EmergencyContactMapper::class);
		$mapper->method('update')->willReturnArgument(0);

		$events = $this->createMock(IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			$this->dispatched[] = $event;
		});

		$service = new EmergencyAccessService(
			mapper: $mapper,
			suiteMapper: $this->createMock(EncryptionSuiteMapper::class),
			notificationService: $this->createMock(NotificationService::class),
			auditTrail: new EmergencyAccessAuditTrail(eventDispatcher: $events),
			logger: $this->createMock(LoggerInterface::class),
		);

		$granted = $service->promoteIfElapsed(contact: $contact);
		$this->assertSame(EmergencyContact::STATE_APPROVED, $granted->getState());

		return $this->dispatched;
	}//end grantElapsedRequest()

	/**
	 * The grant dispatches one typed event naming the owner, the contact and
	 * the request.
	 *
	 * @return void
	 */
	public function testTheGrantDispatchesOneEventNamingOwnerContactAndRequest(): void {
		$events = $this->grantElapsedRequest();

		$this->assertCount(1, $events);
		$event = $events[0];
		$this->assertInstanceOf(AuditEvent::class, $event);
		$this->assertSame(AuditEventTypes::EMERGENCY_ACCESS_APPROVED, $event->getEventType());
		$this->assertSame('ec-42', $event->getObjectId());
		$this->assertSame(
			['grantorUserId' => 'alice', 'granteeUserId' => 'bob'],
			$event->getMetadata()
		);
	}//end testTheGrantDispatchesOneEventNamingOwnerContactAndRequest()

	/**
	 * Nothing in the event carries the wrapped key.
	 *
	 * @return void
	 */
	public function testTheEventCarriesNoKeyMaterial(): void {
		$event = $this->grantElapsedRequest()[0];

		$everything = json_encode(
			[
				$event->getActorType(),
				$event->getActorId(),
				$event->getEventType(),
				$event->getObjectType(),
				$event->getObjectId(),
				$event->getObjectName(),
				$event->getMetadata(),
			]
		);

		$this->assertIsString($everything);
		$this->assertStringNotContainsString(self::ENVELOPE, $everything);
		$this->assertStringNotContainsStringIgnoringCase('envelope', $everything);
	}//end testTheEventCarriesNoKeyMaterial()
}//end class
