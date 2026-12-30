<?php

/**
 * Unit tests for RecoveryAudit, the audit trail of organisation account recovery.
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
 *
 * @spec openspec/specs/organisation-account-recovery/spec.md#requirement-the-user-is-told-what-happened-and-offered-a-rotation
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Service\RecoveryAudit;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tests for RecoveryAudit.
 */
#[AllowMockObjectsWithoutExpectations]
class RecoveryAuditTest extends TestCase {

	/**
	 * The audit dispatcher.
	 *
	 * @var IEventDispatcher&MockObject
	 */
	private IEventDispatcher&MockObject $dispatcher;

	/**
	 * The event the dispatcher received.
	 *
	 * @var AuditEvent|null
	 */
	private ?AuditEvent $dispatched = null;

	/**
	 * Set up a dispatcher that keeps the event it receives.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->dispatcher = $this->createMock(type: IEventDispatcher::class);
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(
			function (AuditEvent $event): void {
				$this->dispatched = $event;
			}
		);
	}//end setUp()

	/**
	 * A recovery step without metadata carries none.
	 *
	 * @return void
	 */
	public function testRecordWithoutMetadataCarriesNone(): void {
		(new RecoveryAudit(eventDispatcher: $this->dispatcher))->record(
			actorId: 'alice',
			eventType: RecoveryAudit::ENROLLED,
			objectId: 'enrol-1',
		);

		$this->assertNotNull(actual: $this->dispatched);
		$this->assertSame(expected: [], actual: $this->dispatched->getMetadata());
	}//end testRecordWithoutMetadataCarriesNone()

	/**
	 * A recovery step is dispatched as a user-actored account_recovery event.
	 *
	 * @return void
	 */
	public function testRecordDispatchesAUserEventOnTheRecovery(): void {
		$this->dispatcher->expects($this->once())->method('dispatchTyped');

		(new RecoveryAudit(eventDispatcher: $this->dispatcher))->record(
			actorId: 'officer',
			eventType: RecoveryAudit::REQUESTED,
			objectId: 'req-1',
			metadata: ['userId' => 'alice'],
		);

		$this->assertNotNull(actual: $this->dispatched);
		$this->assertSame(expected: 'user', actual: $this->dispatched->getActorType());
		$this->assertSame(expected: 'officer', actual: $this->dispatched->getActorId());
		$this->assertSame(expected: 'recovery.requested', actual: $this->dispatched->getEventType());
		$this->assertSame(expected: 'account_recovery', actual: $this->dispatched->getObjectType());
		$this->assertSame(expected: 'req-1', actual: $this->dispatched->getObjectId());
		$this->assertSame(expected: 'alice', actual: $this->dispatched->getMetadata()['userId'] ?? null);
	}//end testRecordDispatchesAUserEventOnTheRecovery()

	/**
	 * The metadata is passed on whole: the audit service applies the whitelist when it stores the event.
	 *
	 * @return void
	 */
	public function testRecordPassesTheMetadataOnForTheAuditServiceToFilter(): void {
		(new RecoveryAudit(eventDispatcher: $this->dispatcher))->record(
			actorId: 'officer',
			eventType: RecoveryAudit::DECLINED,
			objectId: 'req-2',
			metadata: ['userId' => 'alice', 'reason' => 'free text'],
		);

		$this->assertNotNull(actual: $this->dispatched);
		$this->assertSame(expected: ['userId' => 'alice', 'reason' => 'free text'], actual: $this->dispatched->getMetadata());
		$this->assertSame(expected: 'recovery.declined', actual: $this->dispatched->getEventType());
	}//end testRecordPassesTheMetadataOnForTheAuditServiceToFilter()

	/**
	 * The constants name the recovery event types of the audit whitelist.
	 *
	 * @return void
	 */
	public function testConstantsNameTheRecoveryEventTypes(): void {
		$this->assertSame(expected: 'recovery.requested', actual: RecoveryAudit::REQUESTED);
		$this->assertSame(expected: 'recovery.approved', actual: RecoveryAudit::APPROVED);
		$this->assertSame(expected: 'recovery.declined', actual: RecoveryAudit::DECLINED);
		$this->assertSame(expected: 'recovery.completed', actual: RecoveryAudit::COMPLETED);
	}//end testConstantsNameTheRecoveryEventTypes()
}//end class
