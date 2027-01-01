<?php

/**
 * Keepiq Migration Service
 *
 * Tracks compromise recovery migrations (suite to suite).
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use DateTime;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Db\SuiteMigrationMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\SuiteMigrationAbortedEvent;
use OCA\Keepiq\Event\SuiteMigrationStartedEvent;
use OCA\Keepiq\Exception\MigrationAbortRefusedException;
use OCA\Keepiq\Exception\MigrationIncompleteException;
use OCA\Keepiq\Exception\SuiteMigrationInProgressException;
use OCA\Keepiq\Kernel\Contracts\MigrationServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Tracks compromise recovery migrations (suite to suite).
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Terminating a migration is an
 *   ordered sequence over several subsystems — suite status, link shares,
 *   passkeys, the outstanding-row gate and the completion event — and the order
 *   is the security property. Keeping the sequence in one place is the point.
 */
class MigrationService implements MigrationServiceInterface {
	/**
	 * Constructor for MigrationService.
	 *
	 * @param SuiteMigrationMapper $mapper The suite migration mapper
	 * @param EncryptionSuiteMapper $suiteMapper The encryption suite mapper
	 * @param EncryptionSuiteService $suiteService The suite service (terminal markCompromised)
	 * @param LinkShareService $linkShareService The link share service (terminal cascade-revoke)
	 * @param MigrationWorkService $workService The work service (outstanding-row evidence)
	 * @param WriteLockService $writeLockService The write-lock oracle
	 * @param LoggerInterface $logger The logger interface
	 * @param IEventDispatcher|null $eventDispatcher The optional event dispatcher
	 * @param \OCA\Keepiq\Service\PasskeyService|null $passkeyService The passkey service (null when unwired)
	 *
	 * @return void
	 */
	public function __construct(
		private SuiteMigrationMapper $mapper,
		private EncryptionSuiteMapper $suiteMapper,
		private EncryptionSuiteService $suiteService,
		private LinkShareService $linkShareService,
		private MigrationWorkService $workService,
		private WriteLockService $writeLockService,
		private LoggerInterface $logger,
		private ?IEventDispatcher $eventDispatcher = null,
		private ?\OCA\Keepiq\Service\PasskeyService $passkeyService = null,
	) {
	}//end __construct()

	/**
	 * Initiate a compromise recovery migration.
	 *
	 * @param string $oldSuiteId The old suite ID
	 * @param string $newSuiteId The new suite ID
	 *
	 * @return SuiteMigration
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-4
	 */
	public function initiateCompromiseRecovery(string $oldSuiteId, string $newSuiteId): SuiteMigration {
		$migration = new SuiteMigration();
		$migration->setId(Uuid::uuid4()->toString());
		$migration->setOldSuiteId($oldSuiteId);
		$migration->setNewSuiteId($newSuiteId);
		$migration->setStatus('in_progress');
		$migration->setStartedAt(new DateTime());

		$this->mapper->insert($migration);

		$this->logger->info("Keepiq: Compromise recovery started, migrating from {$oldSuiteId} to {$newSuiteId}");

		if ($this->eventDispatcher !== null) {
			$this->eventDispatcher->dispatchTyped(
				new SuiteMigrationStartedEvent(
					oldSuiteId: $oldSuiteId,
					newSuiteId: $newSuiteId,
					migrationId: $migration->getId()
				)
			);
		}

		// The audit record of the start. It used to be written by
		// markCompromised at COMPLETION, so a recovery that was started and
		// then aborted left no trace at all (keepiq#870).
		$this->dispatchSuiteAudit(
			actorId: $this->resolveOwnerId(suiteId: $oldSuiteId),
			eventType: AuditEventTypes::SUITE_RECOVERY_STARTED,
			migration: $migration,
		);

		return $migration;
	}//end initiateCompromiseRecovery()

	/**
	 * Complete a migration (with or without errors).
	 *
	 * @param string $migrationId The migration ID
	 * @param bool $hasErrors Whether the migration had errors
	 * @param int|null $acceptUnrecoverable How many records the caller accepts losing access to,
	 *                                      required when any row on the old suite has a recorded
	 *                                      failure. Null means "no loss accepted", which refuses.
	 *
	 * @return array<string,mixed> The terminal migration, dropped-version count and lost secrets
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $hasErrors is outcome DATA forwarded
	 *   from MigrationController::complete(), not a mode switch: the completion path is
	 *   identical either way and the flag only selects which terminal status string is
	 *   written to the row. The false default is the ordinary success call.
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-4
	 */
	public function completeMigration(
		string $migrationId,
		bool $hasErrors = false,
		?int $acceptUnrecoverable = null,
	): array {
		$migration = $this->mapper->findById($migrationId);

		// Idempotent by status. Without this, replaying the endpoint with a
		// retained migration id re-runs the whole destructive cascade:
		// markCompromised overwrites the audit fields, and
		// LinkShareService::deleteMadeBy plus
		// PasskeyService::deleteAllOnRotation delete every link share and
		// passkey created AFTER the rotation finished, with
		// SuiteMigrationCompletedEvent re-dispatched to its listeners. An
		// ordinary client retry of a POST that timed out is enough to trigger
		// it. MigrationController::commitRecord already guards this way.
		if ($migration->getStatus() !== 'in_progress') {
			return $this->notices()->ignoredCompletion(migration: $migration, migrationId: $migrationId);
		}

		// Terminal work, moved here from EncryptionSuiteController::compromiseRecovery.
		// It used to run at the START of recovery, which marked the old suite
		// compromised before anything had been migrated — every read then threw
		// SuiteBlockedException and the browser could not decrypt the very
		// ciphertext it needed to migrate. None of this can safely happen until
		// the migration is over.
		$run = new TerminationRun(
			migration: $migration,
			migrationId: $migrationId,
			ownerId: $this->resolveOwnerId(suiteId: $migration->getOldSuiteId())
		);

		[$droppedVersions, $unrecoverable] = $this->prepareTermination(run: $run, acceptUnrecoverable: $acceptUnrecoverable);

		$this->markTerminal(run: $run, status: $this->completedStatus(hasErrors: $hasErrors, unrecoverable: $unrecoverable));
		$this->retireOldSuite(run: $run);
		$this->notices()->completed(run: $run, hasErrors: $hasErrors);

		return (
			$migration->jsonSerialize() + [
				'droppedVersions' => $droppedVersions,
				'unrecoverable' => $unrecoverable,
			]
		);
	}//end completeMigration()

	/**
	 * The terminal status of a completion: with errors when the caller
	 * reported any or any record loses access.
	 *
	 * @param bool $hasErrors Whether the caller reported errors
	 * @param array<int,array<string,mixed>> $unrecoverable The records that lose access
	 *
	 * @return string
	 */
	private function completedStatus(bool $hasErrors, array $unrecoverable): string {
		if ($hasErrors === true || $unrecoverable !== []) {
			return 'completed_with_errors';
		}

		return 'completed';
	}//end completedStatus()

	/**
	 * Write the migration's terminal status and end time.
	 *
	 * @param TerminationRun $run The migration being terminated
	 * @param string $status The terminal status
	 *
	 * @return void
	 */
	private function markTerminal(TerminationRun $run, string $status): void {
		$run->migration->setStatus($status);

		$run->migration->setCompletedAt(new DateTime());

		$this->mapper->update($run->migration);
	}//end markTerminal()

	/**
	 * Mark the old suite compromised, revoke the key material it could still
	 * open and drop the run's failure accounting.
	 *
	 * @param TerminationRun $run The completed migration
	 *
	 * @return void
	 */
	private function retireOldSuite(TerminationRun $run): void {
		$this->suiteService->markCompromised(
			id: $run->migration->getOldSuiteId(),
			compromisedBy: ($run->ownerId ?? '')
		);

		$this->revokeOwnerKeyMaterial(run: $run);

		// The failure rows are in-flight accounting, not history. Dropping them
		// with the run keeps a later migration for the same owner from
		// inheriting a stale acknowledgement threshold.
		$this->workService->clearFailureAccounting(migration: $run->migration);
	}//end retireOldSuite()

	/**
	 * Abort a compromise-recovery migration, returning the vault to the old suite.
	 *
	 * The abort route the `compromiseRecovery` refusal message already promises.
	 * It is the non-destructive terminal: completion carries the vault FORWARD to
	 * the new suite and marks the old one compromised; abort carries it BACK to
	 * the old suite, which stays `active` and readable.
	 *
	 * Abort is permitted ONLY while no record has been committed to the new
	 * suite. Once a record has moved, the two possible outcomes both lose data —
	 * discarding the successor strands what has moved, keeping it strands what has
	 * not — so the migration stays `in_progress` and the caller is pointed at
	 * resuming. This restriction is also exactly sufficient for the case abort
	 * exists to remedy: producing a valid re-encrypted record requires the
	 * plaintext, hence the master password, so a hostile session that never held
	 * it can never have committed a record and can always be aborted away.
	 *
	 * Idempotent by status, like completeMigration: a retried abort on an already
	 * terminal migration is a no-op, not a second teardown.
	 *
	 * @param string      $migrationId The migration to abort
	 * @param string|null $actorId     Who aborted it, for the audit trail; the owner when null
	 *
	 * @return array<string,mixed> The terminal migration plus an `aborted` flag
	 *
	 * @throws MigrationAbortRefusedException When a record has already been committed
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-migration-can-be-aborted-before-any-record-moves
	 */
	public function abortMigration(string $migrationId, ?string $actorId = null): array {
		$migration = $this->mapper->findById($migrationId);

		if ($migration->getStatus() !== 'in_progress') {
			return $this->notices()->ignoredAbort(migration: $migration, migrationId: $migrationId);
		}

		$run = new TerminationRun(
			migration: $migration,
			migrationId: $migrationId,
			ownerId: $this->resolveOwnerId(suiteId: $migration->getOldSuiteId())
		);

		// The one gate: nothing may have moved to the new suite yet.
		$this->assertNothingCommitted(run: $run);

		$this->restoreOldSuite(run: $run);
		$this->notices()->aborted(run: $run);

		// An abort undoes a containment step, so it must reach the audit trail
		// and the SIEM, not only nextcloud.log (keepiq#859, keepiq#870).
		$this->dispatchSuiteAudit(
			actorId: ($actorId ?? $run->ownerId),
			eventType: AuditEventTypes::SUITE_RECOVERY_ABORTED,
			migration: $migration,
		);

		return (
			$migration->jsonSerialize() + [
				'aborted' => true,
			]
		);
	}//end abortMigration()

	/**
	 * Refuse the abort once any record has been committed to the new suite.
	 *
	 * @param TerminationRun $run The migration being aborted
	 *
	 * @return void
	 *
	 * @throws MigrationAbortRefusedException When a record has already been committed
	 */
	private function assertNothingCommitted(TerminationRun $run): void {
		$committed = 0;
		if ($run->ownerId !== null) {
			$committed = $this->workService->countCommitted(migration: $run->migration, ownerId: $run->ownerId);
		}

		if ($committed > 0) {
			throw (new MigrationAbortRefusedException(
				message: sprintf(
					'%d record(s) have already been re-encrypted to the new suite, so this '
					. 'migration can no longer be aborted without losing data. Resume it to finish, '
					. 'or complete it.',
					$committed
				)
			))->withCommitted($committed);
		}
	}//end assertNothingCommitted()

	/**
	 * Mark the migration aborted, discard the unused successor suite and drop
	 * the run's failure accounting.
	 *
	 * Terminal, but the RESTORATIVE terminal. The old suite is untouched and
	 * stays active; the successor — created empty moments ago and never
	 * written to — is discarded. It is DELETED rather than revoked on
	 * purpose: revoking a user suite runs the lost-identity cascade
	 * (EncryptionSuiteRevokedListener sweeps the owner's incoming
	 * ShareTargets and promotes their delegations), which would destroy real
	 * state over a migration the abort exists to undo.
	 *
	 * @param TerminationRun $run The migration being aborted
	 *
	 * @return void
	 */
	private function restoreOldSuite(TerminationRun $run): void {
		$run->migration->setStatus('aborted');
		$run->migration->setCompletedAt(new DateTime());
		$this->mapper->update($run->migration);

		try {
			$successor = $this->suiteMapper->findById($run->migration->getNewSuiteId());
			$this->suiteMapper->delete($successor);
		} catch (DoesNotExistException) {
			// Already gone — nothing to discard.
			$this->logger->warning(
				'Keepiq: successor suite already absent during abort',
				['migrationId' => $run->migrationId, 'newSuiteId' => $run->migration->getNewSuiteId()]
			);
		}

		$this->workService->clearFailureAccounting(migration: $run->migration);
	}//end restoreOldSuite()

	/**
	 * Run everything that must happen — and must be allowed — before a
	 * migration may be marked terminal.
	 *
	 * Version history is deliberately lossy: only the head plus the N most
	 * recent snapshots are re-encrypted, and the rest are dropped here so the
	 * count is final and can be stated to the user in one number
	 * (secret-version-history spec). The drop runs BEFORE the outstanding-row
	 * check so out-of-window rows the client was never asked to migrate cannot
	 * hold the gate shut.
	 *
	 * Then the gate. Terminating marks the old suite compromised, and a
	 * compromised suite refuses to serve its ciphertext, so every row still
	 * bound to it loses access. Two very different situations look alike from
	 * here and must not be treated alike.
	 *
	 * Rows nobody attempted (no migration_error) mean the migration is simply
	 * unfinished — a closed tab, a crash, a `complete` that was never called.
	 * Finalising would take the whole un-reached remainder of the vault down
	 * with it, so this refuses and the user resumes.
	 *
	 * Rows that were attempted and reported unrecoverable are the other case:
	 * retrying will not help them, and holding the migration open forever would
	 * leave the vault write-locked with no way out. Those may be finalised, but
	 * only against an explicit acknowledgement of how many lose access.
	 *
	 * @param TerminationRun $run The migration being completed and its owner
	 * @param int|null $acceptUnrecoverable The client's acknowledged loss count
	 *
	 * @return array{0:int,1:array<int,array<string,mixed>>} Dropped-version count
	 *                                                       and the rows that lose access
	 *
	 * @throws MigrationIncompleteException When the migration may not terminate
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-a-migration-always-has-a-way-to-terminate
	 */
	private function prepareTermination(TerminationRun $run, ?int $acceptUnrecoverable): array {
		$ownerId = $this->requireResolvedOwner(run: $run);
		$migration = $run->migration;

		$droppedVersions = $this->workService->dropVersionsBeyondWindow(
			migration: $migration,
			ownerId: $ownerId
		);

		$this->assertNothingUnaccountedFor(migration: $migration, ownerId: $ownerId);

		$unrecoverable = $this->workService->listUnrecoverable(migration: $migration);

		$this->assertLossAcknowledged(
			migration: $migration,
			acceptUnrecoverable: $acceptUnrecoverable
		);

		return [$droppedVersions, $unrecoverable];
	}//end prepareTermination()

	/**
	 * The migration's owner, or a refusal when it cannot be resolved.
	 *
	 * Refuse rather than skip. Returning [0, []] here turned every safety gate
	 * off in exactly the state where it is least safe to proceed:
	 * dropVersionsBeyondWindow, assertNothingUnaccountedFor and
	 * assertLossAcknowledged were all bypassed, the migration went to
	 * `completed`, and markCompromised locked a suite that may still have held
	 * every secret. An unresolvable owner means the gate cannot be EVALUATED,
	 * which is not the same as the gate passing. revokeOwnerKeyMaterial already
	 * refuses to guess in this situation; this now matches it.
	 *
	 * @param TerminationRun $run The migration being completed
	 *
	 * @return string The owner's user id
	 *
	 * @throws MigrationIncompleteException When the owner cannot be resolved
	 */
	private function requireResolvedOwner(TerminationRun $run): string {
		if ($run->ownerId !== null) {
			return $run->ownerId;
		}

		$this->logger->error(
			'Keepiq: refusing to terminate a migration whose owner cannot be resolved',
			[
				'migrationId' => $run->migration->getId(),
				'oldSuiteId' => $run->migration->getOldSuiteId(),
			]
		);

		throw new MigrationIncompleteException(
			message: 'The owner of this migration could not be resolved, so it cannot be '
				. 'verified as complete. The old suite has been left active and nothing has '
				. 'been locked. This needs manual review.'
		);
	}//end requireResolvedOwner()

	/**
	 * Revoke the key material the rotated-away suite could still open.
	 *
	 * Owner-scoped, so it cannot run without a resolved owner: targeting the
	 * wrong rows would revoke somebody else's shares. When the owner is
	 * unresolved this shouts and returns rather than guessing — the suite is
	 * already marked compromised by the caller, which is the security-critical
	 * half, and the rest needs manual review.
	 *
	 * @param TerminationRun $run The completed migration and its owner
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-suite-migration
	 */
	private function revokeOwnerKeyMaterial(TerminationRun $run): void {
		$migration = $run->migration;
		$ownerId = $run->ownerId;
		if ($ownerId === null) {
			$this->logger->error(
				'Keepiq: migration completed but owner could not be resolved — '
				. 'link shares and passkeys were NOT revoked and need manual review',
				['migrationId' => $migration->getId(), 'oldSuiteId' => $migration->getOldSuiteId()]
			);
			return;
		}

		$this->revokeKeyMaterialOfOwner(ownerId: $ownerId);
	}//end revokeOwnerKeyMaterial()

	/**
	 * Revoke the link shares and passkeys of an owner whose key pair is dead.
	 *
	 * Shared by the owner's compromise recovery (above) and the administrator's
	 * compromise force-revoke (CompromiseContainmentService), so the two paths
	 * cannot drift apart again: the force-revoke used to skip this step and left
	 * the user's link shares serving after containment (keepiq#858).
	 *
	 * @param string $ownerId The Nextcloud user whose key material is revoked
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
	 */
	public function revokeKeyMaterialOfOwner(string $ownerId): void {
		// Cascade-revoke every link share this user made, also the ones an
		// ownership transfer handed to someone else: each snapshot was taken
		// from a secret the now-compromised key pair decrypted, so any
		// outstanding link must be force-locked out and re-shared under the
		// new suite (implement-link-sharing §5.2). A link handed to this user
		// that someone else made is not theirs to cut.
		$this->linkShareService->deleteMadeBy(userId: $ownerId);

		// A new key pair invalidates every passkey unlock envelope — the wrapped
		// unlock key can never open the new suite (passkey-vault-login §D4).
		$this->passkeyService?->deleteAllOnRotation($ownerId);
	}//end revokeKeyMaterialOfOwner()

	/**
	 * Refuse to terminate while rows remain that nobody has attempted.
	 *
	 * "Unaccounted for" means still on the old suite with no `migration_error`
	 * recorded against the owning secret — nobody has tried to migrate it. That
	 * is an unfinished migration, and finalising it would mark the old suite
	 * compromised and take the entire un-reached remainder of the vault down
	 * with it. The refusal is what pushes the user toward resuming instead.
	 *
	 * Rows that WERE attempted and reported unrecoverable are deliberately not
	 * counted here: keeping the migration open for them would hold the write
	 * lock forever with no way out, which is worse than the loss they represent
	 * and, per the invariant enforced in assertLossAcknowledged, they were
	 * already unreadable before this migration started.
	 *
	 * @param SuiteMigration $migration The migration being completed
	 * @param string $ownerId The migration owner's user id
	 *
	 * @return void
	 *
	 * @throws MigrationIncompleteException When unattempted rows remain
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	private function assertNothingUnaccountedFor(SuiteMigration $migration, string $ownerId): void {
		$outstanding = $this->workService->countOutstanding(migration: $migration, ownerId: $ownerId);
		if ($outstanding['unaccountedTotal'] === 0) {
			return;
		}

		$this->logger->warning(
			'Keepiq: refused to complete a migration with unattempted rows on the old suite',
			[
				'migrationId' => $migration->getId(),
				'oldSuiteId' => $migration->getOldSuiteId(),
				'unaccountedTotal' => $outstanding['unaccountedTotal'],
				'failedTotal' => $outstanding['failedTotal'],
			]
		);

		throw $this->incompleteMigration(outstanding: $outstanding);
	}//end assertNothingUnaccountedFor()

	/**
	 * The refusal for a migration that still has rows nobody attempted,
	 * counting them per kind.
	 *
	 * @param array<string,int> $outstanding The outstanding counts of the old suite
	 *
	 * @return MigrationIncompleteException
	 */
	private function incompleteMigration(array $outstanding): MigrationIncompleteException {
		return new MigrationIncompleteException(
			message: sprintf(
				'Migration is not complete: %d record(s) have not been migrated yet '
				. '(%d secret(s), %d version(s), %d attachment grant(s)). '
				. 'The migration remains in progress and can be resumed with the old master password.',
				$outstanding['unaccountedTotal'],
				$outstanding['unaccountedSecrets'],
				$outstanding['unaccountedVersions'],
				$outstanding['unaccountedGrants']
			)
		);
	}//end incompleteMigration()

	/**
	 * Refuse to lock secrets out of the vault without an explicit acknowledgement.
	 *
	 * Finalising with failures marks the old suite compromised, so every failed
	 * row loses access. That MUST be a decision the user made, never a
	 * side-effect of a client calling `complete`: a run in which every record
	 * failed — a wrong new public key, a broken crypto path — would otherwise
	 * silently lock a user out of their entire vault. The client therefore has
	 * to state how many losses it believes it is accepting, and the number has
	 * to match what the server can see.
	 *
	 * @param SuiteMigration $migration The migration being completed
	 * @param int|null $acceptUnrecoverable The client's acknowledged count
	 *
	 * @return void
	 *
	 * @throws MigrationIncompleteException When the loss is unacknowledged or miscounted
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/secrets/spec.md#requirement-possibly-compromised-flag-lifecycle
	 */
	private function assertLossAcknowledged(
		SuiteMigration $migration,
		?int $acceptUnrecoverable,
	): void {
		// The authoritative count, NOT count($unrecoverable): that list is
		// capped for display, so deriving the threshold from it would both
		// under-report the loss and make the acknowledgement unsatisfiable once
		// the real number exceeded the cap.
		$count = $this->workService->countUnrecoverable(migration: $migration);
		if ($count === 0) {
			return;
		}

		if ($acceptUnrecoverable === $count) {
			$this->logger->warning(
				'Keepiq: finalising a migration with acknowledged unrecoverable secrets',
				[
					'migrationId' => $migration->getId(),
					'oldSuiteId' => $migration->getOldSuiteId(),
					'unrecoverable' => $count,
				]
			);
			return;
		}

		// The number goes back in the response so the client can echo it
		// verbatim instead of counting its own list, which counts a different
		// thing (one entry per failed record per pass, versus distinct records
		// currently failed).
		throw (new MigrationIncompleteException(
			message: sprintf(
				'%d record(s) could not be decrypted with the old key and will lose access when this '
				. 'migration is finalised. Confirm by completing with acceptUnrecoverable=%d. '
				. 'Their stored ciphertext is retained either way.',
				$count,
				$count
			)
		))->withRequiredAcknowledgement($count);
	}//end assertLossAcknowledged()

	/**
	 * The log lines and events that announce how a termination ended.
	 *
	 * @return TerminationNotices
	 */
	private function notices(): TerminationNotices {
		return new TerminationNotices(logger: $this->logger, eventDispatcher: $this->eventDispatcher);
	}//end notices()

	/**
	 * Resolve the owning user id for a suite.
	 *
	 * The terminal steps of a migration are owner-scoped (link-share revocation,
	 * passkey deletion, the audit actor on markCompromised) but a migration row
	 * records only suite ids, so the owner is resolved through the old suite.
	 *
	 * @param string $suiteId The suite id to resolve the owner of.
	 *
	 * @return string|null The owning user id, or null when unresolvable.
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-suite-migration
	 */
	private function resolveOwnerId(string $suiteId): ?string {
		try {
			$ownerId = $this->suiteMapper->findById($suiteId)->getOwnerId();
		} catch (DoesNotExistException) {
			$this->logger->error(
				'Keepiq: cannot resolve migration owner — suite missing',
				['suiteId' => $suiteId]
			);
			return null;
		}

		// EncryptionSuite::$ownerId is a non-nullable string defaulting to '',
		// so an unset owner arrives as the empty string, never as null.
		if ($ownerId === '') {
			return null;
		}

		return $ownerId;
	}//end resolveOwnerId()

	/**
	 * Refuse when the suite is either end of a migration still in progress.
	 *
	 * Revoking the old end blocks the reads the owner's browser needs to
	 * re-encrypt; revoking the new end strands what was already re-encrypted.
	 * Either way the migration and the write lock stay `in_progress` with no
	 * way to finish (keepiq#803). Both revoke paths call this before touching
	 * anything. It is a check, not a lock: a migration started in the moment
	 * between this call and revokeSuite() is not caught.
	 *
	 * @param string $suiteId The suite about to be revoked
	 *
	 * @return void
	 *
	 * @throws SuiteMigrationInProgressException When a migration involving the suite is in progress
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-suite-in-an-in-progress-migration-cannot-be-revoked
	 */
	public function assertNoMigrationInProgress(string $suiteId): void {
		foreach ($this->mapper->findBySuiteId(suiteId: $suiteId) as $migration) {
			if ($migration->getStatus() === 'in_progress') {
				throw new SuiteMigrationInProgressException(
					message: 'This suite is part of a key migration that is still in progress. '
					. 'It can be revoked once that migration is completed or aborted.'
				);
			}
		}

	}//end assertNoMigrationInProgress()

	/**
	 * The suite's in-progress migration, or null. Changes nothing.
	 *
	 * @param string $suiteId Either end of the migration
	 *
	 * @return SuiteMigration|null
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-suite-in-an-in-progress-migration-cannot-be-revoked
	 */
	public function findInProgressForSuite(string $suiteId): ?SuiteMigration {
		foreach ($this->mapper->findBySuiteId(suiteId: $suiteId) as $migration) {
			if ($migration->getStatus() === 'in_progress') {
				return $migration;
			}
		}

		return null;

	}//end findInProgressForSuite()

	/**
	 * End a migration for a compromise force-revoke.
	 *
	 * The owner's abort refuses once anything is committed, and every migration
	 * route is owner-only. So whoever holds the session and the leaked password
	 * could start a recovery, commit one record and walk away, and the admin's
	 * containment would be blocked for good (keepiq#809 review). A compromise
	 * force-revoke therefore ends the migration instead: status `terminated`,
	 * which releases the write lock, plus the same aborted event the owner's
	 * abort dispatches, which unlocks the SecretRequests it locked and leaves
	 * them on the old suite. That suite is revoked by then, so their public
	 * links refuse them (SecretRequestPolicy: reason `unavailable`). The caller revokes BOTH ends first, so a failure
	 * before this point leaves the migration open for a retry to find.
	 *
	 * @param SuiteMigration $migration The in-progress migration
	 * @param string|null    $actorId   The administrator who force-revoked, for the audit trail;
	 *                                  recorded as a system action when null
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-suite-in-an-in-progress-migration-cannot-be-revoked
	 */
	public function terminateForCompromise(SuiteMigration $migration, ?string $actorId = null): void {
		$migration->setStatus('terminated');
		$migration->setCompletedAt(new DateTime());
		$this->mapper->update($migration);
		$this->workService->clearFailureAccounting(migration: $migration);

		$this->eventDispatcher?->dispatchTyped(
			new SuiteMigrationAbortedEvent(
				oldSuiteId: $migration->getOldSuiteId(),
				newSuiteId: $migration->getNewSuiteId(),
				migrationId: $migration->getId(),
			)
		);

		$this->logger->warning(
			'Keepiq: migration terminated by a compromise force-revoke',
			['migrationId' => $migration->getId()]
		);

		// The termination itself is audited (keepiq#870), apart from the two
		// suite revokes the caller already recorded.
		$this->dispatchSuiteAudit(
			actorId: $actorId,
			eventType: AuditEventTypes::SUITE_MIGRATION_TERMINATED,
			migration: $migration,
		);

	}//end terminateForCompromise()

	/**
	 * Record a migration-lifecycle audit event against the old suite.
	 *
	 * The object is the old suite, the suite the vault was on when the
	 * migration began, so every lifecycle event of one recovery lands on the
	 * same object in the trail. Only ids are recorded, never key material.
	 *
	 * @param string|null    $actorId   The acting user; a system event when null
	 * @param string         $eventType One of the AuditEventTypes SUITE_* constants
	 * @param SuiteMigration $migration The migration
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-migration-can-be-aborted-before-any-record-moves
	 */
	private function dispatchSuiteAudit(?string $actorId, string $eventType, SuiteMigration $migration): void {
		$metadata = [
			'migrationId' => $migration->getId(),
			'oldSuiteId' => $migration->getOldSuiteId(),
			'newSuiteId' => $migration->getNewSuiteId(),
		];

		// Built directly rather than through AuditEventFactory: the constructor
		// already takes nine collaborators, and a tenth crosses PHPMD ExcessiveParameterList.
		$actorType = AuditEvent::ACTOR_USER;
		if ($actorId === null || $actorId === '') {
			$actorType = AuditEvent::ACTOR_SYSTEM;
			$actorId = null;
		}

		$this->eventDispatcher?->dispatchTyped(
			new AuditEvent(
				actorType: $actorType,
				actorId: $actorId,
				eventType: $eventType,
				objectType: 'suite',
				objectId: $migration->getOldSuiteId(),
				metadata: $metadata,
			)
		);
	}//end dispatchSuiteAudit()

	/**
	 * Get in-progress migration for a given owner (via their old suite).
	 *
	 * @param string $ownerType The owner type
	 * @param string $ownerId The owner ID
	 *
	 * @return SuiteMigration
	 *
	 * @throws DoesNotExistException if no in-progress migration exists
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-4
	 */
	public function getInProgressMigration(string $ownerType, string $ownerId): SuiteMigration {
		$suites = $this->suiteMapper->findByOwner($ownerType, $ownerId);

		foreach ($suites as $suite) {
			if ($this->mapper->hasInProgress($suite->getId()) === true) {
				return $this->mapper->findInProgressByOldSuiteId($suite->getId());
			}
		}

		throw new DoesNotExistException('No in-progress migration found');
	}//end getInProgressMigration()

	/**
	 * Fetch a migration by its ID.
	 *
	 * @param string $migrationId The migration ID
	 *
	 * @return SuiteMigration
	 *
	 * @throws DoesNotExistException if no migration with that ID exists
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-4
	 */
	public function getMigration(string $migrationId): SuiteMigration {
		return $this->mapper->findById($migrationId);
	}//end getMigration()

	/**
	 * Check if an owner is write-locked due to an active migration.
	 *
	 * @param string $ownerType The owner type
	 * @param string $ownerId The owner ID
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-4
	 */
	public function isWriteLocked(string $ownerType, string $ownerId): bool {
		// Delegated so there is one implementation. Services that only need to
		// ASK about the lock depend on WriteLockService directly, because
		// depending on this class would close a cycle through LinkShareService.
		return $this->writeLockService->isWriteLocked(ownerType: $ownerType, ownerId: $ownerId);
	}//end isWriteLocked()
}//end class
