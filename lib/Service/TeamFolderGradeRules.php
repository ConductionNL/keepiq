<?php

/**
 * Keepiq Team Folder Grade Rules
 *
 * The small rules the team-folder read side shares: when a walk up the folder
 * chain goes on, which grade outranks which, when a membership row has
 * expired and whether a row covers a user directly or through a group.
 *
 * Server-visible metadata only; this class never touches ciphertext.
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
 *
 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-effective-grade-is-the-highest-grade-along-the-ancestor-folder-chain
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use DateTime;
use OCA\Keepiq\Db\TeamFolderMember;
use OCP\Group\ISubAdmin;
use OCP\IGroupManager;

/**
 * Grade and membership rules for team folders, split out of TeamFolderQueryService.
 *
 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-effective-grade-is-the-highest-grade-along-the-ancestor-folder-chain
 */
class TeamFolderGradeRules {
	/**
	 * Constructor for TeamFolderGradeRules.
	 *
	 * @param IGroupManager $groupManager The Nextcloud group manager
	 * @param ISubAdmin     $subAdmin     Group subadmins (a subadmin can join the group)
	 * @param TeamFolderMembershipResolver $memberships The membership resolver
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private IGroupManager $groupManager,
		private ISubAdmin $subAdmin,
		private TeamFolderMembershipResolver $memberships,
	) {
	}//end __construct()

	/**
	 * Whether a walk up the folder chain goes on: a folder is named and hops are left.
	 *
	 * @param string|null $folderId The folder to visit next
	 * @param int         $hopsLeft The folders the walk may still visit
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-effective-grade-is-the-highest-grade-along-the-ancestor-folder-chain
	 */
	public function isChainLink(?string $folderId, int $hopsLeft): bool {
		return $folderId !== null && $folderId !== '' && $hopsLeft > 0;
	}//end isChainLink()

	/**
	 * The higher of two grades (`read` < `write` < `manage`).
	 *
	 * @param string|null $current   The best grade so far
	 * @param string      $candidate Another grade
	 *
	 * @return string
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-effective-grade-is-the-highest-grade-along-the-ancestor-folder-chain
	 */
	public function higherGrade(?string $current, string $candidate): string {
		$ranks = array_flip(TeamFolderMember::GRADES);
		if ($current === null || ($ranks[$candidate] ?? -1) > ($ranks[$current] ?? -1)) {
			return $candidate;
		}

		return $current;
	}//end higherGrade()

	/**
	 * Whether a membership row is past its end date.
	 *
	 * @param TeamFolderMember $membership The membership row
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-effective-grade-is-the-highest-grade-along-the-ancestor-folder-chain
	 */
	public function hasExpired(TeamFolderMember $membership): bool {
		return $membership->getExpiresAt() !== null && $membership->getExpiresAt() <= new DateTime();
	}//end hasExpired()

	/**
	 * Whether a user ID is one of the given users, case-insensitively.
	 *
	 * @param string   $userId  The membership's user ID
	 * @param string[] $userIds The users to look for
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function isUserAmong(string $userId, array $userIds): bool {
		foreach ($userIds as $candidate) {
			if (mb_strtolower($userId) === mb_strtolower($candidate)) {
				return true;
			}
		}

		return false;
	}//end isUserAmong()

	/**
	 * Whether a membership row covers a user (direct or via group).
	 *
	 * @param TeamFolderMember $membership The membership row
	 * @param string $userId The candidate user
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-effective-grade-is-the-highest-grade-along-the-ancestor-folder-chain
	 */
	public function membershipCovers(TeamFolderMember $membership, string $userId): bool {
		if ($membership->getMemberType() === 'user') {
			return $membership->getMemberId() === $userId;
		}

		if ($membership->getMemberType() === 'group') {
			return $this->groupManager->isInGroup($userId, $membership->getMemberId());
		}

		return false;
	}//end membershipCovers()

	/**
	 * Whether a membership row names this user directly or through one of
	 * the user's groups.
	 *
	 * @param TeamFolderMember $membership The membership row
	 * @param string           $userId     The user ID
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function rowNamesUser(TeamFolderMember $membership, string $userId): bool {
		if ($membership->getMemberType() === 'user') {
			return mb_strtolower($membership->getMemberId()) === mb_strtolower($userId);
		}

		return $membership->getMemberType() === 'group'
			&& $this->groupManager->isInGroup($userId, $membership->getMemberId()) === true;
	}//end rowNamesUser()

	/**
	 * Whether one of the given users is in a group, read through `isInGroup()`.
	 *
	 * @param string   $groupId The group ID
	 * @param string[] $userIds The users to look for
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function hasMemberAmong(string $groupId, array $userIds): bool {
		foreach ($userIds as $userId) {
			if ($this->groupManager->isInGroup($userId, $groupId) === true) {
				return true;
			}
		}

		return false;
	}//end hasMemberAmong()

	/**
	 * Whether one of the given users is a subadmin of a group, and so can add
	 * themselves to it.
	 *
	 * @param string   $groupId The group ID
	 * @param string[] $userIds The users to look for
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function hasSubAdminAmong(string $groupId, array $userIds): bool {
		$group = $this->groupManager->get($groupId);
		if ($group === null) {
			return false;
		}

		foreach ($this->subAdmin->getGroupsSubAdmins($group) as $subAdmin) {
			foreach ($userIds as $userId) {
				if (mb_strtolower($subAdmin->getUID()) === mb_strtolower($userId)) {
					return true;
				}
			}
		}

		return false;
	}//end hasSubAdminAmong()

	/**
	 * The managers behind `manage` rows, the owner left out. Only a `manage`
	 * group row is expanded; those groups name who manages, so they stay small.
	 *
	 * @param TeamFolderMember[] $manageRows The `manage` rows (see manageRows())
	 * @param string             $ownerId    The team folder's owner
	 *
	 * @return string[] User IDs
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function managersFrom(array $manageRows, string $ownerId): array {
		$managers = [];
		foreach ($manageRows as $membership) {
			$expanded = $this->memberships->expandMember(
				memberType: $membership->getMemberType(),
				memberId: $membership->getMemberId()
			);
			foreach ($expanded as $managerId) {
				$managers[(string)$managerId] = true;
			}
		}

		$managers = array_keys($managers);

		return array_values(
			array_filter(
				array_map('strval', $managers),
				static fn (string $managerId): bool => mb_strtolower($managerId) !== mb_strtolower($ownerId)
			)
		);
	}//end managersFrom()
}//end class
