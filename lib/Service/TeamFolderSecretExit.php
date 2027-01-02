<?php

/**
 * Keepiq Team Folder Secret Exit
 *
 * When an owner moves a secret out of a folder that is shared as a team
 * folder, the copies that team folder made of the secret are revoked. Direct
 * shares of the secret carry no team folder and stay.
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

use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Exception\ShareScanPendingException;

/**
 * Revokes the copies of a secret made by the team folders it no longer sits under.
 *
 * A team folder shares every secret below it, so the folders a move leaves are
 * the team folders above the old folder that are not also above the new one.
 * A move into a subfolder of the same team folder leaves none.
 *
 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-add-fans-out-remove-revokes-only-derived-copies
 */
class TeamFolderSecretExit {
	/**
	 * Constructor for TeamFolderSecretExit.
	 *
	 * @param TeamFolderQueryService $queries The team folders along a folder's ancestor chain
	 * @param TeamFolderShareService $shares  The derived shares
	 *
	 * @return void
	 */
	public function __construct(
		private TeamFolderQueryService $queries,
		private TeamFolderShareService $shares,
	) {
	}//end __construct()

	/**
	 * Refuse the move before it is written while a copy it would revoke waits for the quarantine scan.
	 *
	 * @param FolderMove $move The secret's folder before and after the update
	 *
	 * @return void
	 *
	 * @throws ShareScanPendingException When the scan cannot judge one of the rows
	 *
	 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-add-fans-out-remove-revokes-only-derived-copies
	 */
	public function assertMayLeave(FolderMove $move): void {
		foreach ($this->left(move: $move) as $teamFolder) {
			$this->shares->assertSecretMayLeave(teamFolderId: (string)$teamFolder->getId(), sourceSecretId: $move->secretId);
		}
	}//end assertMayLeave()

	/**
	 * Revoke the copies the left team folders made of the secret; call it once the move is stored.
	 *
	 * @param FolderMove $move The secret's folder before and after the update
	 *
	 * @return int Rows revoked
	 *
	 * @throws ShareScanPendingException When the scan cannot judge one of the rows
	 *
	 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-add-fans-out-remove-revokes-only-derived-copies
	 */
	public function leave(FolderMove $move): int {
		$revoked = 0;
		foreach ($this->left(move: $move) as $teamFolder) {
			$revoked += $this->shares->revokeForSecretLeaving(teamFolderId: (string)$teamFolder->getId(), sourceSecretId: $move->secretId);
		}

		return $revoked;
	}//end leave()

	/**
	 * The team folders above the old folder that are not above the new one.
	 *
	 * @param FolderMove $move The secret's folder before and after the update
	 *
	 * @return TeamFolder[]
	 */
	private function left(FolderMove $move): array {
		if ($move->leavesAFolder() === false) {
			return [];
		}

		$kept = array_flip($this->teamFolderIds(teamFolders: $this->chain(folderId: $move->to)));

		return array_values(
			array_filter(
				$this->chain(folderId: $move->from),
				static fn (TeamFolder $teamFolder): bool => isset($kept[(string)$teamFolder->getId()]) === false
			)
		);
	}//end left()

	/**
	 * The team folders above a folder, none for no folder.
	 *
	 * @param string|null $folderId The folder
	 *
	 * @return TeamFolder[]
	 */
	private function chain(?string $folderId): array {
		if ($folderId === null || $folderId === '') {
			return [];
		}

		return $this->queries->ancestorTeamFolders(folderId: $folderId);
	}//end chain()

	/**
	 * The ids of team folders.
	 *
	 * @param TeamFolder[] $teamFolders The team folders
	 *
	 * @return string[]
	 */
	private function teamFolderIds(array $teamFolders): array {
		return array_map(static fn (TeamFolder $teamFolder): string => (string)$teamFolder->getId(), $teamFolders);
	}//end teamFolderIds()
}//end class
