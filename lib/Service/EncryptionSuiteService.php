<?php

/**
 * Keepiq Encryption Suite Service
 *
 * Business logic for EncryptionSuite lifecycle: create, revoke, reinstate.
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
use InvalidArgumentException;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\EncryptionSuiteRevokedEvent;
use OCA\Keepiq\Exception\ReinstateRefusedException;
use OCA\Keepiq\Kernel\Contracts\EncryptionSuiteServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * Business logic for the EncryptionSuite lifecycle AFTER provisioning:
 * revoke, reinstate, compromise and lookups. Minting a suite and its
 * CA certificate is EncryptionSuiteProvisioningService's job; the two
 * creation entry points stay here as thin forwards so callers keep one
 * suite-shaped service.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) 12 on development, and the
 *   reinstate guard (keepiq#865: a suite revoked as compromised cannot come
 *   back) is the 13th. It belongs in reinstateSuite(), the one path every
 *   reinstate takes; checking it in a caller would leave the service open.
 *   The guard's own audit-trail reads already live in SuiteReinstateGuard.
 */
class EncryptionSuiteService implements EncryptionSuiteServiceInterface {
	/**
	 * Constructor for EncryptionSuiteService.
	 *
	 * @param EncryptionSuiteMapper $mapper The encryption suite mapper
	 * @param EncryptionSuiteProvisioningService $provisioning The suite/certificate minter
	 * @param LoggerInterface $logger The logger interface
	 * @param IEventDispatcher|null $eventDispatcher The event dispatcher
	 * @param AuditEventFactory $auditEvents The audit-event factory
	 * @param SuiteReinstateGuard|null $reinstateGuard Decides whether a revoked suite may come back
	 *
	 * @return void
	 */
	public function __construct(
		private EncryptionSuiteMapper $mapper,
		private EncryptionSuiteProvisioningService $provisioning,
		private LoggerInterface $logger,
		private ?IEventDispatcher $eventDispatcher = null,
		private AuditEventFactory $auditEvents = new AuditEventFactory(),
		private ?SuiteReinstateGuard $reinstateGuard = null,
	) {
	}//end __construct()

	/**
	 * Create an EncryptionSuite for a user or application.
	 *
	 * @param string $ownerType 'user' or 'application'
	 * @param string $ownerId Nextcloud user ID or Application ID
	 * @param string $publicKeyPem PEM-encoded public key
	 * @param string $encryptedPrivateKey Base64-encoded AES-GCM envelope of the private key
	 * @return EncryptionSuite
	 *
	 * Refuses when the owner already has an active suite — see the provisioning
	 * service, which throws. A compromise recovery uses createSuccessorSuite().
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-plain-create-refuses-to-mint-a-second-active-suite
	 */
	public function createSuite(
		string $ownerType,
		string $ownerId,
		string $publicKeyPem,
		string $encryptedPrivateKey,
	): EncryptionSuite {
		return $this->provisioning->createSuite(
			ownerType: $ownerType,
			ownerId: $ownerId,
			publicKeyPem: $publicKeyPem,
			encryptedPrivateKey: $encryptedPrivateKey,
		);
	}//end createSuite()

	/**
	 * Create a successor suite for a compromise recovery.
	 *
	 * The one flow allowed a second active suite: the old one stays active and
	 * readable so the browser can decrypt what it is migrating, while the successor
	 * takes new writes.
	 *
	 * @param string $ownerType 'user' or 'application'
	 * @param string $ownerId Nextcloud user ID or Application ID
	 * @param string $publicKeyPem PEM-encoded public key
	 * @param string $encryptedPrivateKey Base64-encoded AES-GCM envelope of the private key
	 *
	 * @return EncryptionSuite
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-plain-create-refuses-to-mint-a-second-active-suite
	 */
	public function createSuccessorSuite(
		string $ownerType,
		string $ownerId,
		string $publicKeyPem,
		string $encryptedPrivateKey,
	): EncryptionSuite {
		return $this->provisioning->createSuccessorSuite(
			ownerType: $ownerType,
			ownerId: $ownerId,
			publicKeyPem: $publicKeyPem,
			encryptedPrivateKey: $encryptedPrivateKey,
		);
	}//end createSuccessorSuite()

	/**
	 * Provision an EncryptionSuite for a registered application.
	 *
	 * The application supplies its public key via a PKCS#10 CSR; the
	 * private key never leaves the application's possession, so the
	 * stored `private_key` blob is intentionally empty (applications
	 * decrypt server-issued ciphertext with their own private key).
	 *
	 * The CSR is parsed via OpenSSL, the public key extracted as PEM,
	 * and the public key is then signed by the active CA intermediate
	 * via `createSuite()`. The resulting suite is keyed to
	 * `owner_type=application` / `owner_id=$applicationId`.
	 *
	 * @param string $applicationId The Application ID
	 * @param string $csrPem The PEM-encoded PKCS#10 CSR
	 *
	 * @return EncryptionSuite
	 *
	 * @throws \RuntimeException When the CSR's public key cannot be extracted.
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-9.1
	 */
	public function provisionForApplication(string $applicationId, string $csrPem): EncryptionSuite {
		return $this->provisioning->provisionForApplication(applicationId: $applicationId, csrPem: $csrPem);
	}//end provisionForApplication()

	/**
	 * Revoke an EncryptionSuite.
	 *
	 * @param string $id The suite ID
	 * @param SuiteRevocation $revocation The reason, the revoking user, the emergency contacts
	 *   it clears (audit only) and whether it is an administrator's compromise revoke (ADR-005)
	 *
	 * @return EncryptionSuite
	 *
	 * @throws DoesNotExistException
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
	 */
	public function revokeSuite(string $id, SuiteRevocation $revocation): EncryptionSuite {
		$suite = $this->mapper->findById($id);

		if ($suite->getStatus() === 'compromised') {
			throw new InvalidArgumentException('Cannot revoke a compromised suite — it has already been replaced');
		}

		$this->markRevoked(suite: $suite, revocation: $revocation);

		$this->mapper->update($suite);

		$this->logger->info("Keepiq: EncryptionSuite {$id} revoked by {$revocation->revokedBy}: {$revocation->reason}");

		$this->dispatchRevoked(suite: $suite, revocation: $revocation);
		$this->auditRevoked(suite: $suite, revocation: $revocation);

		return $suite;
	}//end revokeSuite()

	/**
	 * Stamp the suite as revoked, with when, why and by whom.
	 *
	 * @param EncryptionSuite $suite      The suite to stamp
	 * @param SuiteRevocation $revocation The reason and the revoking user
	 *
	 * @return void
	 */
	private function markRevoked(EncryptionSuite $suite, SuiteRevocation $revocation): void {
		$suite->setStatus('revoked');
		$suite->setRevokedAt(new DateTime());
		$suite->setRevokedReason($revocation->reason);
		$suite->setRevokedBy($revocation->revokedBy);
	}//end markRevoked()

	/**
	 * Dispatch the revocation event, so EncryptionSuiteRevokedListener can
	 * cascade share-target cleanup and promote temporary delegations to
	 * permanent (implement-user-sharing §10.3). The compromise flag is
	 * carried on the event for its listeners; the compromise cascade itself
	 * runs from CompromiseContainmentService, called by the administrator's
	 * force-revoke (keepiq#863). It stays false on the owner path, which
	 * never revokes asCompromise().
	 *
	 * @param EncryptionSuite $suite The suite as revoked
	 * @param SuiteRevocation $revocation The revocation
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
	 */
	private function dispatchRevoked(EncryptionSuite $suite, SuiteRevocation $revocation): void {
		$this->eventDispatcher?->dispatchTyped(
			new EncryptionSuiteRevokedEvent(
				suiteId: $suite->getId(),
				ownerType: $suite->getOwnerType(),
				ownerId: $suite->getOwnerId(),
				revokedBy: $revocation->revokedBy,
				compromised: $revocation->isCompromise(),
			)
		);
	}//end dispatchRevoked()

	/**
	 * Record the revocation in the audit trail.
	 *
	 * @param EncryptionSuite $suite The suite as revoked
	 * @param SuiteRevocation $revocation The revocation
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
	 */
	private function auditRevoked(EncryptionSuite $suite, SuiteRevocation $revocation): void {
		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $revocation->revokedBy,
				eventType: AuditEventTypes::SUITE_REVOKED,
				objectType: 'suite',
				objectId: $suite->getId(),
				metadata: [
					'reason' => $revocation->reason,
					'markCompromised' => $revocation->isCompromise(),
					'emergencyContactsDestroyed' => $revocation->contactsDestroyed,
				],
			)
		);
	}//end auditRevoked()

	/**
	 * Record a refused revocation in the audit trail (keepiq#870).
	 *
	 * Successful revokes were audited and refusals only reached the HTTP
	 * response, so an attack on the containment path was invisible to the
	 * SIEM. The reason code is a fixed machine token chosen by the caller
	 * (`migration_in_progress`, `invalid_argument`, `forbidden`,
	 * `empty_reason`, `migration_end_failed`), never an exception message, so nothing a request
	 * supplied ends up in the trail.
	 *
	 * @param string $suiteId         The suite the revoke targeted
	 * @param string $actorId         Who asked for the revoke
	 * @param string $reasonCode      Why it was refused, as a fixed token
	 * @param bool   $markCompromised Whether a compromise revoke was asked for
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $markCompromised is recorded
	 *   data about the refused request, not a mode switch for this method.
	 *
	 * @spec openspec/changes/admin-suite-revocation/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
	 */
	public function recordRevokeRefused(
		string $suiteId,
		string $actorId,
		string $reasonCode,
		bool $markCompromised = false,
	): void {
		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $actorId,
				eventType: AuditEventTypes::SUITE_REVOKE_REFUSED,
				objectType: 'suite',
				objectId: $suiteId,
				metadata: [
					'reasonCode' => $reasonCode,
					'markCompromised' => $markCompromised,
				],
			)
		);
	}//end recordRevokeRefused()

	/**
	 * Audit the containment of a compromise force-revoke.
	 *
	 * The tally reached only the HTTP response, so an incomplete containment
	 * (owners or recipients not warned, the account not contained) left no
	 * trace for the SIEM (keepiq#1189). Only the counts are recorded.
	 *
	 * `migrationEndFailed` says the response is unfinished: the other end of
	 * the suite's migration is still live and the migration still open. That
	 * failure is also counted in `failed`.
	 *
	 * @param string             $suiteId            The suite revoked as compromised
	 * @param string             $actorId            The acting administrator
	 * @param array<string, int> $tally              The containment tally: stamped, notified, failed
	 * @param bool               $migrationEndFailed Whether ending the suite's migration failed
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $migrationEndFailed is
	 *   recorded data about the containment, not a mode switch for this method.
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
	 */
	public function recordContainment(
		string $suiteId,
		string $actorId,
		array $tally,
		bool $migrationEndFailed = false,
	): void {
		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $actorId,
				eventType: AuditEventTypes::SUITE_COMPROMISE_CONTAINED,
				objectType: 'suite',
				objectId: $suiteId,
				metadata: [
					'stamped' => $tally['stamped'],
					'notified' => $tally['notified'],
					'failed' => $tally['failed'],
					'incomplete' => $tally['failed'] > 0,
					'migrationEndFailed' => $migrationEndFailed,
				],
			)
		);
	}//end recordContainment()

	/**
	 * Reinstate a revoked EncryptionSuite. Re-signs the public key with the active intermediate.
	 *
	 * Refused for a suite revoked as compromised: reinstating it re-opens every
	 * secret under a key the administrator declared to be in an attacker's
	 * hands. ADR-005 keeps that decision off the suite row, so it is read from
	 * the suite's last SUITE_REVOKED audit entry; when no such entry can be
	 * found the reinstate is refused too, because the revocation cannot be
	 * shown to be a harmless one. Also refused when the owner already has
	 * another active suite, which would leave them with two (keepiq#865).
	 *
	 * @param string $id The suite ID
	 * @param string $reinstatedBy The user who reinstated the suite
	 *
	 * @return EncryptionSuite
	 *
	 * @throws DoesNotExistException
	 * @throws ReinstateRefusedException From SuiteReinstateGuard::assertReinstatable()
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-suite-revoked-as-compromised-cannot-be-reinstated
	 */
	public function reinstateSuite(string $id, string $reinstatedBy): EncryptionSuite {
		$suite = $this->mapper->findById($id);

		if ($suite->getStatus() !== 'revoked') {
			throw new InvalidArgumentException(
				'Only revoked suites can be reinstated (current status: ' . $suite->getStatus() . ')'
			);
		}

		// Without an injected guard there is no audit trail to read, so the
		// default guard refuses every reinstate (fail closed).
		($this->reinstateGuard ?? new SuiteReinstateGuard(mapper: $this->mapper))->assertReinstatable(suite: $suite);

		// Re-sign the existing public key with the active intermediate.
		$newCertificate = $this->provisioning->reissueCertificateForSuite(suite: $suite);

		$suite->setCertificate($newCertificate);
		$suite->setStatus('active');
		$suite->setReinstatedAt(new DateTime());
		$suite->setReinstatedBy($reinstatedBy);

		$this->mapper->update($suite);

		$this->logger->info("Keepiq: EncryptionSuite {$id} reinstated by {$reinstatedBy}");

		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $reinstatedBy,
				eventType: AuditEventTypes::SUITE_REINSTATED,
				objectType: 'suite',
				objectId: $id,
			)
		);

		return $suite;
	}//end reinstateSuite()

	/**
	 * Mark an EncryptionSuite as compromised. Called immediately when
	 * compromise recovery is initiated — before migration begins.
	 *
	 * @param string $id The suite ID
	 * @param string $compromisedBy The user who reported the compromise
	 *
	 * @return EncryptionSuite
	 *
	 * @throws DoesNotExistException
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 */
	public function markCompromised(string $id, string $compromisedBy): EncryptionSuite {
		$suite = $this->mapper->findById($id);

		$suite->setStatus('compromised');
		$suite->setRevokedAt(new DateTime());
		$suite->setRevokedReason('Master password compromised');
		$suite->setRevokedBy($compromisedBy);

		$this->mapper->update($suite);

		$this->logger->warning("Keepiq: EncryptionSuite {$id} marked compromised by {$compromisedBy}");

		// COMPLETED, not STARTED: markCompromised runs only when a recovery
		// finishes (MigrationService::completeMigration). It used to record
		// recovery_started here, so the trail showed a start at every
		// completion and never a completion (keepiq#870). The start is now
		// recorded by MigrationService::initiateCompromiseRecovery.
		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $compromisedBy,
				eventType: AuditEventTypes::SUITE_RECOVERY_COMPLETED,
				objectType: 'suite',
				objectId: $id,
			)
		);

		return $suite;
	}//end markCompromised()

	/**
	 * Persist changes to an EncryptionSuite.
	 *
	 * @param EncryptionSuite $suite The suite to update
	 *
	 * @return EncryptionSuite
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 */
	public function updateSuite(EncryptionSuite $suite): EncryptionSuite {
		return $this->mapper->update($suite);
	}//end updateSuite()

	/**
	 * Get the active EncryptionSuite for an owner.
	 *
	 * @param string $ownerType The owner type
	 * @param string $ownerId The owner ID
	 *
	 * @return EncryptionSuite
	 *
	 * @throws DoesNotExistException
	 */
	public function getActiveSuite(string $ownerType, string $ownerId): EncryptionSuite {
		return $this->mapper->findActiveByOwner($ownerType, $ownerId);
	}//end getActiveSuite()

	/**
	 * Get an EncryptionSuite by ID.
	 *
	 * @param string $id The suite ID
	 *
	 * @return EncryptionSuite
	 *
	 * @throws DoesNotExistException
	 */
	public function getSuite(string $id): EncryptionSuite {
		return $this->mapper->findById($id);
	}//end getSuite()

	/**
	 * Get all EncryptionSuites for an owner.
	 *
	 * @param string $ownerType The owner type
	 * @param string $ownerId The owner ID
	 *
	 * @return EncryptionSuite[]
	 */
	public function getSuitesByOwner(string $ownerType, string $ownerId): array {
		return $this->mapper->findByOwner($ownerType, $ownerId);
	}//end getSuitesByOwner()
}//end class
