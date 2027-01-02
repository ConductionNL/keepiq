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

use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Revokes a team folder's copies of a secret that leaves the folder.
 *
 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-add-fans-out-remove-revokes-only-derived-copies
 */
class TeamFolderSecretExit {
	/**
	 * Constructor for TeamFolderSecretExit.
	 *
	 * @param TeamFolderMapper       $teamFolders The team folders, found by their folder
	 * @param TeamFolderShareService $shares      The derived shares
	 *
	 * @return void
	 */
	public function __construct(
		private TeamFolderMapper $teamFolders,
		private TeamFolderShareService $shares,
	) {
	}//end __construct()

	/**
	 * Revoke the copies the old folder's team folder made of the secret; none
	 * when the old folder is not a team folder or the folder did not change.
	 *
	 * @param string|null $oldFolderId The folder the secret was in
	 * @param string|null $newFolderId The folder it moves to
	 * @param string      $secretId    The secret
	 *
	 * @return int Rows revoked
	 *
	 * @throws ShareScanPendingException When the scan cannot judge one of the rows
	 *
	 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-add-fans-out-remove-revokes-only-derived-copies
	 */
	public function leave(?string $oldFolderId, ?string $newFolderId, string $secretId): int {
		if ($oldFolderId === null || $oldFolderId === $newFolderId) {
			return 0;
		}

		try {
			$teamFolder = $this->teamFolders->findByFolder(folderId: $oldFolderId);
		} catch (DoesNotExistException) {
			return 0;
		}

		return $this->shares->revokeForSecretLeaving(teamFolderId: (string)$teamFolder->getId(), sourceSecretId: $secretId);
	}//end leave()
}//end class
