<?php

/**
 * Keepiq AdminSuiteRevocationService
 *
 * An administrator's force-revoke of a suite (ADR-005): the plain revoke and
 * the compromise revoke with its containment. Moved out of
 * EncryptionSuiteController so the controller keeps only the request checks
 * and the refusal handling (keepiq#1189).
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\Contracts\AdminSuiteRevocationServiceInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Force-revoke a suite as an administrator.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Revocation, migration end
 *   and containment are one admin action; the revoke terms travel as
 *   SuiteRevocation and CompromiseMigrationEnd value objects.
 *
 * @spec openspec/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
 */
class AdminSuiteRevocationService implements AdminSuiteRevocationServiceInterface {

	/**
	 * Constructor.
	 *
	 * @param EncryptionSuiteService               $suiteService     Revokes suites and audits the containment
	 * @param MigrationService                     $migrationService Finds and ends the suite's migration
	 * @param EmergencyEnvelopeInvalidationService $emergencyService Counts the emergency contacts a revoke destroys
	 * @param CompromiseContainmentService         $containment      Collects and contains the blast radius
	 * @param AuditEntryMapper                     $auditEntries     Tells whether a containment already completed
	 * @param LoggerInterface                      $logger           The logger
	 *
	 * @return void
	 */
	public function __construct(
		private EncryptionSuiteService $suiteService,
		private MigrationService $migrationService,
		private EmergencyEnvelopeInvalidationService $emergencyService,
		private CompromiseContainmentService $containment,
		private AuditEntryMapper $auditEntries,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Force-revoke a suite that is not compromised.
	 *
	 * @param string $suiteId  The suite to revoke
	 * @param string $reason   The administrator's reason
	 * @param string $adminUid The acting administrator
	 *
	 * @return array<string,mixed> The response body
	 *
	 * @throws \OCA\Keepiq\Exception\SuiteMigrationInProgressException When the suite is in an in-progress migration
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
	 */
	public function revoke(string $suiteId, string $reason, string $adminUid): array {
		// Not while the suite is part of an in-progress migration: revoking
		// either end strands it (keepiq#803). Checked before anything else.
		// A COMPROMISE force-revoke is the exception: there the migration is
		// ended instead, or whoever is being contained could block the
		// containment for good by leaving a migration open.
		$this->migrationService->assertNoMigrationInProgress(suiteId: $suiteId);

		// Read BEFORE revokeSuite(): the EncryptionSuiteRevokedEvent cascade
		// clears the grantor's emergency envelopes, so the usable count is
		// non-zero here only while the contacts still exist.
		$emergencyCount = $this->emergencyService->countUsableForGrantorSuite($suiteId);

		$suite = $this->suiteService->revokeSuite(
			id: $suiteId,
			revocation: new SuiteRevocation(reason: $reason, revokedBy: $adminUid, contactsDestroyed: $emergencyCount)
		);
		$this->containment->notifyEmergencyAccessCleared(suite: $suite, count: $emergencyCount);

		$data = $suite->jsonSerialize();
		$data['emergencyContactsDestroyed'] = $emergencyCount;
		$data['warning'] = 'The revoked user may still know these secrets; consider rotating them.';
		return $data;
	}//end revoke()

	/**
	 * Force-revoke a suite as compromised, and contain what its key reached.
	 *
	 * The blast radius is collected from BOTH ends of an open migration before
	 * either is revoked, because each revoke's cascade deletes the ShareTargets
	 * the lookup reads (keepiq#864). Containment then stamps and warns, revokes
	 * the user's link shares and passkeys (LinkShareService::deleteMadeBy via
	 * MigrationService, keepiq#858) and ends their sessions (keepiq#860). Its
	 * failures are counted and returned as `cascadeIncomplete`, so the
	 * administrator is not told containment ran when part of it did not
	 * (keepiq#863), and audited as `suite.compromise_contained` (keepiq#1189).
	 *
	 * Once the named suite is revoked, a failure to revoke the other end or to
	 * end the migration does not stop its containment: it is counted as a
	 * failed step and returned as `error: migration_end_failed`, not as a
	 * refused revoke. The migration stays open, so a retry finds it. The retry
	 * only finishes the migration when the audit trail shows the containment
	 * completed; otherwise it runs everything again (keepiq#1189).
	 *
	 * @param string $suiteId  The suite to revoke
	 * @param string $reason   The administrator's reason
	 * @param string $adminUid The acting administrator
	 *
	 * @return array<string,mixed> The response body
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
	 */
	public function revokeAsCompromise(string $suiteId, string $reason, string $adminUid): array {
		$migration = $this->migrationService->findInProgressForSuite(suiteId: $suiteId);
		$otherId = $this->otherEnd(migration: $migration, suiteId: $suiteId);

		// A retry after a failed migration end only finishes the migration,
		// so nobody is warned twice, but ONLY when the audit trail shows a
		// complete containment of this suite since the migration started. The
		// suite's status alone proves nothing: an attempt can stop between
		// the revoke and the containment (keepiq#1189). Without that record
		// everything runs again, the revoke included, because a revoke can
		// also stop between its status update and its cascade.
		$named = $this->alreadyContained(suiteId: $suiteId, migration: $migration);
		$end = $this->compromiseEnd(migration: $migration, request: [$otherId, $reason, $adminUid]);
		if ($named !== null && $end !== null) {
			return $this->finishMigrationForCompromise(suite: $named, end: $end);
		}

		$radius = $this->containment->collect(suiteIds: array_values(array_filter([$suiteId, $otherId])));

		// Read BEFORE revokeSuite(): the revoke cascade clears the envelopes.
		$emergencyCount = $this->emergencyService->countUsableForGrantorSuite($suiteId);
		$suite = $this->suiteService->revokeSuite(
			id: $suiteId,
			revocation: (new SuiteRevocation(reason: $reason, revokedBy: $adminUid, contactsDestroyed: $emergencyCount))->asCompromise()
		);

		$data = $suite->jsonSerialize();
		$data['emergencyContactsDestroyed'] = $emergencyCount;

		// The named suite is revoked from here on, so a failure to end the
		// migration must not stop its containment. A retry collects after the
		// revoke and would no longer find what this radius holds (keepiq#864).
		$ended = $this->endMigrationAfterRevoke(end: $end);
		$migrationEndFailed = $end !== null && $ended === null;
		$cleared = $emergencyCount + ($ended['alsoRevokedEmergencyContactsDestroyed'] ?? 0);
		$data += $ended ?? [];

		$this->containment->notifyEmergencyAccessCleared(suite: $suite, count: $cleared);

		$tally = $this->containment->contain(radius: $radius, suite: $suite, revokedBy: $adminUid);
		if ($migrationEndFailed === true) {
			$tally['failed']++;
		}

		$this->suiteService->recordContainment(
			suiteId: $suiteId,
			actorId: $adminUid,
			tally: $tally,
			migrationEndFailed: $migrationEndFailed
		);

		return $data + $this->cascadeBody(tally: $tally, migrationEndFailed: $migrationEndFailed);
	}//end revokeAsCompromise()

	/**
	 * Ends the migration after the named suite was revoked; null without a migration end or when ending it failed.
	 *
	 * @param CompromiseMigrationEnd|null $end The migration end, when there is one
	 *
	 * @return array{terminatedMigration: string, alsoRevokedSuite: string, alsoRevokedEmergencyContactsDestroyed: int}|null
	 */
	private function endMigrationAfterRevoke(?CompromiseMigrationEnd $end): ?array {
		if ($end === null) {
			return null;
		}

		return $this->tryEndMigrationForCompromise(end: $end);
	}//end endMigrationAfterRevoke()

	/**
	 * The migration end of a compromise revoke, when there is one to end.
	 *
	 * @param SuiteMigration|null $migration The in-progress migration
	 * @param array{0: string|null, 1: string, 2: string} $request Its other end, the reason and the administrator
	 *
	 * @return CompromiseMigrationEnd|null Null without a migration or another end
	 */
	private function compromiseEnd(?SuiteMigration $migration, array $request): ?CompromiseMigrationEnd {
		if ($migration === null || $request[0] === null) {
			return null;
		}

		return new CompromiseMigrationEnd(migration: $migration, otherId: $request[0], reason: $request[1], adminUid: $request[2]);
	}//end compromiseEnd()

	/**
	 * The containment tally as response fields, with the migration-end warning.
	 *
	 * @param array{failed: int} $tally              The containment tally
	 * @param bool               $migrationEndFailed Whether ending the migration failed
	 *
	 * @return array<string,mixed>
	 */
	private function cascadeBody(array $tally, bool $migrationEndFailed): array {
		$body = ['cascade' => $tally, 'cascadeIncomplete' => $tally['failed'] > 0];
		if ($migrationEndFailed === true) {
			$body += self::migrationEndFailedBody(containmentFailures: $tally['failed'] - 1);
		}

		return $body;
	}//end cascadeBody()

	/**
	 * The named suite, when it is revoked mid-migration and the audit trail
	 * shows its containment completed since the migration started.
	 *
	 * Every doubt answers null, so the containment runs again: no record (the
	 * attempt stopped before it, or the audit write failed, which is
	 * fail-soft), a record with failed containment steps, or a lookup error.
	 *
	 * @param string              $suiteId   The named suite
	 * @param SuiteMigration|null $migration Its in-progress migration
	 *
	 * @return EncryptionSuite|null
	 */
	private function alreadyContained(string $suiteId, ?SuiteMigration $migration): ?EncryptionSuite {
		// Without a start the lookup would match a containment from any
		// earlier migration: the column is NOT NULL, but the skip must not
		// rest on that.
		$found = $this->containmentRecordOrNull(suiteId: $suiteId, migration: $this->startedMigration(migration: $migration));
		if ($found === null || $this->isCompleteContainment(entry: $found[1]) === false) {
			return null;
		}

		return $found[0];
	}//end alreadyContained()

	/**
	 * The containment record for the suite, or null when the lookup fails (so the containment runs again).
	 *
	 * @param string         $suiteId   The named suite
	 * @param SuiteMigration|null $migration Its in-progress migration, null when there is none
	 *
	 * @return array{0: EncryptionSuite, 1: AuditEntry|null}|null
	 */
	private function containmentRecordOrNull(string $suiteId, ?SuiteMigration $migration): ?array {
		if ($migration === null) {
			return null;
		}

		try {
			return $this->containmentRecord(suiteId: $suiteId, migration: $migration);
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Keepiq: could not tell whether suite ' . $suiteId . ' was contained; containing it again: ' . $exception->getMessage(),
				['app' => 'keepiq']
			);
			return null;
		}
	}//end containmentRecordOrNull()

	/**
	 * The migration when it has a start time, else null.
	 *
	 * @param SuiteMigration|null $migration Its in-progress migration
	 *
	 * @return SuiteMigration|null
	 */
	private function startedMigration(?SuiteMigration $migration): ?SuiteMigration {
		if ($migration?->getStartedAt() === null) {
			return null;
		}

		return $migration;
	}//end startedMigration()

	/**
	 * The named suite and, when it is revoked, its containment record since the migration started.
	 *
	 * @param string         $suiteId   The named suite
	 * @param SuiteMigration $migration Its in-progress migration, with a start
	 *
	 * @return array{0: EncryptionSuite, 1: AuditEntry|null}
	 */
	private function containmentRecord(string $suiteId, SuiteMigration $migration): array {
		$named = $this->suiteService->getSuite($suiteId);
		$entry = null;
		if ($named->getStatus() === 'revoked') {
			$entry = $this->containmentEntry(suiteId: $suiteId, migration: $migration);
		}

		return [$named, $entry];
	}//end containmentRecord()

	/**
	 * Whether there is a containment record and it shows every step done.
	 *
	 * @param AuditEntry|null $entry The containment record, if any
	 *
	 * @return bool
	 */
	private function isCompleteContainment(?AuditEntry $entry): bool {
		return $entry !== null && $this->containmentComplete(entry: $entry) === true;
	}//end isCompleteContainment()

	/**
	 * The latest containment record of a suite since its migration started.
	 *
	 * @param string         $suiteId   The named suite
	 * @param SuiteMigration $migration Its in-progress migration, with a start
	 *
	 * @return AuditEntry|null
	 */
	private function containmentEntry(string $suiteId, SuiteMigration $migration): ?AuditEntry {
		$entries = $this->auditEntries->findFiltered(
			filters: [
				'eventType' => AuditEventTypes::SUITE_COMPROMISE_CONTAINED,
				'objectType' => 'suite',
				'objectId' => $suiteId,
				'from' => $migration->getStartedAt(),
			],
			limit: 1
		);
		return $entries[0] ?? null;
	}//end containmentEntry()

	/**
	 * Whether a containment record shows every containment step done.
	 *
	 * A record without a failure count proves nothing. `failed` also counts
	 * the failed migration end, which the retry redoes.
	 *
	 * @param AuditEntry $entry The containment record
	 *
	 * @return bool
	 */
	private function containmentComplete(AuditEntry $entry): bool {
		$metadata = $entry->getMetadataArray();
		if (is_int($metadata['failed'] ?? null) === false) {
			return false;
		}

		return $metadata['failed'] - (int)(($metadata['migrationEndFailed'] ?? false) === true) === 0;
	}//end containmentComplete()

	/**
	 * Finish the migration a compromise force-revoke left open.
	 *
	 * The named suite was revoked and its containment ran on the earlier
	 * attempt, so only the other end and the migration are left.
	 *
	 * @param EncryptionSuite        $suite The named suite, already revoked
	 * @param CompromiseMigrationEnd $end   The migration still in progress, its other end, the reason and the administrator
	 *
	 * @return array<string,mixed> The response body
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
	 */
	private function finishMigrationForCompromise(EncryptionSuite $suite, CompromiseMigrationEnd $end): array {
		$data = $suite->jsonSerialize();
		$data['emergencyContactsDestroyed'] = 0;
		$data['containmentAlreadyRan'] = true;

		$ended = $this->tryEndMigrationForCompromise(end: $end);
		if ($ended === null) {
			// No containment ran, so no containment event: record the failed
			// attempt itself, or the trail shows nothing while the other end
			// stays live.
			$this->suiteService->recordRevokeRefused(
				suiteId: (string)$suite->getId(),
				actorId: $end->adminUid,
				reasonCode: self::MIGRATION_END_FAILED,
				markCompromised: true
			);
			return $data + self::migrationEndFailedBody(containmentFailures: 0);
		}

		$this->containment->notifyEmergencyAccessCleared(
			suite: $suite,
			count: $ended['alsoRevokedEmergencyContactsDestroyed']
		);

		return $data + $ended;
	}//end finishMigrationForCompromise()

	/**
	 * End the migration, or log why it could not be ended.
	 *
	 * @param CompromiseMigrationEnd $end The in-progress migration, its other end, the reason and the administrator
	 *
	 * @return array{terminatedMigration: string, alsoRevokedSuite: string, alsoRevokedEmergencyContactsDestroyed: int}|null Null when it failed
	 */
	private function tryEndMigrationForCompromise(CompromiseMigrationEnd $end): ?array {
		try {
			return $this->endMigrationForCompromise(end: $end);
		} catch (Throwable $exception) {
			$this->logger->error(
				'Keepiq: could not end migration ' . $end->migration->getId() . ' of a compromise force-revoke: ' . $exception->getMessage(),
				['app' => 'keepiq', 'exception' => $exception]
			);
			return null;
		}
	}//end tryEndMigrationForCompromise()

	/**
	 * The response fields of a compromise force-revoke whose migration end failed.
	 *
	 * @param int $containmentFailures Failed containment steps, not counting the migration end
	 *
	 * @return array{error: string, message: string}
	 */
	private static function migrationEndFailedBody(int $containmentFailures): array {
		$message = 'The suite is revoked and contained, but ending its key migration failed. Force-revoke it again to finish.';
		if ($containmentFailures > 0) {
			$message = 'The suite is revoked, but part of its containment and ending its key migration failed. Force-revoke it again to retry both.';
		}

		return [
			'error' => self::MIGRATION_END_FAILED,
			'message' => $message,
		];
	}//end migrationEndFailedBody()

	/**
	 * Revoke the other end of the suite's in-progress migration, then end it.
	 *
	 * Part of a compromise force-revoke. The other end is revoked as
	 * compromised too: during a compromise either end may be the one the
	 * attacker controls (keepiq#809 review). The migration is terminated LAST,
	 * so if revoking the other end fails, a retry of the force-revoke still
	 * finds the open migration and finishes the job.
	 *
	 * @param CompromiseMigrationEnd $end The in-progress migration, its other end, the admin's reason (reused for the other end) and the administrator
	 *
	 * @return array{terminatedMigration: string, alsoRevokedSuite: string, alsoRevokedEmergencyContactsDestroyed: int}
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-suite-in-an-in-progress-migration-cannot-be-revoked
	 */
	private function endMigrationForCompromise(CompromiseMigrationEnd $end): array {
		[$migration, $otherId, $reason, $adminUid] = [$end->migration, $end->otherId, $end->reason, $end->adminUid];
		$otherCount = $this->emergencyService->countUsableForGrantorSuite($otherId);
		$this->suiteService->revokeSuite(
			id: $otherId,
			revocation: (new SuiteRevocation(reason: $reason, revokedBy: $adminUid, contactsDestroyed: $otherCount))->asCompromise()
		);

		$this->migrationService->terminateForCompromise(migration: $migration, actorId: $adminUid);

		return [
			'terminatedMigration' => (string)$migration->getId(),
			'alsoRevokedSuite' => $otherId,
			'alsoRevokedEmergencyContactsDestroyed' => $otherCount,
		];

	}//end endMigrationForCompromise()

	/**
	 * The end of the suite's migration the administrator did not name.
	 *
	 * @param SuiteMigration|null $migration The suite's in-progress migration
	 * @param string              $suiteId   The named suite
	 *
	 * @return string|null Null without a migration
	 */
	private function otherEnd(?SuiteMigration $migration, string $suiteId): ?string {
		if ($migration === null) {
			return null;
		}

		if ($migration->getOldSuiteId() === $suiteId) {
			return $migration->getNewSuiteId();
		}

		return $migration->getOldSuiteId();
	}//end otherEnd()
}//end class
