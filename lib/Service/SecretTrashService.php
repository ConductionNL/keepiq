<?php

/**
 * Keepiq Secret Trash Service
 *
 * The trash and the archive of a user's vault (vault-trash-and-archive):
 * a delete moves a secret to the trash and ends everybody else's access at
 * once; the owner restores it or deletes it for good (the daily purge past
 * the retention is PurgeTrashedSecretsJob). Archiving
 * takes a secret out of everyday sight without deleting it.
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

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Kernel\Contracts\SecretTrashServiceInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Trash, restore, purge, archive and unarchive a user-owned secret.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) A delete ends every kind
 *   of access at once: local sharing, audit, and since
 *   sharing-federated-recipients 4.4 the share a read-only copy came from.
 *   Each is one injected collaborator; splitting them out would scatter the
 *   one trash step over several classes.
 */
class SecretTrashService implements SecretTrashServiceInterface {

	/**
	 * Builds the audit events this service records.
	 *
	 * @var AuditEventFactory
	 */
	private AuditEventFactory $auditEvents;

	/**
	 * Constructor for SecretTrashService.
	 *
	 * @param SecretMapper $mapper The secret mapper
	 * @param SecretService $secretService The secret service (the full delete cascade)
	 * @param SecretSharingRevoker $sharingRevoker Ends everybody else's access
	 * @param AuditService $auditService The audit recorder
	 * @param LoggerInterface $logger The logger
	 * @param FederatedCopyDeclineService|null $federatedDeclines Declines the share behind a deleted read-only copy
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private SecretMapper $mapper,
		private SecretService $secretService,
		private SecretSharingRevoker $sharingRevoker,
		private AuditService $auditService,
		private LoggerInterface $logger,
		private ?FederatedCopyDeclineService $federatedDeclines = null,
	) {
		$this->auditEvents = new AuditEventFactory();
	}//end __construct()

	/**
	 * Move a secret to the trash and end everybody else's access to it now.
	 *
	 * Link shares, open secret requests, user shares, group shares and
	 * delegations are revoked; the ciphertext, attachments, versions and
	 * rotation flags stay, so a restore gives the secret back whole (D2).
	 * A secret already in the trash is left as it is and returned, whatever
	 * base the request names, so a retried offline delete is answered as the
	 * first one was.
	 *
	 * @param string $id The secret ID
	 * @param string $userId The owner
	 * @param string|null $baseUpdatedAt The version an offline delete was made from
	 *
	 * @return Secret
	 *
	 * @throws StaleWriteException When a secret not in the trash changed since that version, also after it was read
	 * @throws InvalidArgumentException When the base is not a date
	 * @throws ShareScanPendingException When the pending share quarantine scan cannot judge a share row of the secret
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-deleting-a-secret-moves-it-to-the-trash
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function trash(string $id, string $userId, ?string $baseUpdatedAt=null): Secret {
		$secret = $this->secretService->findOwned($id, $userId);
		// Before the base check: the trash moves the version, so a retried
		// offline delete whose first answer was lost would otherwise get a 409.
		if ($secret->getTrashedAt() !== null) {
			return $secret;
		}

		// An offline delete names the version it was made from; a secret
		// that changed since stays put (offline-edit-queue).
		(new OfflineEditGuard())->assertUnchangedSince(secret: $secret, baseUpdatedAt: $baseUpdatedAt);

		// Outside the transaction, so a quarantine the scan makes stays when the trash is refused.
		$this->sharingRevoker->judgeAll(secretId: $id);
		$this->writeTrash(secret: $secret, offlineOwner: $this->offlineOwner(userId: $userId, baseUpdatedAt: $baseUpdatedAt));

		// A read-only copy from another organisation: the share it came
		// from is declined and its owner told (sharing-federated-recipients 4.4).
		$this->federatedDeclines?->copyDeleted(secret: $secret, userId: $userId);
		$this->record(userId: $userId, type: AuditEventTypes::SECRET_TRASHED, secret: $secret);

		return $secret;
	}//end trash()

	/**
	 * The owner whose delete locks the row at its version (lockVersion()):
	 * an offline delete that names a base. A null or empty base is no base,
	 * as OfflineEditGuard counts it.
	 *
	 * @param string $userId The owner
	 * @param string|null $baseUpdatedAt The version an offline delete was made from
	 *
	 * @return string|null The owner, or null for a delete without a base
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	private function offlineOwner(string $userId, ?string $baseUpdatedAt): ?string {
		if ($baseUpdatedAt === null || $baseUpdatedAt === '') {
			return null;
		}

		return $userId;
	}//end offlineOwner()

	/**
	 * The trash's writes, in one transaction: the version lock of an offline
	 * delete, the source row, then the end of everybody else's access. All of
	 * it is rolled back when a step throws.
	 *
	 * @param Secret $secret The row as read
	 * @param string|null $offlineOwner The owner of an offline delete that names a base, or null
	 *
	 * @return void
	 *
	 * @throws StaleWriteException When the row moved on after it was read
	 * @throws ShareScanPendingException When the pending share quarantine scan cannot judge a share row of the secret
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-deleting-a-secret-moves-it-to-the-trash
	 */
	private function writeTrash(Secret $secret, ?string $offlineOwner): void {
		$this->secretService->inTransaction(
			write: function () use ($secret, $offlineOwner): void {
				if ($offlineOwner !== null) {
					$this->lockVersion(secret: $secret, userId: $offlineOwner);
				}

				$secret->setTrashedAt(new DateTime());
				$secret->setArchivedAt(null);
				// The source row first, as a share-save locks it, so the two wait for each other instead of deadlocking.
				$this->mapper->update($secret);
				$this->sharingRevoker->revokeAll(secretId: $secret->getId());
			}
		);
	}//end writeTrash()

	/**
	 * Move the row off the version it was read at, as a save does: when a save
	 * committed after the read, the trash is refused instead of moving the
	 * newer value to the trash. The row stays locked until the transaction ends.
	 *
	 * @param Secret $secret The row as read
	 * @param string $userId The owner
	 *
	 * @return void
	 *
	 * @throws StaleWriteException When the row moved on after it was read
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	private function lockVersion(Secret $secret, string $userId): void {
		$base = $secret->getUpdatedAt() ?? new DateTime('@0');
		// Whole seconds, and never the base itself: MySQL counts an unchanged row as 0.
		$savedAt = new DateTime('@'.max(time(), $base->getTimestamp() + 1));
		if ($this->mapper->advanceVersion(id: $secret->getId(), base: $base, savedAt: $savedAt) === 0) {
			throw new StaleWriteException(current: $this->secretService->findOwned($secret->getId(), $userId));
		}

		$secret->setUpdatedAt($savedAt);
	}//end lockVersion()

	/**
	 * Take a secret out of the trash. It comes back unshared. A read-only
	 * copy from another organisation takes back the share it came from,
	 * when the owner still has it (sharing-federated-recipients, decision of
	 * 4 Oct 2026); `federatedShare` says what became of it, null for any
	 * other secret.
	 *
	 * @param string $id The secret ID
	 * @param string $userId The owner
	 *
	 * @return array{secret: Secret, federatedShare: string|null}
	 *
	 * @throws InvalidArgumentException When the secret is not in the trash
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-bob-restores-his-copy
	 */
	public function restore(string $id, string $userId): array {
		$secret = $this->loadTrashed(id: $id, userId: $userId);
		$secret->setTrashedAt(null);
		$this->mapper->update($secret);

		$this->record(userId: $userId, type: AuditEventTypes::SECRET_RESTORED, secret: $secret);
		$federatedShare = $this->federatedDeclines?->copyRestored(secret: $secret, userId: $userId);

		return ['secret' => $secret, 'federatedShare' => $federatedShare];
	}//end restore()

	/**
	 * Delete a trashed secret for good, with the full delete cascade.
	 *
	 * @param string $id The secret ID
	 * @param string $userId The owner
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the secret is not in the trash
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
	 */
	public function purge(string $id, string $userId): void {
		$secret = $this->loadTrashed(id: $id, userId: $userId);
		// A copy trashed before its share could be declined (task 4.4); the
		// link a restore would have used goes with the copy.
		$this->federatedDeclines?->copyPurged(secret: $secret, userId: $userId);
		$this->secretService->delete($id, $userId, 'owner');
	}//end purge()

	/**
	 * Archive a secret: it leaves the vault list, search, autofill and the
	 * health report, and keeps its shares (D5).
	 *
	 * @param string $id The secret ID
	 * @param string $userId The owner
	 *
	 * @return Secret
	 *
	 * @throws InvalidArgumentException When the secret is in the trash
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
	 */
	public function archive(string $id, string $userId): Secret {
		$secret = $this->secretService->findOwned($id, $userId);
		if ($secret->getTrashedAt() !== null) {
			throw new InvalidArgumentException('A secret in the trash cannot be archived');
		}

		if ($secret->getArchivedAt() === null) {
			$secret->setArchivedAt(new DateTime());
			$this->mapper->update($secret);
			$this->record(userId: $userId, type: AuditEventTypes::SECRET_ARCHIVED, secret: $secret);
		}

		return $secret;
	}//end archive()

	/**
	 * Bring an archived secret back into the vault.
	 *
	 * @param string $id The secret ID
	 * @param string $userId The owner
	 *
	 * @return Secret
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
	 */
	public function unarchive(string $id, string $userId): Secret {
		$secret = $this->secretService->findOwned($id, $userId);
		if ($secret->getArchivedAt() !== null) {
			$secret->setArchivedAt(null);
			$this->mapper->update($secret);
			$this->record(userId: $userId, type: AuditEventTypes::SECRET_UNARCHIVED, secret: $secret);
		}

		return $secret;
	}//end unarchive()

	/**
	 * Load an owned secret that must be in the trash.
	 *
	 * @param string $id The secret ID
	 * @param string $userId The requester
	 *
	 * @return Secret
	 *
	 * @throws InvalidArgumentException When the secret is not in the trash
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
	 */
	private function loadTrashed(string $id, string $userId): Secret {
		$secret = $this->secretService->findOwned($id, $userId);
		if ($secret->getTrashedAt() === null) {
			throw new InvalidArgumentException('The secret is not in the trash');
		}

		return $secret;
	}//end loadTrashed()

	/**
	 * Record a user event about a secret: ids and the item name only.
	 *
	 * @param string $userId The actor
	 * @param string $type The event type
	 * @param Secret $secret The secret
	 *
	 * @return void
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
	 */
	private function record(string $userId, string $type, Secret $secret): void {
		try {
			$this->auditService->record(
				$this->auditEvents->forUser(
					actorId: $userId,
					eventType: $type,
					objectType: 'secret',
					objectId: $secret->getId(),
					objectName: $secret->getName(),
				)
			);
		} catch (Throwable $e) {
			// Fail-soft: an audit failure never undoes the change.
			$this->logger->error('Keepiq: audit entry could not be recorded: '.$e->getMessage(), ['exception' => $e]);
		}
	}//end record()
}//end class
