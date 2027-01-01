<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Db\SuiteMigrationMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\SuiteMigrationAbortedEvent;
use OCA\Keepiq\Event\SuiteMigrationCompletedEvent;
use OCA\Keepiq\Exception\MigrationAbortRefusedException;
use OCA\Keepiq\Exception\MigrationIncompleteException;
use OCA\Keepiq\Exception\SuiteMigrationInProgressException;
use OCA\Keepiq\Service\EncryptionSuiteService;
use OCA\Keepiq\Service\LinkShareService;
use OCA\Keepiq\Service\MigrationService;
use OCA\Keepiq\Service\MigrationWorkService;
use OCA\Keepiq\Service\WriteLockService;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class MigrationServiceTest extends TestCase {

	private MigrationService $service;

	private SuiteMigrationMapper&MockObject $migrationMapper;

	private EncryptionSuiteMapper&MockObject $suiteMapper;

	private MigrationWorkService&MockObject $workService;

	private EncryptionSuiteService&MockObject $suiteService;

	private LinkShareService&MockObject $linkShareService;

	private WriteLockService&Stub $writeLockService;

	protected function setUp(): void {
		$this->migrationMapper = $this->createMock(SuiteMigrationMapper::class);
		$this->suiteMapper = $this->createMock(EncryptionSuiteMapper::class);
		$this->workService = $this->createMock(MigrationWorkService::class);
		$this->suiteService = $this->createMock(EncryptionSuiteService::class);
		$this->linkShareService = $this->createMock(LinkShareService::class);
		$this->writeLockService = $this->createStub(WriteLockService::class);
		$logger = $this->createStub(LoggerInterface::class);

		// Named arguments: the constructor gained collaborators for the terminal
		// work moved out of EncryptionSuiteController, and positional wiring
		// would silently slot the logger into the suite-service parameter.
		$this->service = new MigrationService(
			mapper: $this->migrationMapper,
			suiteMapper: $this->suiteMapper,
			suiteService: $this->suiteService,
			linkShareService: $this->linkShareService,
			workService: $this->workService,
			writeLockService: $this->writeLockService,
			logger: $logger,
		);
	}//end setUp()

	public function testInitiateCompromiseRecovery(): void {
		$this->migrationMapper->expects($this->once())->method('insert');

		$migration = $this->service->initiateCompromiseRecovery('old-suite', 'new-suite');

		$this->assertEquals('in_progress', $migration->getStatus());
		$this->assertEquals('old-suite', $migration->getOldSuiteId());
		$this->assertEquals('new-suite', $migration->getNewSuiteId());
	}//end testInitiateCompromiseRecovery()

	public function testCompleteMigrationSetsMigrationCompleted(): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');
		$migration->setStatus('in_progress');

		$this->migrationMapper->method('findById')->willReturn($migration);
		$this->migrationMapper->expects($this->once())->method('update');

		// The owner has to resolve for the safety gates to be evaluable at all;
		// an unresolvable owner is now a refusal, covered by its own test.
		$suite = new EncryptionSuite();
		$suite->setId('old-suite');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');
		$this->suiteMapper->method('findById')->willReturn($suite);
		$this->stubNothingOutstanding();

		// The old suite is marked compromised through EncryptionSuiteService
		// (mocked here), never by writing the suite mapper directly.
		$this->suiteMapper->expects($this->never())->method('update');

		$result = $this->service->completeMigration('migration-1');

		$this->assertEquals('completed', $result['status']);
		$this->assertNotNull($result['completedAt']);
	}//end testCompleteMigrationSetsMigrationCompleted()

	public function testCompleteMigrationWithErrors(): void {
		// The owner must be arranged: an unresolvable owner is now a refusal
		// rather than a silent skip of every safety gate, so a migration with
		// no resolvable suite owner never reaches a terminal status.
		$this->arrangeOwnedMigration();
		$this->stubNothingOutstanding();

		$result = $this->service->completeMigration('migration-1', true);

		$this->assertEquals('completed_with_errors', $result['status']);
	}//end testCompleteMigrationWithErrors()

	/**
	 * An unresolvable owner refuses termination instead of failing open.
	 *
	 * The gate used to return [0, []] when resolveOwnerId() came back null,
	 * which skipped dropVersionsBeyondWindow, assertNothingUnaccountedFor AND
	 * assertLossAcknowledged, drove the migration to `completed`, and called
	 * markCompromised on a suite that may still have held every secret. An
	 * unresolvable owner means the gate cannot be evaluated, which is not the
	 * same as the gate passing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-a-migration-always-has-a-way-to-terminate
	 */
	public function testUnresolvableOwnerRefusesTerminationRatherThanFailingOpen(): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');
		$migration->setStatus('in_progress');

		$this->migrationMapper->method('findById')->willReturn($migration);
		// No suite arranged, so resolveOwnerId() yields null.

		$this->suiteService->expects($this->never())->method('markCompromised');
		$this->migrationMapper->expects($this->never())->method('update');

		$this->expectException(MigrationIncompleteException::class);

		$this->service->completeMigration('migration-1');
	}//end testUnresolvableOwnerRefusesTerminationRatherThanFailingOpen()

	/**
	 * A suite whose owner is the empty string resolves no owner either, so
	 * completion is refused before anything is marked.
	 *
	 * @return void
	 */
	public function testAnEmptySuiteOwnerRefusesTermination(): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');
		$migration->setStatus('in_progress');
		$suite = new EncryptionSuite();
		$suite->setId('old-suite');
		$suite->setOwnerId('');

		$this->migrationMapper->method('findById')->willReturn($migration);
		$this->suiteMapper->expects($this->once())->method('findById')->with('old-suite')->willReturn($suite);
		$this->suiteService->expects($this->never())->method('markCompromised');
		$this->workService->expects($this->never())->method('dropVersionsBeyondWindow');

		$this->expectException(MigrationIncompleteException::class);

		$this->service->completeMigration('migration-1');
	}//end testAnEmptySuiteOwnerRefusesTermination()

	/**
	 * The in-progress migration of an owner is found through the first of
	 * their suites that has one.
	 *
	 * @return void
	 */
	public function testGetInProgressMigrationFindsItThroughTheOwnersSuites(): void {
		$first = new EncryptionSuite();
		$first->setId('suite-a');
		$second = new EncryptionSuite();
		$second->setId('suite-b');
		$open = new SuiteMigration();
		$open->setId('migration-9');

		$this->suiteMapper->method('findByOwner')->willReturnMap([['user', 'alice', [$first, $second]]]);
		$this->migrationMapper->method('hasInProgress')->willReturnCallback(static fn (string $id): bool => $id === 'suite-b');
		$this->migrationMapper->expects($this->once())->method('findInProgressByOldSuiteId')->with('suite-b')->willReturn($open);

		$this->assertSame($open, $this->service->getInProgressMigration('user', 'alice'));
	}//end testGetInProgressMigrationFindsItThroughTheOwnersSuites()

	/**
	 * Without an open migration on any suite the lookup throws.
	 *
	 * @return void
	 */
	public function testGetInProgressMigrationThrowsWhenNoneIsOpen(): void {
		$suite = new EncryptionSuite();
		$suite->setId('suite-a');
		$this->suiteMapper->method('findByOwner')->willReturn([$suite]);
		$this->migrationMapper->method('hasInProgress')->willReturn(false);

		$this->expectException(\OCP\AppFramework\Db\DoesNotExistException::class);

		$this->service->getInProgressMigration('user', 'alice');
	}//end testGetInProgressMigrationThrowsWhenNoneIsOpen()

	/**
	 * A migration is fetched by id from the mapper.
	 *
	 * @return void
	 */
	public function testGetMigrationReadsTheMapper(): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-3');
		$this->migrationMapper->method('findById')->willReturnMap([['migration-3', $migration]]);

		$this->assertSame($migration, $this->service->getMigration('migration-3'));
	}//end testGetMigrationReadsTheMapper()

	/**
	 * Completion is idempotent: the destructive cascade is not replayable.
	 *
	 * Replaying complete() with a retained migration id used to re-run
	 * markCompromised (overwriting audit fields), delete every link share and
	 * passkey created AFTER the rotation, and re-dispatch the completion event.
	 * An ordinary client retry of a timed-out POST was enough.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-a-migration-always-has-a-way-to-terminate
	 */
	public function testCompletingAnAlreadyCompletedMigrationIsANoOp(): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');
		$migration->setStatus('completed');

		$this->migrationMapper->method('findById')->willReturn($migration);

		$this->suiteService->expects($this->never())->method('markCompromised');
		$this->migrationMapper->expects($this->never())->method('update');
		$this->workService->expects($this->never())->method('dropVersionsBeyondWindow');

		$result = $this->service->completeMigration('migration-1');

		$this->assertSame('completed', $result['status']);
		$this->assertTrue($result['alreadyCompleted']);
	}//end testCompletingAnAlreadyCompletedMigrationIsANoOp()

	public function testIsWriteLockedWhenMigrationInProgress(): void {
		// Delegated to WriteLockService so there is one implementation; the
		// walk over the owner's suites is covered by WriteLockServiceTest.
		$this->writeLockService->method('isWriteLocked')->willReturn(true);

		$this->assertTrue($this->service->isWriteLocked('user', 'testuser'));
	}//end testIsWriteLockedWhenMigrationInProgress()

	public function testIsNotWriteLockedWhenNoMigration(): void {
		$this->writeLockService->method('isWriteLocked')->willReturn(false);

		$this->assertFalse($this->service->isWriteLocked('user', 'testuser'));
	}//end testIsNotWriteLockedWhenNoMigration()

	/**
	 * Aborting an untouched migration restores the old suite and discards the
	 * successor by DELETING it (never revoking, which would cascade the
	 * user-suite revocation side effects).
	 *
	 * @return void
	 */
	public function testAbortRestoresOldSuiteAndDeletesTheSuccessor(): void {
		$migration = $this->arrangeAbortableMigration(committed: 0);

		$this->migrationMapper->expects($this->once())->method('update');
		// The successor is DELETED, not revoked — revokeSuite must never run.
		$this->suiteMapper->expects($this->once())->method('delete');
		$this->suiteService->expects($this->never())->method('revokeSuite');
		$this->workService->expects($this->once())->method('clearFailureAccounting');

		$result = $this->service->abortMigration('migration-1');

		$this->assertTrue($result['aborted']);
		$this->assertSame('aborted', $migration->getStatus());
	}//end testAbortRestoresOldSuiteAndDeletesTheSuccessor()

	/**
	 * Once a record has been committed to the new suite, abort is refused and
	 * reports the committed count; nothing is torn down.
	 *
	 * @return void
	 */
	public function testAbortRefusedAfterARecordHasBeenCommitted(): void {
		$this->arrangeAbortableMigration(committed: 3);

		$this->migrationMapper->expects($this->never())->method('update');
		$this->suiteMapper->expects($this->never())->method('delete');

		try {
			$this->service->abortMigration('migration-1');
			$this->fail('Expected MigrationAbortRefusedException');
		} catch (MigrationAbortRefusedException $e) {
			$this->assertSame(3, $e->getCommitted());
		}
	}//end testAbortRefusedAfterARecordHasBeenCommitted()

	/**
	 * Aborting an already-terminated migration is a no-op, not a second
	 * teardown — mirrors completeMigration's idempotency guard.
	 *
	 * @return void
	 */
	public function testAbortingAnAlreadyTerminatedMigrationIsANoOp(): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');
		$migration->setStatus('completed');
		$this->migrationMapper->method('findById')->willReturn($migration);

		$this->migrationMapper->expects($this->never())->method('update');
		$this->suiteMapper->expects($this->never())->method('delete');

		$result = $this->service->abortMigration('migration-1');

		$this->assertFalse($result['aborted']);
		$this->assertTrue($result['alreadyTerminated']);
	}//end testAbortingAnAlreadyTerminatedMigrationIsANoOp()

	/**
	 * Abort dispatches SuiteMigrationAbortedEvent and NEVER
	 * SuiteMigrationCompletedEvent — the latter runs the terminal cascade
	 * (compromise-flagging, link-share revocation, emergency-access
	 * invalidation) that must not fire when nothing migrated.
	 *
	 * @return void
	 */
	public function testAbortDispatchesAbortedEventNotCompleted(): void {
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$service = new MigrationService(
			mapper: $this->migrationMapper,
			suiteMapper: $this->suiteMapper,
			suiteService: $this->suiteService,
			linkShareService: $this->linkShareService,
			workService: $this->workService,
			writeLockService: $this->writeLockService,
			logger: $this->createStub(LoggerInterface::class),
			eventDispatcher: $dispatcher,
		);
		$this->arrangeAbortableMigration(committed: 0);

		$dispatched = [];
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function (object $event) use (&$dispatched): void {
				$dispatched[] = $event::class;
			}
		);

		$service->abortMigration('migration-1');

		$this->assertContains(SuiteMigrationAbortedEvent::class, $dispatched);
		$this->assertNotContains(SuiteMigrationCompletedEvent::class, $dispatched);
	}//end testAbortDispatchesAbortedEventNotCompleted()

	/**
	 * Wire an in-progress, abortable migration: the old suite resolves to an
	 * owner and the successor is a distinct suite so the delete path is
	 * exercised. `committed` sets what countCommitted reports.
	 *
	 * @param int $committed How many records countCommitted should report
	 *
	 * @return SuiteMigration
	 */
	private function arrangeAbortableMigration(int $committed): SuiteMigration {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');
		$migration->setStatus('in_progress');
		$this->migrationMapper->method('findById')->willReturn($migration);

		$old = new EncryptionSuite();
		$old->setId('old-suite');
		$old->setOwnerType('user');
		$old->setOwnerId('alice');

		$successor = new EncryptionSuite();
		$successor->setId('new-suite');
		$successor->setOwnerType('user');
		$successor->setOwnerId('alice');

		$this->suiteMapper->method('findById')->willReturnCallback(
			static function (string $id) use ($old, $successor): EncryptionSuite {
				return ($id === 'new-suite') ? $successor : $old;
			}
		);

		$this->workService->method('countCommitted')->willReturn($committed);

		return $migration;
	}//end arrangeAbortableMigration()

	/**
	 * Wire an in-progress migration whose old suite resolves to an owner, so
	 * the owner-scoped terminal work and the completion gate both engage.
	 *
	 * @return SuiteMigration
	 */
	private function arrangeOwnedMigration(): SuiteMigration {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId('old-suite');
		$migration->setNewSuiteId('new-suite');
		$migration->setStatus('in_progress');

		$suite = new EncryptionSuite();
		$suite->setId('old-suite');
		$suite->setOwnerType('user');
		$suite->setOwnerId('alice');

		$this->migrationMapper->method('findById')->willReturn($migration);
		$this->suiteMapper->method('findById')->willReturn($suite);

		return $migration;
	}//end arrangeOwnedMigration()

	/**
	 * Stub rows left on the old suite that NOBODY ATTEMPTED — an unfinished
	 * migration. These block completion.
	 *
	 * @param int $secrets Unattempted secrets
	 * @param int $versions Unattempted version rows
	 * @param int $grants Unattempted attachment grants
	 *
	 * @return void
	 */
	private function stubUnattempted(int $secrets, int $versions, int $grants): void {
		$total = ($secrets + $versions + $grants);

		$this->workService->method('countOutstanding')->willReturn(
			[
				'secrets' => $secrets,
				'versions' => $versions,
				'attachmentGrants' => $grants,
				'total' => $total,
				'unaccountedSecrets' => $secrets,
				'unaccountedVersions' => $versions,
				'unaccountedGrants' => $grants,
				'unaccountedTotal' => $total,
				'failedTotal' => 0,
			]
		);
	}//end stubUnattempted()

	/**
	 * Stub rows left on the old suite that were ALL attempted and reported
	 * unrecoverable. These do not block completion, but finalising them
	 * requires an acknowledgement.
	 *
	 * @param int $failedSecrets How many secrets failed
	 *
	 * @return void
	 */
	private function stubFailedOnly(int $failedSecrets): void {
		$this->workService->method('countOutstanding')->willReturn(
			[
				'secrets' => $failedSecrets,
				'versions' => 0,
				'attachmentGrants' => 0,
				'total' => $failedSecrets,
				'unaccountedSecrets' => 0,
				'unaccountedVersions' => 0,
				'unaccountedGrants' => 0,
				'unaccountedTotal' => 0,
				'failedTotal' => $failedSecrets,
			]
		);

		$rows = [];
		for ($index = 0; $index < $failedSecrets; $index++) {
			$rows[] = [
				'id' => 'secret-' . $index,
				'name' => 'unreadable-' . $index,
				'error' => 'secrets: could not decrypt with the old key',
			];
		}

		$this->workService->method('listUnrecoverable')->willReturn($rows);

		// The acknowledgement threshold now comes from a COUNT over the failure
		// table, not from the size of the (capped) display list above. With more
		// failures than the display cap those two numbers differ, and only the
		// count can be satisfied.
		$this->workService->method('countUnrecoverable')->willReturn($failedSecrets);
	}//end stubFailedOnly()

	/**
	 * Stub a fully-migrated old suite: nothing left at all.
	 *
	 * @return void
	 */
	private function stubNothingOutstanding(): void {
		$this->stubUnattempted(secrets: 0, versions: 0, grants: 0);
		$this->workService->method('listUnrecoverable')->willReturn([]);
		$this->workService->method('countUnrecoverable')->willReturn(0);
	}//end stubNothingOutstanding()

	/**
	 * Test completion is refused while unattempted rows remain.
	 *
	 * Terminating marks the old suite compromised, and a compromised suite
	 * refuses to serve its ciphertext — so finalising an unfinished migration
	 * would take every row it never reached down with it.
	 *
	 * @return void
	 */
	public function testCompleteRefusedWhileUnattemptedRowsRemain(): void {
		$this->arrangeOwnedMigration();
		// The attachment-grant pass never ran.
		$this->stubUnattempted(secrets: 0, versions: 0, grants: 3);

		// Nothing terminal may happen: the suite stays active, the write lock
		// stays on, and the migration row is not transitioned.
		$this->migrationMapper->expects($this->never())->method('update');

		$this->expectException(MigrationIncompleteException::class);

		$this->service->completeMigration('migration-1');
	}//end testCompleteRefusedWhileUnattemptedRowsRemain()

	/**
	 * Test the refusal message names what has not been migrated and points at
	 * resuming rather than at giving up.
	 *
	 * @return void
	 */
	public function testRefusalReportsTheUnattemptedCounts(): void {
		$this->arrangeOwnedMigration();
		$this->stubUnattempted(secrets: 2, versions: 5, grants: 1);

		try {
			$this->service->completeMigration('migration-1');
			$this->fail('Expected MigrationIncompleteException');
		} catch (MigrationIncompleteException $e) {
			$this->assertStringContainsString('8 record(s)', $e->getMessage());
			$this->assertStringContainsString('2 secret(s)', $e->getMessage());
			$this->assertStringContainsString('5 version(s)', $e->getMessage());
			$this->assertStringContainsString('1 attachment grant(s)', $e->getMessage());
			$this->assertStringContainsString('can be resumed', $e->getMessage());
		}
	}//end testRefusalReportsTheUnattemptedCounts()

	/**
	 * Test a refused completion leaves the old suite active.
	 *
	 * This is the whole point of the gate: the vault must stay readable so the
	 * migration can be resumed.
	 *
	 * @return void
	 */
	public function testRefusedCompletionDoesNotMarkSuiteCompromised(): void {
		$this->arrangeOwnedMigration();
		$this->stubUnattempted(secrets: 1, versions: 0, grants: 0);

		$this->suiteService->expects($this->never())->method('markCompromised');
		$this->linkShareService->expects($this->never())->method('deleteMadeBy');

		$this->expectException(MigrationIncompleteException::class);

		$this->service->completeMigration('migration-1');
	}//end testRefusedCompletionDoesNotMarkSuiteCompromised()

	/**
	 * Test an attempted-and-failed row no longer blocks completion, but is not
	 * finalised without an acknowledgement either.
	 *
	 * Retrying will not help these, so holding the migration open would leave
	 * the vault write-locked with no way out. Locking them out is still the
	 * user's call, never a side effect of the client calling complete.
	 *
	 * @return void
	 */
	public function testFailedRowsDoNotBlockButRequireAcknowledgement(): void {
		$this->arrangeOwnedMigration();
		$this->stubFailedOnly(failedSecrets: 1);

		$this->suiteService->expects($this->never())->method('markCompromised');
		$this->migrationMapper->expects($this->never())->method('update');

		try {
			$this->service->completeMigration('migration-1');
			$this->fail('Expected MigrationIncompleteException');
		} catch (MigrationIncompleteException $e) {
			$this->assertStringContainsString('could not be decrypted with the old key', $e->getMessage());
			$this->assertStringContainsString('acceptUnrecoverable=1', $e->getMessage());
			// The user must be told the data itself is not thrown away.
			$this->assertStringContainsString('ciphertext is retained', $e->getMessage());
		}
	}//end testFailedRowsDoNotBlockButRequireAcknowledgement()

	/**
	 * Test a mismatched acknowledgement is refused.
	 *
	 * Guards the case that matters: a run where far more failed than the client
	 * believes must not be waved through by a stale or optimistic number.
	 *
	 * @return void
	 */
	public function testMismatchedAcknowledgementIsRefused(): void {
		$this->arrangeOwnedMigration();
		$this->stubFailedOnly(failedSecrets: 40);

		$this->suiteService->expects($this->never())->method('markCompromised');

		$this->expectException(MigrationIncompleteException::class);

		$this->service->completeMigration('migration-1', false, 1);
	}//end testMismatchedAcknowledgementIsRefused()

	/**
	 * Test an acknowledged loss finalises, locks the old suite and reports the
	 * secrets that lost access.
	 *
	 * @return void
	 */
	public function testAcknowledgedLossFinalisesAndLocksTheOldSuite(): void {
		$this->arrangeOwnedMigration();
		$this->stubFailedOnly(failedSecrets: 2);
		$this->workService->method('dropVersionsBeyondWindow')->willReturn(0);
		$this->suiteService->method('markCompromised')->willReturn(new EncryptionSuite());

		// The old suite IS locked here — that is the user's acknowledged
		// decision, and it is what stops the leaked key serving the rest.
		$this->suiteService->expects($this->once())->method('markCompromised');

		$result = $this->service->completeMigration('migration-1', false, 2);

		$this->assertSame('completed_with_errors', $result['status']);
		$this->assertCount(2, $result['unrecoverable']);
		$this->assertSame('unreadable-0', $result['unrecoverable'][0]['name']);
	}//end testAcknowledgedLossFinalisesAndLocksTheOldSuite()

	/**
	 * Test completion proceeds once nothing is left on the old suite, and does
	 * its terminal work in the specified order.
	 *
	 * @return void
	 */
	public function testCompleteProceedsAndPerformsTerminalWorkInOrder(): void {
		$this->arrangeOwnedMigration();
		$this->stubNothingOutstanding();
		$this->workService->method('dropVersionsBeyondWindow')->willReturn(7);

		$order = [];
		$this->suiteService->method('markCompromised')
			->willReturnCallback(
				function () use (&$order) {
					$order[] = 'markCompromised';
					return new EncryptionSuite();
				}
			);
		$this->linkShareService->method('deleteMadeBy')
			->willReturnCallback(
				function () use (&$order) {
					$order[] = 'revokeLinkShares';
				}
			);
		$this->migrationMapper->method('update')
			->willReturnCallback(
				function ($entity) use (&$order) {
					$order[] = 'transitionMigration';
					return $entity;
				}
			);

		$result = $this->service->completeMigration('migration-1');

		$this->assertSame('completed', $result['status']);
		$this->assertNotNull($result['completedAt']);
		// Reported so the dialog can state the version-history loss.
		$this->assertSame(7, $result['droppedVersions']);

		// The old suite is only marked compromised after the gate has passed,
		// and the link-share cascade follows it.
		$this->assertSame(
			['transitionMigration', 'markCompromised', 'revokeLinkShares'],
			$order
		);
	}//end testCompleteProceedsAndPerformsTerminalWorkInOrder()

	/**
	 * Test out-of-window version rows are dropped before the gate is evaluated.
	 *
	 * Rows the client was never asked to migrate must not hold the gate shut.
	 *
	 * @return void
	 */
	public function testVersionDropRunsBeforeTheGate(): void {
		$this->arrangeOwnedMigration();
		$this->stubNothingOutstanding();

		$order = [];
		$this->workService->method('dropVersionsBeyondWindow')
			->willReturnCallback(
				function () use (&$order) {
					$order[] = 'drop';
					return 4;
				}
			);
		$this->workService->method('countOutstanding')
			->willReturnCallback(
				function () use (&$order) {
					$order[] = 'gate';
					return [
						'secrets' => 0,
						'versions' => 0,
						'attachmentGrants' => 0,
						'total' => 0,
					];
				}
			);

		$this->service->completeMigration('migration-1');

		$this->assertSame(['drop', 'gate'], $order);
	}//end testVersionDropRunsBeforeTheGate()

	/**
	 * A suite at either end of an in-progress migration cannot be revoked
	 * (keepiq#803): revoking the old end blocks the reads the migration needs,
	 * revoking the new end strands what it already re-encrypted.
	 *
	 * @param string $end Which end of the migration the suite is.
	 *
	 * @return void
	 */
	#[DataProvider('migrationEndProvider')]
	public function testASuiteInAnInProgressMigrationIsRefused(string $end): void {
		$migration = new SuiteMigration();
		$migration->setId('migration-1');
		$migration->setOldSuiteId($end === 'old' ? 'suite-1' : 'other-suite');
		$migration->setNewSuiteId($end === 'new' ? 'suite-1' : 'other-suite');
		$migration->setStatus('in_progress');
		$this->migrationMapper->method('findBySuiteId')->willReturnMap([['suite-1', [$migration]]]);

		$this->expectException(SuiteMigrationInProgressException::class);
		$this->service->assertNoMigrationInProgress(suiteId: 'suite-1');
	}//end testASuiteInAnInProgressMigrationIsRefused()

	/**
	 * The two ends of a migration.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function migrationEndProvider(): array {
		return ['old suite' => ['old'], 'new suite' => ['new']];
	}//end migrationEndProvider()

	/**
	 * Finished migrations, or none, do not block a revoke.
	 *
	 * @return void
	 */
	public function testFinishedMigrationsDoNotBlockARevoke(): void {
		$migrations = [];
		foreach (['completed', 'completed_with_errors', 'aborted'] as $i => $status) {
			$migration = new SuiteMigration();
			$migration->setId('migration-' . $i);
			$migration->setOldSuiteId('suite-1');
			$migration->setNewSuiteId('other-suite');
			$migration->setStatus($status);
			$migrations[] = $migration;
		}
		$this->migrationMapper->method('findBySuiteId')->willReturn($migrations);

		$this->service->assertNoMigrationInProgress(suiteId: 'suite-1');
		$this->addToAssertionCount(1);
	}//end testFinishedMigrationsDoNotBlockARevoke()

	/**
	 * findInProgressForSuite() returns the suite's open migration and ignores
	 * finished ones; it changes nothing.
	 *
	 * @return void
	 */
	public function testFindInProgressForSuiteReturnsOnlyTheOpenMigration(): void {
		$finished = new SuiteMigration();
		$finished->setId('migration-0');
		$finished->setStatus('completed');
		$open = new SuiteMigration();
		$open->setId('migration-1');
		$open->setStatus('in_progress');
		$this->migrationMapper->method('findBySuiteId')->willReturnMap([['suite-1', [$finished, $open]]]);
		$this->migrationMapper->expects($this->never())->method('update');

		$this->assertSame('migration-1', $this->service->findInProgressForSuite(suiteId: 'suite-1')?->getId());
	}//end testFindInProgressForSuiteReturnsOnlyTheOpenMigration()

	/**
	 * Nothing open: nothing found.
	 *
	 * @return void
	 */
	public function testFindInProgressForSuiteIsNullWithoutAnOpenMigration(): void {
		$this->migrationMapper->method('findBySuiteId')->willReturn([]);

		$this->assertNull($this->service->findInProgressForSuite(suiteId: 'suite-1'));
	}//end testFindInProgressForSuiteIsNullWithoutAnOpenMigration()

	/**
	 * terminateForCompromise() ends the migration as `terminated` and
	 * dispatches the aborted event, which unlocks the SecretRequests it locked
	 * (keepiq#809 review).
	 *
	 * @return void
	 */
	public function testTerminateForCompromiseEndsTheMigration(): void {
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$service = new MigrationService(
			mapper: $this->migrationMapper,
			suiteMapper: $this->suiteMapper,
			suiteService: $this->suiteService,
			linkShareService: $this->linkShareService,
			workService: $this->workService,
			writeLockService: $this->writeLockService,
			logger: $this->createStub(LoggerInterface::class),
			eventDispatcher: $dispatcher,
		);
		$open = new SuiteMigration();
		$open->setId('migration-1');
		$open->setOldSuiteId('suite-1');
		$open->setNewSuiteId('suite-2');
		$open->setStatus('in_progress');
		$this->migrationMapper->expects($this->once())->method('update')
			->with($this->callback(static fn (SuiteMigration $m): bool => $m->getStatus() === 'terminated'));
		$dispatched = [];
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function (object $event) use (&$dispatched): void {
				$dispatched[] = $event;
			}
		);

		$service->terminateForCompromise(migration: $open, actorId: 'admin');

		$this->assertSame('terminated', $open->getStatus());
		$this->assertInstanceOf(SuiteMigrationAbortedEvent::class, $dispatched[0]);

		// keepiq#870: the termination reaches the audit trail, actored by the admin.
		$audits = $this->auditEventsIn($dispatched);
		$this->assertCount(1, $audits);
		$this->assertSame(AuditEventTypes::SUITE_MIGRATION_TERMINATED, $audits[0]->getEventType());
		$this->assertSame(AuditEvent::ACTOR_USER, $audits[0]->getActorType());
		$this->assertSame('admin', $audits[0]->getActorId());
		$this->assertSame('suite-1', $audits[0]->getObjectId());
		$this->assertSame('migration-1', $audits[0]->getMetadata()['migrationId']);
	}//end testTerminateForCompromiseEndsTheMigration()

	/**
	 * Without an actor (a caller that has not passed one yet) the termination
	 * is still audited, as a system event, rather than dropped.
	 *
	 * @return void
	 */
	public function testTerminateForCompromiseWithoutAnActorIsAuditedAsSystem(): void {
		[$service, $dispatched] = $this->serviceWithCollector();
		$open = new SuiteMigration();
		$open->setId('migration-1');
		$open->setOldSuiteId('suite-1');
		$open->setNewSuiteId('suite-2');
		$open->setStatus('in_progress');

		$service->terminateForCompromise(migration: $open);

		$audits = $this->auditEventsIn($dispatched->getArrayCopy());
		$this->assertCount(1, $audits);
		$this->assertSame(AuditEventTypes::SUITE_MIGRATION_TERMINATED, $audits[0]->getEventType());
		$this->assertSame(AuditEvent::ACTOR_SYSTEM, $audits[0]->getActorType());
	}//end testTerminateForCompromiseWithoutAnActorIsAuditedAsSystem()

	/**
	 * An abort reaches the audit trail as suite.recovery_aborted, actored by
	 * whoever aborted, on the old suite (keepiq#859, keepiq#870).
	 *
	 * @return void
	 */
	public function testAbortRecordsARecoveryAbortedAuditEvent(): void {
		[$service, $dispatched] = $this->serviceWithCollector();
		$this->arrangeAbortableMigration(committed: 0);

		$service->abortMigration(migrationId: 'migration-1', actorId: 'alice');

		$audits = $this->auditEventsIn($dispatched->getArrayCopy());
		$this->assertCount(1, $audits);
		$this->assertSame(AuditEventTypes::SUITE_RECOVERY_ABORTED, $audits[0]->getEventType());
		$this->assertSame('alice', $audits[0]->getActorId());
		$this->assertSame('suite', $audits[0]->getObjectType());
		$this->assertSame('old-suite', $audits[0]->getObjectId());
		$this->assertSame('new-suite', $audits[0]->getMetadata()['newSuiteId']);
	}//end testAbortRecordsARecoveryAbortedAuditEvent()

	/**
	 * A refused abort and a no-op abort leave no aborted record: nothing was
	 * aborted.
	 *
	 * @return void
	 */
	public function testARefusedAbortRecordsNoAbortedAuditEvent(): void {
		[$service, $dispatched] = $this->serviceWithCollector();
		$this->arrangeAbortableMigration(committed: 2);

		try {
			$service->abortMigration(migrationId: 'migration-1', actorId: 'alice');
			$this->fail('Expected MigrationAbortRefusedException');
		} catch (MigrationAbortRefusedException) {
			// Expected.
		}

		$this->assertSame([], $this->auditEventsIn($dispatched->getArrayCopy()));
	}//end testARefusedAbortRecordsNoAbortedAuditEvent()

	/**
	 * Starting a recovery is audited when it starts, actored by the owner of
	 * the old suite (keepiq#870).
	 *
	 * @return void
	 */
	public function testInitiateRecordsRecoveryStarted(): void {
		[$service, $dispatched] = $this->serviceWithCollector();
		$old = new EncryptionSuite();
		$old->setId('old-suite');
		$old->setOwnerType('user');
		$old->setOwnerId('alice');
		$this->suiteMapper->method('findById')->willReturn($old);

		$service->initiateCompromiseRecovery('old-suite', 'new-suite');

		$audits = $this->auditEventsIn($dispatched->getArrayCopy());
		$this->assertCount(1, $audits);
		$this->assertSame(AuditEventTypes::SUITE_RECOVERY_STARTED, $audits[0]->getEventType());
		$this->assertSame('alice', $audits[0]->getActorId());
		$this->assertSame('old-suite', $audits[0]->getObjectId());
	}//end testInitiateRecordsRecoveryStarted()

	/**
	 * The service with a dispatcher that collects every event.
	 *
	 * @return array{0:MigrationService,1:\ArrayObject<int,object>}
	 */
	private function serviceWithCollector(): array {
		$dispatched = new \ArrayObject();
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function (object $event) use ($dispatched): void {
				$dispatched->append($event);
			}
		);

		$service = new MigrationService(
			mapper: $this->migrationMapper,
			suiteMapper: $this->suiteMapper,
			suiteService: $this->suiteService,
			linkShareService: $this->linkShareService,
			workService: $this->workService,
			writeLockService: $this->writeLockService,
			logger: $this->createStub(LoggerInterface::class),
			eventDispatcher: $dispatcher,
		);

		return [$service, $dispatched];
	}//end serviceWithCollector()

	/**
	 * The audit events among the dispatched events.
	 *
	 * @param array<int,object> $dispatched The dispatched events
	 *
	 * @return list<AuditEvent>
	 */
	private function auditEventsIn(array $dispatched): array {
		return array_values(array_filter($dispatched, static fn (object $event): bool => $event instanceof AuditEvent));
	}//end auditEventsIn()
}//end class
