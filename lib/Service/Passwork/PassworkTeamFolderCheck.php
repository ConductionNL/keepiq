<?php

/**
 * Keepiq PassworkTeamFolderCheck
 *
 * Whether a sync owner may let a Passwork vault land in a team folder.
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Passwork
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service\Passwork;

use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * A vault's secrets are created by the sync owner in the team folder, so the
 * owner must own that folder or hold a write grade on it (write or manage).
 */
class PassworkTeamFolderCheck {

	/**
	 * Constructor.
	 *
	 * @param TeamFolderMapper       $teamFolders Team folders.
	 * @param TeamFolderQueryService $grades      The caller's grade on a team folder.
	 */
	public function __construct(
		private TeamFolderMapper $teamFolders,
		private TeamFolderQueryService $grades,
	) {
	}//end __construct()

	/**
	 * Refuse a team folder the owner cannot put secrets in.
	 *
	 * @param string $uid          The caller.
	 * @param string $teamFolderId The team folder id.
	 *
	 * @return void
	 *
	 * @throws PassworkSyncException 404 unknown folder, 403 no write grade.
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function assertMayFill(string $uid, string $teamFolderId): void {
		try {
			$teamFolder = $this->teamFolders->findById(id: $teamFolderId);
		} catch (DoesNotExistException) {
			throw new PassworkSyncException(message: 'Team folder not found', status: 404, check: 'teamFolderId');
		}

		if ($teamFolder->getOwnerId() === $uid) {
			return;
		}

		$grade = $this->grades->gradeOnTeamFolder(teamFolder: $teamFolder, userId: $uid);
		if (in_array($grade, TeamFolderMember::WRITE_GRADES, true) === false) {
			throw new PassworkSyncException(message: 'You cannot add secrets to this team folder', status: 403, check: 'teamFolderId');
		}
	}//end assertMayFill()
}//end class
