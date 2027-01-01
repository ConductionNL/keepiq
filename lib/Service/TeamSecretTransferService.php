<?php

/**
 * Keepiq Team Secret Transfer Service
 *
 * Step 2 of admin offboarding (team-folder-sharing §2.5): every TEAM secret the
 * leaving user owns is handed to the successor through the existing permanent
 * delegation mechanics — a SecretDelegation row plus an owner reassignment,
 * mirroring the account-deletion transfer path.
 *
 * Delegation PROMOTES an existing recipient copy, so a secret the successor
 * holds no copy of yet cannot be transferred; those are reported as skipped and
 * the admin re-runs the offboarding after adding the successor to the folder.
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
use OCA\Keepiq\Db\SecretDelegation;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\TeamFolderMapper;
use Ramsey\Uuid\Uuid;

/**
 * Transfers a leaving user's team secrets to their successor.
 */
class TeamSecretTransferService {
	/**
	 * Constructor for TeamSecretTransferService.
	 *
	 * @param TeamFolderMapper $mapper The team-folder mapper
	 * @param TeamFolderMembershipResolver $memberships The membership resolver (subtree walk)
	 * @param ShareRowJudge $rowJudge Judged share rows (the successor's own copy)
	 * @param SecretDelegationMapper $delegationMapper The delegation mapper
	 * @param SecretOwnerTransferService $ownerTransfer Hands a secret and its partner and link shares over
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private TeamFolderMapper $mapper,
		private TeamFolderMembershipResolver $memberships,
		private ShareRowJudge $rowJudge,
		private SecretDelegationMapper $delegationMapper,
		private SecretOwnerTransferService $ownerTransfer,
	) {
	}//end __construct()

	/**
	 * Delegate and reassign every team secret the leaving user owns to the
	 * successor. A secret the successor holds no recipient copy of, through
	 * a share row the judge trusts (ShareRowJudge), is reported as skipped
	 * rather than transferred, because delegation promotes an existing copy:
	 * a row the pending quarantine scan holds back is no copy.
	 *
	 * @param string $leavingUserId The departing user
	 * @param string $successorUserId The successor taking ownership
	 * @param string $adminId The admin running the offboarding
	 *
	 * @return array{transferred:int,linksTransferred:int,skipped:array<int,string>} What was handed over and skipped
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.5
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	public function transfer(string $leavingUserId, string $successorUserId, string $adminId): array {
		$result   = ['transferred' => 0, 'linksTransferred' => 0, 'skipped' => []];
		$handover = ['from' => $leavingUserId, 'to' => $successorUserId, 'by' => $adminId];
		foreach ($this->mapper->findByOwner(ownerId: $leavingUserId) as $teamFolder) {
			foreach ($this->memberships->subtreeSecretRefs(teamFolder: $teamFolder) as $secretRef) {
				if ($this->rowJudge->forPair(sourceId: $secretRef['id'], targetUserId: $successorUserId)->trustedRow() === null) {
					// Delegation promotes an existing recipient copy; the
					// successor holds none for this secret yet.
					$result['skipped'][] = $secretRef['id'];
					continue;
				}

				$result['linksTransferred'] += $this->handOver(secretId: $secretRef['id'], handover: $handover);
				++$result['transferred'];
			}
		}

		return $result;
	}//end transfer()

	/**
	 * Hand one secret over: record the permanent delegation, then move its
	 * ownership and the owner's link shares to the successor.
	 *
	 * @param string                                       $secretId The team secret
	 * @param array{from: string, to: string, by: string} $handover The leaver, the successor and the admin
	 *
	 * @return int How many link shares moved with it
	 */
	private function handOver(string $secretId, array $handover): int {
		$delegation = $this->permanentDelegation(secretId: $secretId, leavingUserId: $handover['from']);
		$delegation->setDelegatedTo($handover['to']);
		$delegation->setInitiatedBy($handover['by']);
		$this->delegationMapper->insert($delegation);

		return $this->ownerTransfer->transfer(
			secretId: $secretId,
			fromOwnerId: $handover['from'],
			newOwnerId: $handover['to']
		);
	}//end handOver()

	/**
	 * A permanent delegation of one of the leaver's secrets, made now; the
	 * caller names who takes it over and who handed it over.
	 *
	 * @param string $secretId      The team secret
	 * @param string $leavingUserId The departing owner
	 *
	 * @return SecretDelegation
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.5
	 */
	private function permanentDelegation(string $secretId, string $leavingUserId): SecretDelegation {
		$delegation = new SecretDelegation();
		$delegation->setId(Uuid::uuid4()->toString());
		$delegation->setSecretId($secretId);
		$delegation->setOriginalOwnerId($leavingUserId);
		$delegation->setDelegatedAt(new DateTime());
		$delegation->setIsPermanent(true);
		return $delegation;
	}//end permanentDelegation()
}//end class
