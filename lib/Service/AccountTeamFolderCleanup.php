<?php

/**
 * Keepiq AccountTeamFolderCleanup
 *
 * The team-folder step of the account-deletion cascade: the team folders the
 * user owned and every membership row of the user go with the account.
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

use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMemberMapper;

/**
 * Removes the team folders and memberships of a deleted account.
 */
class AccountTeamFolderCleanup {
	/**
	 * Constructor for AccountTeamFolderCleanup.
	 *
	 * @param TeamFolderMapper $teamFolderMapper The team-folder mapper
	 * @param TeamFolderMemberMapper $memberMapper The team-folder member mapper
	 *
	 * @return void
	 */
	public function __construct(
		private TeamFolderMapper $teamFolderMapper,
		private TeamFolderMemberMapper $memberMapper,
	) {
	}//end __construct()

	/**
	 * Delete the user's team folders with all their member rows, then the user's own memberships in other folders.
	 *
	 * Copies the members already hold were detached from the owner by the share cascade, so they stay in the members' vaults.
	 *
	 * @param string $userId The Nextcloud user ID
	 *
	 * @return int The number of team folders deleted
	 *
	 * @spec openspec/specs/team-folder-sharing/spec.md#requirement-a-deleted-account-takes-its-team-folders-with-it
	 */
	public function removeFor(string $userId): int {
		$folders = $this->teamFolderMapper->findByOwner(ownerId: $userId);
		foreach ($folders as $folder) {
			$this->memberMapper->deleteByTeamFolder(teamFolderId: $folder->getId());
			$this->teamFolderMapper->delete(entity: $folder);
		}

		foreach ($this->memberMapper->findUserMemberships(userId: $userId) as $membership) {
			$this->memberMapper->delete(entity: $membership);
		}

		return count($folders);
	}//end removeFor()
}//end class
