<?php

/**
 * Keepiq Team Folder Share Service
 *
 * The DERIVED shares of a team folder: the provenance-linked ShareTarget rows
 * that record which (source secret × recipient) pairs have been fanned out,
 * together with the recipient copies they point at. This class registers a
 * batch of browser-encrypted shares, reports which pairs are still missing for
 * the reconciliation endpoint, and revokes derived shares again — per folder,
 * per member, or for every team folder a departing user held.
 *
 * The server only ever handles ciphertext (ADR-003): the browser encrypts each
 * pair under the recipient's public certificate and this service records it.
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
use OCA\Keepiq\Db\BulkGrantShareTargetMapper;
use OCA\Keepiq\Db\SecretVersionLock;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Registers and revokes the derived shares of a team folder.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The fan-out writes the copy, the
 *   share row and its restriction; each collaborator is one of those.
 */
class TeamFolderShareService {

	/**
	 * The source version check, made on first use.
	 *
	 * @var ShareSourceVersion|null
	 */
	private ?ShareSourceVersion $sourceVersions = null;

	/**
	 * Constructor for TeamFolderShareService.
	 *
	 * @param ShareTargetMapper $shareTargetMapper The share-target mapper (per-row reads/writes)
	 * @param ShareRowJudge $rowJudge Judged share rows (ShareRowJudge); every lookup of a share row goes through it
	 * @param BulkGrantShareTargetMapper $bulkGrantMapper The share-target mapper keyed on the grant (cascade)
	 * @param RecipientSecretCopyService $copies The recipient-copy service
	 * @param NotificationService $notificationService The notification dispatcher
	 * @param IDBConnection $db The database connection
	 * @param LoggerInterface $logger Records each unjudged row a revoke that cannot wait removes
	 * @param ShareRestrictionResolver|null $restrictions Materialises use-only and end dates onto copies
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private ShareTargetMapper $shareTargetMapper,
		private ShareRowJudge $rowJudge,
		private BulkGrantShareTargetMapper $bulkGrantMapper,
		private RecipientSecretCopyService $copies,
		private NotificationService $notificationService,
		private IDBConnection $db,
		private LoggerInterface $logger,
		private ?ShareRestrictionResolver $restrictions = null,
	) {
	}//end __construct()

	/**
	 * Register a batch of browser-encrypted fan-out shares. Each row
	 * carries the ciphertext of one (source secret × recipient) pair,
	 * RSA-encrypted in the owner's browser under the recipient's public
	 * certificate. The server creates the recipient's Secret copy AND
	 * the provenance-linked ShareTarget in one transaction — it only
	 * ever handles ciphertext (ADR-003).
	 *
	 * Idempotent: an existing (source, recipient) pair is skipped, so a
	 * retried or duplicated chunk never double-shares.
	 *
	 * In the returned array, `created` is the number of fan-out shares created
	 * (skips excluded), `rows` describes each one and `skipped` names every row
	 * not created with its reason (see createFanOutShare()), so a client can tell
	 * a pair it must fix from one that is done.
	 *
	 * @param TeamFolder $teamFolder The team folder being fanned out
	 * @param array<int,array<string,mixed>> $shares Rows of sourceSecretId, targetUserId,
	 *                                               encryptedKey, encryptedLogin,
	 *                                               encryptedAdditionalFields, encryptedTotp,
	 *                                               encryptedPasskeys
	 * @param array<string,bool> $subtreeSecretIds The secret ids inside the folder subtree
	 * @param string $userId The caller (the folder owner)
	 *
	 * @return array{
	 *   created: int,
	 *   rows: array<int,array{sourceSecretId: string, targetUserId: string, recipientSecretId: string}>,
	 *   skipped: list<array{sourceSecretId: string, targetUserId: string, reason: string}>
	 * }
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.4
	 */
	public function registerFanOutShares(
		TeamFolder $teamFolder,
		array $shares,
		array $subtreeSecretIds,
		string $userId,
	): array {
		$run = new FanOutRun(teamFolder: $teamFolder, subtreeSecretIds: $subtreeSecretIds, userId: $userId);
		$this->db->beginTransaction();
		try {
			// The source of every row that names its version is locked first, the lock a share-save takes.
			$versions = $this->sourceVersions()->lockNamed(rows: $shares, allowedIds: $run->subtreeSecretIds);
			$outcome = $this->createFanOutShares(shares: $shares, run: $run, versions: $versions);
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}//end try

		$this->notifyNewRecipients(run: $run, recipientIds: array_keys($outcome['recipients']));

		return [
			'created' => count($outcome['rows']),
			'rows' => $outcome['rows'],
			'skipped' => $outcome['skipped'],
		];
	}//end registerFanOutShares()

	/**
	 * Create the share of every submitted row, or note why not.
	 *
	 * @param array<int,array<string,mixed>> $shares   The submitted rows
	 * @param FanOutRun                      $run      The fan-out
	 * @param array<string,DateTime|null>    $versions The locked version of each source a row names a version of
	 *
	 * @return array{rows: list<array<string,string>>, skipped: list<array<string,string|null>>, recipients: array<string,bool>}
	 */
	private function createFanOutShares(array $shares, FanOutRun $run, array $versions = []): array {
		$outcome = ['rows' => [], 'skipped' => [], 'recipients' => []];
		foreach ($shares as $row) {
			$share = new FanOutShareRow(row: $row);
			$refusal = $this->sourceVersions()->refusal(row: $row, versions: $versions);
			if ($refusal !== null) {
				$outcome['skipped'][] = $share->skipped(reason: $refusal['reason']) + $refusal['extra'];
				continue;
			}

			$created = $this->createFanOutShare(share: $share, run: $run);
			if (is_string($created) === true) {
				$outcome['skipped'][] = $share->skipped(reason: $created);
				continue;
			}

			$outcome['rows'][] = $created;
			$outcome['recipients'][$created['targetUserId']] = true;
		}

		return $outcome;
	}//end createFanOutShares()

	/**
	 * The source version check over this connection.
	 *
	 * @return ShareSourceVersion
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-share-is-made-from-the-current-version
	 */
	private function sourceVersions(): ShareSourceVersion {
		return $this->sourceVersions ??= new ShareSourceVersion(locks: new SecretVersionLock(db: $this->db));
	}//end sourceVersions()

	/**
	 * Tell each new recipient once: one notification per recipient per
	 * fan-out run — not per secret.
	 *
	 * @param FanOutRun    $run          The fan-out
	 * @param list<string> $recipientIds The recipients who got a share
	 *
	 * @return void
	 */
	private function notifyNewRecipients(FanOutRun $run, array $recipientIds): void {
		foreach ($recipientIds as $recipientId) {
			$this->notificationService->notify(
				subject: 'team_folder_shared',
				recipientId: (string)$recipientId,
				params: [
					'teamFolderId' => $run->teamFolder->getId(),
					'sharedBy' => $run->userId,
				],
				objectType: 'team_folder',
				objectId: $run->teamFolder->getId(),
			);
		}
	}//end notifyNewRecipients()

	/**
	 * The (secret × recipient) pairs that still have no ShareTarget, so
	 * the browser can encrypt exactly the gap. Idempotent server writes
	 * make a partial fan-out self-heal.
	 *
	 * @param array<int,array{id:string,name:string}> $secrets The subtree secret refs
	 * @param array<int,array{userId:string,certificate:string}> $recipients The eligible recipients
	 *
	 * @return array<int,array{secretId:string,userId:string}>
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.4
	 */
	public function missingPairs(array $secrets, array $recipients): array {
		$missing = [];
		foreach ($secrets as $secretRef) {
			foreach ($recipients as $recipient) {
				try {
					$this->shareTargetMapper->findBySourceSecretAndTargetUser(
						sourceSecretId: $secretRef['id'],
						targetUserId: $recipient['userId']
					);
				} catch (DoesNotExistException) {
					$missing[] = [
						'secretId' => $secretRef['id'],
						'userId' => $recipient['userId'],
					];
				}
			}
		}

		return $missing;
	}//end missingPairs()

	/**
	 * Who handed each member their copies, when that was not the owner:
	 * the automatic confirmations of admin-auto-confirm-members, for the
	 * team folder dialog. User ids only, from the derived share rows.
	 *
	 * @param TeamFolder $teamFolder The team folder
	 *
	 * @return array<string,string> Confirmer user id keyed by member user id
	 *
	 * @spec openspec/specs/team-folder-auto-confirm/spec.md#requirement-an-unlocked-confirmers-browser-confirms-without-a-click
	 */
	public function confirmers(TeamFolder $teamFolder): array {
		$confirmers = [];
		foreach ($this->bulkGrantMapper->findByTeamFolder(teamFolderId: $teamFolder->getId()) as $row) {
			$createdBy = $row->getCreatedBy();
			if ($createdBy === '' || $createdBy === $teamFolder->getOwnerId()) {
				continue;
			}

			$confirmers[$row->getTargetUserId()] = $createdBy;
		}

		return $confirmers;
	}//end confirmers()

	/**
	 * Refuse, before anything is written, a revoke that would reach a row the
	 * pending quarantine scan cannot judge: of a whole team folder, or of one
	 * user's rows in it. A row it quarantines is not refused here; the revoke
	 * keeps it with its copy for an administrator to judge.
	 *
	 * @param string      $teamFolderId The TeamFolder UUID
	 * @param string|null $targetUserId The user losing access, or null for every member
	 *
	 * @return void
	 *
	 * @throws ShareScanPendingException When the scan cannot judge one of the rows
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	public function assertRevocable(string $teamFolderId, ?string $targetUserId = null): void {
		$rows = $this->folderRows(teamFolderId: $teamFolderId, targetUserId: $targetUserId);
		foreach ($rows->all() as $row) {
			if ($rows->verdict(row: $row) === ShareQuarantineScanner::HELD_UNJUDGED) {
				throw $this->scanPending();
			}
		}
	}//end assertRevocable()

	/**
	 * Revoke every derived ShareTarget of a team folder (and the
	 * recipient Secret copies they point at), for its owner unsharing it. A
	 * row the pending quarantine scan quarantines is kept with its copy, and
	 * one it cannot judge refuses the revoke.
	 *
	 * @param string $teamFolderId The TeamFolder UUID
	 *
	 * @return int Rows revoked
	 *
	 * @throws ShareScanPendingException When the scan cannot judge one of the rows
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.4
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	public function revokeForTeamFolder(string $teamFolderId): int {
		return $this->revokeOrRefuse(rows: $this->folderRows(teamFolderId: $teamFolderId, targetUserId: null));
	}//end revokeForTeamFolder()

	/**
	 * Refuse, before anything is written, a move of a secret out of a team
	 * folder while a copy that folder made of it waits for the quarantine scan.
	 *
	 * @param string $teamFolderId   The TeamFolder UUID
	 * @param string $sourceSecretId The secret leaving the folder
	 *
	 * @return void
	 *
	 * @throws ShareScanPendingException When the scan cannot judge one of the rows
	 *
	 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-add-fans-out-remove-revokes-only-derived-copies
	 */
	public function assertSecretMayLeave(string $teamFolderId, string $sourceSecretId): void {
		$rows = $this->secretRows(teamFolderId: $teamFolderId, sourceSecretId: $sourceSecretId);
		foreach ($rows->all() as $row) {
			if ($rows->verdict(row: $row) === ShareQuarantineScanner::HELD_UNJUDGED) {
				throw $this->scanPending();
			}
		}
	}//end assertSecretMayLeave()

	/**
	 * Revoke the copies one team folder made of one secret, with their
	 * recipient Secret copies, for the secret leaving that folder. Direct
	 * shares of the secret carry no team folder and stay. A row the pending
	 * quarantine scan quarantines is kept with its copy, and one it cannot
	 * judge refuses the revoke.
	 *
	 * @param string $teamFolderId   The TeamFolder UUID
	 * @param string $sourceSecretId The secret leaving the folder
	 *
	 * @return int Rows revoked
	 *
	 * @throws ShareScanPendingException When the scan cannot judge one of the rows
	 *
	 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-add-fans-out-remove-revokes-only-derived-copies
	 */
	public function revokeForSecretLeaving(string $teamFolderId, string $sourceSecretId): int {
		return $this->revokeOrRefuse(rows: $this->secretRows(teamFolderId: $teamFolderId, sourceSecretId: $sourceSecretId));
	}//end revokeForSecretLeaving()

	/**
	 * The judged copies one team folder made of one secret.
	 *
	 * @param string $teamFolderId   The TeamFolder UUID
	 * @param string $sourceSecretId The source secret
	 *
	 * @return JudgedShareRows
	 */
	private function secretRows(string $teamFolderId, string $sourceSecretId): JudgedShareRows {
		return $this->rowJudge->judgeRows(
			rows: $this->bulkGrantMapper->findBySourceSecretAndTeamFolder(sourceSecretId: $sourceSecretId, teamFolderId: $teamFolderId)
		);
	}//end secretRows()

	/**
	 * Revoke one user's derived ShareTargets for one team folder, deleting
	 * their recipient Secret copies too, for an owner or manager removing a
	 * member. A row the pending quarantine scan quarantines is kept with its
	 * copy, and one it cannot judge refuses the revoke.
	 *
	 * @param string $teamFolderId The TeamFolder UUID
	 * @param string $targetUserId The recipient losing access
	 *
	 * @return int Rows revoked
	 *
	 * @throws ShareScanPendingException When the scan cannot judge one of the rows
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.2
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	public function revokeForMember(string $teamFolderId, string $targetUserId): int {
		return $this->revokeOrRefuse(rows: $this->folderRows(teamFolderId: $teamFolderId, targetUserId: $targetUserId));
	}//end revokeForMember()

	/**
	 * Revoke one user's derived ShareTargets for one team folder where the
	 * revoke cannot be refused: they left a group, left the folder
	 * themselves, or their membership ended. As a group leave does, a row the
	 * pending quarantine scan quarantines is kept with its copy, and one it
	 * cannot judge is removed while its copy is kept.
	 *
	 * @param string $teamFolderId The TeamFolder UUID
	 * @param string $targetUserId The recipient losing access
	 *
	 * @return int Rows revoked
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#3.2
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	public function releaseForMember(string $teamFolderId, string $targetUserId): int {
		return $this->release(rows: $this->folderRows(teamFolderId: $teamFolderId, targetUserId: $targetUserId));
	}//end releaseForMember()

	/**
	 * Revoke every TEAM-FOLDER-derived share held by a user, for offboarding,
	 * which cannot be refused. Direct (non-team) shares are left untouched.
	 * Held-back rows are handled as releaseForMember() handles them.
	 *
	 * @param string $targetUserId The departing user
	 *
	 * @return int Number of derived shares revoked
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.5
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	public function revokeTeamSharesForUser(string $targetUserId): int {
		$rows = $this->rowJudge->rowsOfTarget(targetUserId: $targetUserId);

		return $this->release(
			rows: $this->rowJudge->judgeRows(
				rows: array_filter($rows->all(), static fn (ShareTarget $row): bool => (string)$row->getTeamFolderId() !== '')
			)
		);
	}//end revokeTeamSharesForUser()

	/**
	 * The live rows of a team folder, or of one user in it, judged when asked.
	 *
	 * @param string      $teamFolderId The TeamFolder UUID
	 * @param string|null $targetUserId The user, or null for every member
	 *
	 * @return JudgedShareRows
	 */
	private function folderRows(string $teamFolderId, ?string $targetUserId): JudgedShareRows {
		if ($targetUserId === null) {
			return $this->rowJudge->judgeRows(rows: $this->bulkGrantMapper->findByTeamFolder(teamFolderId: $teamFolderId));
		}

		return $this->rowJudge->judgeRows(
			rows: $this->bulkGrantMapper->findByTeamFolderAndTargetUser(teamFolderId: $teamFolderId, targetUserId: $targetUserId)
		);
	}//end folderRows()

	/**
	 * Revoke rows where the caller can be refused: every row is judged before
	 * anything is written, a row the scan cannot judge refuses the request,
	 * a row it quarantines is kept with its copy, and every other row goes
	 * with its copy.
	 *
	 * @param JudgedShareRows $rows The rows
	 *
	 * @return int Rows revoked
	 *
	 * @throws ShareScanPendingException When the scan cannot judge one of the rows
	 */
	private function revokeOrRefuse(JudgedShareRows $rows): int {
		$trusted = [];
		foreach ($rows->all() as $row) {
			$held = $rows->verdict(row: $row);
			if ($held === ShareQuarantineScanner::HELD_UNJUDGED) {
				throw $this->scanPending();
			}

			if ($held === null) {
				$trusted[] = $row;
			}
		}

		foreach ($trusted as $row) {
			$this->copies->deleteByShare(share: $row);
			$this->shareTargetMapper->delete($row);
		}

		return count($trusted);
	}//end revokeOrRefuse()

	/**
	 * Revoke rows where the caller cannot be refused: a row the scan
	 * quarantines is kept with its copy, one it cannot judge is removed, its
	 * copy kept and the row logged as a warning, and every other row goes
	 * with its copy.
	 *
	 * @param JudgedShareRows $rows The rows
	 *
	 * @return int Rows revoked
	 */
	private function release(JudgedShareRows $rows): int {
		$revoked = 0;
		foreach ($rows->all() as $row) {
			$held = $rows->verdict(row: $row);
			if ($held === ShareQuarantineScanner::HELD_QUARANTINED) {
				continue;
			}

			if ($held === null) {
				$this->copies->deleteByShare(share: $row);
			}

			if ($held === ShareQuarantineScanner::HELD_UNJUDGED) {
				// The row is the only link from the kept copy to its source:
				// record it, so an administrator can still find the copy.
				$this->logger->warning(
					'Removed a team-folder share row the pending quarantine scan cannot judge and kept its copy',
					[
						'app' => 'keepiq',
						'shareId' => $row->getId(),
						'sourceSecretId' => $row->getSourceSecretId(),
						'targetUserId' => $row->getTargetUserId(),
						'secretId' => $row->getSecretId(),
						'teamFolderId' => $row->getTeamFolderId(),
					]
				);
			}

			$this->shareTargetMapper->delete($row);
			++$revoked;
		}

		return $revoked;
	}//end release()

	/**
	 * The refusal of a team-folder revoke that reaches a row the pending scan cannot judge.
	 *
	 * @return ShareScanPendingException
	 */
	private function scanPending(): ShareScanPendingException {
		return $this->rowJudge->scanPending(
			refusal: 'A share of this team folder waits for the share quarantine scan, so it cannot be revoked yet'
		);
	}//end scanPending()

	/**
	 * Materialise one fan-out share row, or report a skip.
	 *
	 * A row is skipped, with the reason returned, when it is incomplete
	 * (`incomplete`), when the source secret is outside this folder's subtree
	 * or the target is the folder owner (`not_in_folder`), when the share
	 * already exists (`exists`), or when no copy was minted (the reasons of
	 * RecipientSecretCopyService::createCopy()).
	 *
	 * @param FanOutShareRow $share The submitted row
	 * @param FanOutRun      $run   The fan-out
	 *
	 * @return array{sourceSecretId:string,targetUserId:string,recipientSecretId:string}|string The created row, or the skip reason
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.4
	 */
	private function createFanOutShare(FanOutShareRow $share, FanOutRun $run): array|string {
		$refusal = $this->fanOutRefusal(share: $share, run: $run);
		if ($refusal !== null) {
			return $refusal;
		}

		$copy = $this->copies->createCopy(sourceSecretId: $share->sourceSecretId, ciphertext: $share->ciphertext());
		if (is_string($copy) === true) {
			// Skipped, so missingPairs() still lists the pair.
			return $copy;
		}

		$persisted = $this->shareTargetMapper->insert($run->shareTarget(share: $share, copyId: $copy->getId()));
		// Inside the fan-out's transaction, so a restricted membership never
		// commits a full copy.
		$this->restrictions?->resolveMinted(target: $persisted);

		return $share->created(copyId: $copy->getId());
	}//end createFanOutShare()

	/**
	 * Why a row gets no share before any copy is made: it is incomplete;
	 * its secret is outside this team folder's subtree, or it is a copy for
	 * the owner (only secrets inside the subtree may carry its provenance,
	 * and never a copy for the owner); or the share already exists.
	 *
	 * @param FanOutShareRow $share The submitted row
	 * @param FanOutRun      $run   The fan-out
	 *
	 * @return string|null The skip reason, or null to create the share
	 */
	private function fanOutRefusal(FanOutShareRow $share, FanOutRun $run): ?string {
		if ($share->isComplete() === false) {
			return 'incomplete';
		}

		if ($run->covers(share: $share) === false) {
			return 'not_in_folder';
		}

		if ($this->shareExists(share: $share) === true) {
			return 'exists';
		}

		return null;
	}//end fanOutRefusal()

	/**
	 * Whether the source secret is already shared with the recipient.
	 *
	 * @param FanOutShareRow $share The submitted row
	 *
	 * @return bool
	 */
	private function shareExists(FanOutShareRow $share): bool {
		try {
			$this->shareTargetMapper->findBySourceSecretAndTargetUser(
				sourceSecretId: $share->sourceSecretId,
				targetUserId: $share->targetUserId
			);
			return true;
		} catch (DoesNotExistException) {
			return false;
		}
	}//end shareExists()
}//end class
