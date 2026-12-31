<?php

/**
 * EmergencyAccessService after designation: listing, refusals of the
 * request/decline/fetch steps and the elapsed-wait sweep.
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
use InvalidArgumentException;
use OCA\Keepiq\Db\EmergencyContact;
use OCA\Keepiq\Db\EmergencyContactMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\EmergencyAccessAuditTrail;
use OCA\Keepiq\Service\EmergencyAccessService;
use OCA\Keepiq\Service\NotificationService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The request, decline, fetch and sweep paths of emergency access.
 *
 * @spec openspec/specs/emergency-access/spec.md#requirement-break-glass-request-and-wait-timer
 */
#[CoversClass(EmergencyAccessService::class)]
#[UsesClass(EmergencyAccessAuditTrail::class)]
#[UsesClass(EmergencyContact::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesClass(AuditEvent::class)]
#[UsesClass(\OCA\Keepiq\Event\Audit\AuditEventFactory::class)]
#[AllowMockObjectsWithoutExpectations]
class EmergencyAccessLifecycleTest extends TestCase {

	/**
	 * The contacts on record, by id.
	 *
	 * @var array<string,EmergencyContact>
	 */
	private array $contacts = [];

	/**
	 * The contacts the mapper wrote.
	 *
	 * @var EmergencyContact[]
	 */
	private array $updated = [];

	/**
	 * The audit event types dispatched.
	 *
	 * @var string[]
	 */
	private array $audited = [];

	/**
	 * The suite the grantee holds, or null for none.
	 *
	 * @var EncryptionSuite|null
	 */
	private ?EncryptionSuite $suite = null;

	/**
	 * The emergency-contact mapper double.
	 *
	 * @var EmergencyContactMapper
	 */
	private EmergencyContactMapper $mapper;

	/**
	 * Set up the mapper over $this->contacts.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(EmergencyContactMapper::class);
		$this->mapper->method('findById')->willReturnCallback(
			fn (string $id): EmergencyContact => $this->contacts[$id] ?? throw new DoesNotExistException('none')
		);
		$this->mapper->method('update')->willReturnCallback(function (EmergencyContact $contact): EmergencyContact {
			$this->updated[] = $contact;
			return $contact;
		});
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @return EmergencyAccessService
	 */
	private function service(): EmergencyAccessService {
		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->method('findActiveByOwner')->willReturnCallback(
			fn (): EncryptionSuite => $this->suite ?? throw new DoesNotExistException('none')
		);

		$events = $this->createMock(IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(function (AuditEvent $event): void {
			$this->audited[] = $event->getEventType();
		});

		return new EmergencyAccessService(
			mapper: $this->mapper,
			suiteMapper: $suites,
			notificationService: $this->createStub(NotificationService::class),
			auditTrail: new EmergencyAccessAuditTrail(eventDispatcher: $events),
			logger: $this->createStub(LoggerInterface::class),
		);
	}//end service()

	/**
	 * A contact of alice (grantor) for bob (grantee), stored under its id.
	 *
	 * @param string        $id          The id
	 * @param string        $state       The state
	 * @param DateTime|null $requestedAt When the grantee asked, if they did
	 *
	 * @return EmergencyContact
	 */
	private function contact(string $id, string $state, ?DateTime $requestedAt = null): EmergencyContact {
		$contact = new EmergencyContact();
		$contact->setId($id);
		$contact->setGrantorUserId('alice');
		$contact->setGranteeUserId('bob');
		$contact->setWaitPeriodDays(3);
		$contact->setState($state);
		$contact->setRequestedAt($requestedAt);
		$contact->setRecoveryEnvelope('ENVELOPE');
		$this->contacts[$id] = $contact;
		return $contact;
	}//end contact()

	/**
	 * Run a call and return the exception it threw.
	 *
	 * @param callable $call The call
	 *
	 * @return \Throwable
	 */
	private static function refusal(callable $call): \Throwable {
		try {
			$call();
		} catch (\Throwable $exception) {
			return $exception;
		}

		self::fail('Expected a refusal');
	}//end refusal()

	/**
	 * Both lists come straight from the mapper, by the given user.
	 *
	 * @return void
	 */
	public function testListsAskTheMapperForTheUser(): void {
		$mine = [$this->contact(id: 'c1', state: EmergencyContact::STATE_GRANTED)];
		$theirs = [$this->contact(id: 'c2', state: EmergencyContact::STATE_REQUESTED)];
		$this->mapper->expects($this->once())->method('findByGrantor')->with('alice')->willReturn($mine);
		$this->mapper->expects($this->once())->method('findByGrantee')->with('bob')->willReturn($theirs);

		$this->assertSame($mine, $this->service()->listForGrantor(grantorUserId: 'alice'));
		$this->assertSame($theirs, $this->service()->listForGrantee(granteeUserId: 'bob'));
	}//end testListsAskTheMapperForTheUser()

	/**
	 * A grantee without a suite, or with a suite without a certificate, has no certificate to give.
	 *
	 * @return void
	 */
	public function testTheGranteeCertificateNeedsAnActiveSuiteWithACertificate(): void {
		$none = self::refusal(fn () => $this->service()->getGranteeCertificate(granteeUserId: 'bob'));
		$this->assertInstanceOf(InvalidArgumentException::class, $none);
		$this->assertSame('The grantee has no active encryption suite', $none->getMessage());

		$this->suite = new EncryptionSuite();
		$this->suite->setId('suite-bob');
		$this->suite->setCertificate('');
		$empty = self::refusal(fn () => $this->service()->getGranteeCertificate(granteeUserId: 'bob'));
		$this->assertSame('The grantee has no active encryption suite', $empty->getMessage());

		$this->suite->setCertificate('CERT');
		$this->assertSame(['suiteId' => 'suite-bob', 'certificate' => 'CERT'], $this->service()->getGranteeCertificate(granteeUserId: 'bob'));
	}//end testTheGranteeCertificateNeedsAnActiveSuiteWithACertificate()

	/**
	 * Only a granted contact can be requested; a missing one is not found, someone else's is forbidden.
	 *
	 * @return void
	 */
	public function testARequestNeedsTheGranteesGrantedContact(): void {
		$this->contact(id: 'c1', state: EmergencyContact::STATE_REQUESTED, requestedAt: new DateTime());

		$wrongState = self::refusal(fn () => $this->service()->request(granteeUserId: 'bob', id: 'c1'));
		$this->assertInstanceOf(ForbiddenException::class, $wrongState);
		$this->assertSame('Emergency access cannot be requested in its current state', $wrongState->getMessage());

		$missing = self::refusal(fn () => $this->service()->request(granteeUserId: 'bob', id: 'nope'));
		$this->assertInstanceOf(NotFoundException::class, $missing);
		$this->assertSame('Emergency contact not found', $missing->getMessage());

		$other = self::refusal(fn () => $this->service()->request(granteeUserId: 'mallory', id: 'c1'));
		$this->assertInstanceOf(ForbiddenException::class, $other);
		$this->assertSame('You are not the grantee of this emergency contact', $other->getMessage());

		$this->assertSame([], $this->updated);
		$this->assertSame([], $this->audited);
	}//end testARequestNeedsTheGranteesGrantedContact()

	/**
	 * Only a pending request can be declined, and only by the grantor of an existing contact.
	 *
	 * @return void
	 */
	public function testADeclineNeedsTheGrantorsPendingRequest(): void {
		$this->contact(id: 'c1', state: EmergencyContact::STATE_GRANTED);

		$notPending = self::refusal(fn () => $this->service()->decline(grantorUserId: 'alice', id: 'c1'));
		$this->assertInstanceOf(ForbiddenException::class, $notPending);
		$this->assertSame('There is no pending request to decline', $notPending->getMessage());

		$missing = self::refusal(fn () => $this->service()->decline(grantorUserId: 'alice', id: 'nope'));
		$this->assertInstanceOf(NotFoundException::class, $missing);
		$this->assertSame('Emergency contact not found', $missing->getMessage());

		$other = self::refusal(fn () => $this->service()->decline(grantorUserId: 'mallory', id: 'c1'));
		$this->assertInstanceOf(ForbiddenException::class, $other);
		$this->assertSame('You do not own this emergency contact', $other->getMessage());

		$this->assertSame([], $this->updated);
	}//end testADeclineNeedsTheGrantorsPendingRequest()

	/**
	 * A fetch of a contact that does not exist gets the same refusal as any other failed fetch.
	 *
	 * @return void
	 */
	public function testFetchingAnUnknownContactIsTheSameRefusal(): void {
		$missing = self::refusal(fn () => $this->service()->fetchEnvelope(granteeUserId: 'bob', id: 'nope'));
		$this->assertInstanceOf(ForbiddenException::class, $missing);
		$this->assertSame('Emergency access is not available', $missing->getMessage());
	}//end testFetchingAnUnknownContactIsTheSameRefusal()

	/**
	 * A requested contact without a request time is left alone.
	 *
	 * @return void
	 */
	public function testARequestWithoutATimeIsNotPromoted(): void {
		$contact = $this->contact(id: 'c1', state: EmergencyContact::STATE_REQUESTED);

		$this->assertSame($contact, $this->service()->promoteIfElapsed(contact: $contact));
		$this->assertSame(EmergencyContact::STATE_REQUESTED, $contact->getState());
		$this->assertSame([], $this->updated);
	}//end testARequestWithoutATimeIsNotPromoted()

	/**
	 * The sweep approves only the requests whose wait has passed, and counts them.
	 *
	 * @return void
	 */
	public function testTheSweepApprovesOnlyElapsedRequests(): void {
		$elapsed = $this->contact(id: 'old', state: EmergencyContact::STATE_REQUESTED, requestedAt: new DateTime('-4 days'));
		$waiting = $this->contact(id: 'new', state: EmergencyContact::STATE_REQUESTED, requestedAt: new DateTime('-1 day'));
		$alsoElapsed = $this->contact(id: 'older', state: EmergencyContact::STATE_REQUESTED, requestedAt: new DateTime('-30 days'));
		$this->mapper->method('findAllRequested')->willReturn([$elapsed, $waiting, $alsoElapsed]);

		$this->assertSame(2, $this->service()->approveElapsed());
		$this->assertSame(EmergencyContact::STATE_APPROVED, $elapsed->getState());
		$this->assertSame(EmergencyContact::STATE_REQUESTED, $waiting->getState());
		$this->assertSame(EmergencyContact::STATE_APPROVED, $alsoElapsed->getState());
		$this->assertSame([$elapsed, $alsoElapsed], $this->updated);
		$this->assertCount(2, $this->audited);
	}//end testTheSweepApprovesOnlyElapsedRequests()

	/**
	 * A sweep with nothing requested approves nothing.
	 *
	 * @return void
	 */
	public function testAnEmptySweepCountsZero(): void {
		$this->mapper->method('findAllRequested')->willReturn([]);

		$this->assertSame(0, $this->service()->approveElapsed());
		$this->assertSame([], $this->updated);
	}//end testAnEmptySweepCountsZero()
}//end class
