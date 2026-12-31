<?php

/**
 * Keepiq Team Folder Query Service
 *
 * The read side of the team-folder graph: the ownership guards every mutating
 * operation starts from, the two list views (owned folders with their member
 * list, folders shared TO the caller without one — the share-visibility rule of
 * the user-sharing spec), and the two answers that are derived by walking a
 * folder's ANCESTOR CHAIN: the effective recipient set of a secret (nested
 * folders inherit, union-only) and the effective permission grade of a user
 * (`write` outranks `read`).
 *
 * Server-visible metadata only — this service never touches ciphertext.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Exception\ManagerOnlyException;
use OCA\Keepiq\Exception\OwnerOnlyException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Group\ISubAdmin;
use OCP\IGroupManager;

/**
 * Read-side lookups and ancestor-chain resolution for team folders.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) The read side of team folders,
 *   including the ancestor walks that grades and restrictions both need.
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) One public lookup per caller need.
 * @SuppressWarnings(PHPMD.TooManyMethods) The unit-size refactoring split long
 *   lookups into small named private steps; each is one walk or one check,
 *   and moving them out would separate them from the lookups that read them.
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The read side joins folders,
 *   team folders, memberships, groups and secrets, and the manage check
 *   refuses with its own exception so a viewer's grade change reads as
 *   forbidden (folder-permission-grades).
 */
class TeamFolderQueryService {
	/**
	 * The shared grade and membership rules.
	 *
	 * @var TeamFolderGradeRules
	 */
	private TeamFolderGradeRules $rules;

	/**
	 * Constructor for TeamFolderQueryService.
	 *
	 * @param TeamFolderMapper $mapper The team-folder mapper
	 * @param TeamFolderMemberMapper $memberMapper The membership mapper
	 * @param FolderMapper $folderMapper The folder mapper (ancestor walk)
	 * @param SecretMapper $secretMapper The secret mapper
	 * @param IGroupManager $groupManager The Nextcloud group manager
	 * @param TeamFolderMembershipResolver $memberships The membership resolver
	 * @param ISubAdmin $subAdmin Group subadmins (a subadmin can join the group)
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private TeamFolderMapper $mapper,
		private TeamFolderMemberMapper $memberMapper,
		private FolderMapper $folderMapper,
		private SecretMapper $secretMapper,
		IGroupManager $groupManager,
		private TeamFolderMembershipResolver $memberships,
		ISubAdmin $subAdmin,
	) {
		$this->rules = new TeamFolderGradeRules(groupManager: $groupManager, subAdmin: $subAdmin, memberships: $memberships);
	}//end __construct()

	/**
	 * Load a Folder and assert user ownership.
	 *
	 * @param string $folderId The Folder UUID
	 * @param string $userId The candidate owner
	 *
	 * @return Folder
	 *
	 * @throws InvalidArgumentException On missing folder / foreign owner
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.1
	 */
	public function loadOwnedFolder(string $folderId, string $userId): Folder {
		try {
			$folder = $this->folderMapper->findById($folderId);
		} catch (DoesNotExistException) {
			throw new InvalidArgumentException(message: 'Folder not found');
		}

		if ($folder->getOwnerType() !== 'user' || $folder->getOwnerId() !== $userId) {
			throw new InvalidArgumentException(message: 'Not authorized to share this folder');
		}

		return $folder;
	}//end loadOwnedFolder()

	/**
	 * Load a TeamFolder and assert the caller owns it.
	 *
	 * @param string $teamFolderId The TeamFolder UUID
	 * @param string $userId The candidate owner
	 *
	 * @return TeamFolder
	 *
	 * @throws InvalidArgumentException On missing row / foreign owner
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.1
	 */
	public function loadOwnedTeamFolder(string $teamFolderId, string $userId): TeamFolder {
		try {
			$teamFolder = $this->mapper->findById(id: $teamFolderId);
		} catch (DoesNotExistException) {
			throw new InvalidArgumentException(message: 'Team folder not found');
		}

		if ($teamFolder->getOwnerId() !== $userId) {
			throw new InvalidArgumentException(message: 'Not authorized to manage this team folder');
		}

		return $teamFolder;
	}//end loadOwnedTeamFolder()

	/**
	 * The TeamFolder attached to a folder, or null when it is not shared.
	 *
	 * @param string $folderId The Folder UUID
	 *
	 * @return TeamFolder|null
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.1
	 */
	public function findByFolder(string $folderId): ?TeamFolder {
		try {
			return $this->mapper->findByFolder(folderId: $folderId);
		} catch (DoesNotExistException) {
			return null;
		}
	}//end findByFolder()

	/**
	 * List team folders for a user: folders they own (with membership)
	 * and folders shared to them (as direct user member or via a group).
	 *
	 * @param string $userId The requesting user
	 *
	 * @return array{owned:array<int,array<string,mixed>>,memberOf:array<int,array<string,mixed>>}
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#4.1
	 */
	public function listForUser(string $userId): array {
		$owned = [];
		foreach ($this->mapper->findByOwner(ownerId: $userId) as $teamFolder) {
			$owned[] = $this->describe(teamFolder: $teamFolder, includeMembers: true);
		}

		$memberOf = [];
		$seen = [];
		foreach ($this->memberships->membershipRowsForUser(userId: $userId) as $membership) {
			$teamFolderId = $membership->getTeamFolderId();
			if (isset($seen[$teamFolderId]) === true) {
				continue;
			}

			$seen[$teamFolderId] = true;
			try {
				$teamFolder = $this->mapper->findById(id: $teamFolderId);
			} catch (DoesNotExistException) {
				continue;
			}

			$memberOf[] = $this->memberEntry(teamFolder: $teamFolder, userId: $userId);
		}

		return [
			'owned' => $owned,
			'memberOf' => $memberOf,
		];
	}//end listForUser()

	/**
	 * A shared team folder as its member sees it.
	 *
	 * Recipients see the folder identity, never the member list
	 * (share-visibility rule, user-sharing spec); a manager sees the list it
	 * manages (sharing-team-folder-manager-role D5) and the rows only the
	 * owner may change, so its browser does not offer controls the server
	 * refuses.
	 *
	 * @param TeamFolder $teamFolder The shared team folder
	 * @param string     $userId     The member
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#4.1
	 */
	private function memberEntry(TeamFolder $teamFolder, string $userId): array {
		$grade = $this->gradeOnTeamFolder(teamFolder: $teamFolder, userId: $userId);
		$entry = $this->describe(teamFolder: $teamFolder, includeMembers: $grade === 'manage');
		$entry['grade'] = $grade;
		if ($grade === 'manage') {
			$entry['ownerOnlyMemberIds'] = $this->ownerOnlyMemberIds(
				teamFolder: $teamFolder,
				members: $entry['members'],
				userId: $userId
			);
		}

		return $entry;
	}//end memberEntry()

	/**
	 * List the members of a team folder — full list for the owner only.
	 *
	 * @param string $teamFolderId The TeamFolder UUID
	 * @param string $userId The caller
	 *
	 * @return array<int,TeamFolderMember> Empty for non-owners
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#4.1
	 */
	public function listMembers(string $teamFolderId, string $userId): array {
		try {
			$teamFolder = $this->mapper->findById(id: $teamFolderId);
		} catch (DoesNotExistException) {
			return [];
		}

		if ($teamFolder->getOwnerId() !== $userId
			&& $this->gradeOnTeamFolder(teamFolder: $teamFolder, userId: $userId) !== 'manage'
		) {
			return [];
		}

		return $this->memberMapper->findByTeamFolder(teamFolderId: $teamFolderId);
	}//end listMembers()

	/**
	 * Resolve the effective recipient set of a secret by walking its
	 * folder ancestor chain and unioning every ancestor team folder's
	 * member set (nested folders inherit, union-only).
	 *
	 * @param string $secretId The secret UUID
	 *
	 * @return string[] Recipient user IDs (owner excluded)
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.3
	 */
	public function resolveRecipients(string $secretId): array {
		try {
			$secret = $this->secretMapper->findById($secretId);
		} catch (DoesNotExistException) {
			return [];
		}

		$folderId = $secret->getFolderId();
		if ($folderId === null || $folderId === '') {
			return [];
		}

		$users = $this->usersAlongChain(folderId: $folderId);
		unset($users[$secret->getOwnerId()]);

		return array_keys($users);
	}//end resolveRecipients()

	/**
	 * Every effective member of the team folders along a folder's ancestor chain.
	 *
	 * @param string $folderId The folder the chain starts at
	 *
	 * @return array<string, true> The user IDs, as keys
	 */
	private function usersAlongChain(string $folderId): array {
		$users = [];
		foreach ($this->ancestorTeamFolders(folderId: $folderId) as $teamFolder) {
			foreach ($this->memberships->effectiveUsers(teamFolderId: $teamFolder->getId()) as $memberUserId) {
				$users[$memberUserId] = true;
			}
		}

		return $users;
	}//end usersAlongChain()

	/**
	 * The MAX grade any team-folder membership along a secret's folder
	 * ancestor chain grants a user (`write` outranks `read`), or null
	 * when nothing applies. Group memberships expand via the Nextcloud
	 * group manager (folder-permission-grades §2.2). Server-visible
	 * metadata only — never any ciphertext.
	 *
	 * @param Secret $secret The SOURCE secret
	 * @param string $userId The candidate user
	 *
	 * @return string|null `write`, `read`, or null
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-effective-grade-is-the-highest-grade-along-the-ancestor-folder-chain
	 */
	public function resolveGrade(Secret $secret, string $userId): ?string {
		$best = null;
		$folderId = $secret->getFolderId();
		$hops = 0;
		while ($this->rules->isChainLink(folderId: $folderId, hopsLeft: (50 - $hops)) === true) {
			++$hops;
			$best = $this->gradeAtFolder(folderId: $folderId, running: ['userId' => $userId, 'best' => $best]);
			if ($best === 'manage') {
				// Nothing ranks higher.
				return $best;
			}

			$folderId = $this->parentFolderId(folderId: $folderId);
		}

		return $best;
	}//end resolveGrade()

	/**
	 * The parent of a folder, or null at the top or when the folder is gone.
	 *
	 * @param string $folderId The folder
	 *
	 * @return string|null The parent folder ID
	 */
	private function parentFolderId(string $folderId): ?string {
		try {
			return $this->folderMapper->findById($folderId)->getParentId();
		} catch (DoesNotExistException) {
			return null;
		}
	}//end parentFolderId()

	/**
	 * Raise the running best grade by the memberships of one folder.
	 *
	 * @param string                                  $folderId The folder to inspect
	 * @param array{userId: string, best: string|null} $running  The candidate user and the best grade found so far
	 *
	 * @return string|null The best grade after this folder
	 */
	private function gradeAtFolder(string $folderId, array $running): ?string {
		$userId = $running['userId'];
		$best = $running['best'];
		try {
			$teamFolder = $this->mapper->findByFolder($folderId);
			foreach ($this->memberMapper->findByTeamFolder(teamFolderId: $teamFolder->getId()) as $membership) {
				if ($this->rules->membershipCovers(membership: $membership, userId: $userId) === false) {
					continue;
				}

				$best = $this->rules->higherGrade(current: $best, candidate: $membership->effectiveGrade());
			}
		} catch (DoesNotExistException) {
			// Not a team folder — keep climbing.
		}

		return $best;
	}//end gradeAtFolder()

	/**
	 * The caller's effective grade on a team folder itself: the highest
	 * grade any membership of it or of an ancestor team folder gives them.
	 * Null when nothing covers them.
	 *
	 * @param TeamFolder $teamFolder The team folder
	 * @param string     $userId     The caller
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-effective-grade-is-the-highest-grade-along-the-ancestor-folder-chain
	 */
	public function gradeOnTeamFolder(TeamFolder $teamFolder, string $userId): ?string {
		$best = null;
		foreach ($this->ancestorTeamFolders(folderId: $teamFolder->getFolderId()) as $ancestor) {
			foreach ($this->grantedGrades(teamFolderId: $ancestor->getId(), userId: $userId) as $grade) {
				$best = $this->rules->higherGrade(current: $best, candidate: $grade);
			}
		}

		return $best;
	}//end gradeOnTeamFolder()

	/**
	 * The grades the memberships of one team folder give the caller right now.
	 *
	 * @param string $teamFolderId The team folder whose memberships are read
	 * @param string $userId       The caller
	 *
	 * @return string[]
	 */
	private function grantedGrades(string $teamFolderId, string $userId): array {
		$grades = [];
		foreach ($this->memberMapper->findByTeamFolder(teamFolderId: $teamFolderId) as $membership) {
			// Past its end date: it grants nothing, even before
			// ExpireSharesJob removes it.
			if ($this->rules->hasExpired(membership: $membership) === false
				&& $this->rules->membershipCovers(membership: $membership, userId: $userId) === true
			) {
				$grades[] = $membership->effectiveGrade();
			}
		}

		return $grades;
	}//end grantedGrades()

	/**
	 * The `manage` membership rows whose managers a membership of this team
	 * folder can reach: the rows of the folder, of its ancestor team folders
	 * and of the team folders nested under it. A row on a parent covers the
	 * nested folders too, so a nested folder's manager counts as well. A row
	 * past its end date still counts, because the owner set that end date and
	 * only the owner may undo it.
	 *
	 * @param TeamFolder $teamFolder The team folder
	 *
	 * @return TeamFolderMember[]
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	private function manageRows(TeamFolder $teamFolder): array {
		$teamFolders = [];
		foreach ($this->ancestorTeamFolders(folderId: $teamFolder->getFolderId()) as $ancestor) {
			$teamFolders[$ancestor->getId()] = $ancestor;
		}

		foreach ($this->folderMapper->getSubtreeIds($teamFolder->getFolderId()) as $folderId) {
			try {
				$nested = $this->mapper->findByFolder(folderId: (string)$folderId);
			} catch (DoesNotExistException) {
				continue;
			}

			$teamFolders[$nested->getId()] = $nested;
		}

		$rows = [];
		foreach ($teamFolders as $candidate) {
			$rows[] = array_filter(
				$this->memberMapper->findByTeamFolder(teamFolderId: $candidate->getId()),
				static fn (TeamFolderMember $membership): bool => $membership->effectiveGrade() === 'manage'
			);
		}

		return array_merge(...$rows);
	}//end manageRows()

	/**
	 * The managers of a team folder: every user other than the owner whom a
	 * `manage` row of it, of an ancestor team folder or of a team folder nested
	 * under it covers.
	 *
	 * @param TeamFolder $teamFolder The team folder
	 *
	 * @return string[] User IDs
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function managersOf(TeamFolder $teamFolder): array {
		return $this->rules->managersFrom(manageRows: $this->manageRows(teamFolder: $teamFolder), ownerId: $teamFolder->getOwnerId());
	}//end managersOf()

	/**
	 * Whether a membership covers one of the given users, or may come to cover
	 * them without the owner: a user membership of one of them, or a group one
	 * of them is in or is a subadmin of (a subadmin can add themselves to the
	 * group). Membership is read through `isInGroup()`, as the read side does.
	 *
	 * @param string   $memberType The membership's member type (`user`|`group`)
	 * @param string   $memberId   The membership's user or group ID
	 * @param string[] $userIds    The users to look for
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function mayCoverAnyOf(string $memberType, string $memberId, array $userIds): bool {
		if ($memberType === 'user') {
			return $this->rules->isUserAmong(userId: $memberId, userIds: $userIds);
		}

		if ($memberType !== 'group') {
			return false;
		}

		return $this->rules->hasMemberAmong(groupId: $memberId, userIds: $userIds)
			|| $this->rules->hasSubAdminAmong(groupId: $memberId, userIds: $userIds);
	}//end mayCoverAnyOf()

	/**
	 * Keep every manager's access with the owner: a caller who is not the
	 * owner may not add or change a membership that covers a manager, the
	 * caller included, or may come to cover one without the owner (a group a
	 * manager is a subadmin of). Grants are unioned, so any such membership
	 * without the owner's use-only flag or end date would let a manager keep
	 * the folder past the end the owner set.
	 *
	 * @param TeamFolder $teamFolder The team folder
	 * @param string     $memberType The membership's member type (`user`|`group`)
	 * @param string     $memberId   The membership's user or group ID
	 * @param string     $userId     The caller
	 *
	 * @return void
	 *
	 * @throws OwnerOnlyException When the membership covers a manager and the caller is not the owner
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function assertCoversNoManager(
		TeamFolder $teamFolder,
		string $memberType,
		string $memberId,
		string $userId,
	): void {
		if ($teamFolder->getOwnerId() === $userId) {
			return;
		}

		if ($this->coversAManager(teamFolder: $teamFolder, memberType: $memberType, memberId: $memberId) === true) {
			throw new OwnerOnlyException(message: 'Only the owner can add or change a membership that covers a manager');
		}
	}//end assertCoversNoManager()

	/**
	 * Whether a membership covers a manager of the team folder, or may come to
	 * cover one without the owner; such a membership is the owner's to set.
	 *
	 * @param TeamFolder $teamFolder The team folder
	 * @param string     $memberType The membership's member type (`user`|`group`)
	 * @param string     $memberId   The membership's user or group ID
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	private function coversAManager(TeamFolder $teamFolder, string $memberType, string $memberId): bool {
		$manageRows = $this->manageRows(teamFolder: $teamFolder);
		if ($memberType === 'user') {
			// One user: ask each `manage` row whether it covers them, so no
			// group is expanded. The owner is never a member row (see
			// TeamFolderMembershipResolver::assertMemberAddable()).
			foreach ($manageRows as $membership) {
				if ($this->rules->rowNamesUser(membership: $membership, userId: $memberId) === true) {
					return true;
				}
			}

			return false;
		}

		$managers = $this->rules->managersFrom(manageRows: $manageRows, ownerId: $teamFolder->getOwnerId());

		return $this->mayCoverAnyOf(memberType: $memberType, memberId: $memberId, userIds: $managers);
	}//end coversAManager()

	/**
	 * The ids of the membership rows a caller who is not the owner may not
	 * change: every `manage` row and every row that covers a manager, or may
	 * come to cover one. The browser greys out their controls; the server
	 * refuses the change either way. Empty for the owner. The managers are
	 * worked out once for the whole list.
	 *
	 * @param TeamFolder              $teamFolder The team folder
	 * @param array<TeamFolderMember> $members    Its membership rows
	 * @param string                  $userId     The caller
	 *
	 * @return string[]
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function ownerOnlyMemberIds(TeamFolder $teamFolder, array $members, string $userId): array {
		if ($teamFolder->getOwnerId() === $userId || $members === []) {
			return [];
		}

		$managers = $this->managersOf(teamFolder: $teamFolder);
		$ids = [];
		foreach ($members as $member) {
			if ($member->effectiveGrade() === 'manage'
				|| $this->mayCoverAnyOf(
					memberType: $member->getMemberType(),
					memberId: $member->getMemberId(),
					userIds: $managers
				) === true
			) {
				$ids[] = (string)$member->getId();
			}
		}

		return $ids;
	}//end ownerOnlyMemberIds()

	/**
	 * Load a team folder the caller may manage: its owner, or a member whose
	 * effective grade on it is `manage` (sharing-team-folder-manager-role D2).
	 *
	 * @param string $teamFolderId The TeamFolder UUID
	 * @param string $userId       The caller
	 *
	 * @return TeamFolder
	 *
	 * @throws InvalidArgumentException When missing or the caller may not manage it
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-managers-keep-the-membership-current
	 */
	public function loadManageableTeamFolder(string $teamFolderId, string $userId): TeamFolder {
		try {
			$teamFolder = $this->mapper->findById(id: $teamFolderId);
		} catch (DoesNotExistException) {
			throw new InvalidArgumentException(message: 'Team folder not found');
		}

		if ($teamFolder->getOwnerId() !== $userId
			&& $this->gradeOnTeamFolder(teamFolder: $teamFolder, userId: $userId) !== 'manage'
		) {
			// A viewer or an editor: forbidden, not a bad request
			// (folder-permission-grades, "Non-owner cannot change a grade").
			throw new ManagerOnlyException(message: 'Not authorized to manage this team folder');
		}

		return $teamFolder;
	}//end loadManageableTeamFolder()

	/**
	 * Every team-folder membership along a secret's folder ancestor chain
	 * that covers a user, directly or through a group. These are the
	 * team-folder grants ShareRestrictionResolver combines.
	 *
	 * @param Secret $secret The SOURCE secret
	 * @param string $userId The candidate user
	 *
	 * @return array<int,TeamFolderMember>
	 *
	 * @spec openspec/specs/use-only-shares/spec.md#requirement-owners-can-share-a-secret-as-use-only
	 */
	public function coveringMemberships(Secret $secret, string $userId): array {
		$folderId = $secret->getFolderId();
		if ($folderId === null || $folderId === '') {
			return [];
		}

		$covering = [];
		foreach ($this->ancestorTeamFolders(folderId: $folderId) as $teamFolder) {
			$covering[] = array_filter(
				$this->memberMapper->findByTeamFolder(teamFolderId: $teamFolder->getId()),
				fn (TeamFolderMember $membership): bool => $this->rules->membershipCovers(membership: $membership, userId: $userId) === true
			);
		}

		return array_merge(...$covering);
	}//end coveringMemberships()

	/**
	 * Describe a team folder for the API (folder name resolved; members
	 * included for the owner view only).
	 *
	 * @param TeamFolder $teamFolder The team folder
	 * @param bool $includeMembers Whether to include the member list
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#4.1
	 */
	private function describe(TeamFolder $teamFolder, bool $includeMembers): array {
		$folderName = '';
		try {
			$folderName = $this->folderMapper->findById($teamFolder->getFolderId())->getName();
		} catch (DoesNotExistException) {
			// Folder vanished — describe with an empty name.
		}

		$data = [
			'id' => $teamFolder->getId(),
			'folderId' => $teamFolder->getFolderId(),
			'folderName' => $folderName,
			'ownerId' => $teamFolder->getOwnerId(),
			'createdAt' => $teamFolder->getCreatedAt()?->format('c'),
		];

		if ($includeMembers === true) {
			$data['members'] = $this->memberMapper->findByTeamFolder(teamFolderId: $teamFolder->getId());
		}

		return $data;
	}//end describe()

	/**
	 * Walk a folder's ancestor chain (including itself) and collect every
	 * attached TeamFolder, nearest first.
	 *
	 * @param string $folderId The starting Folder UUID
	 *
	 * @return array<int,TeamFolder>
	 *
	 * @spec openspec/changes/team-folder-sharing/tasks.md#2.3
	 * @spec openspec/specs/vault-policies/spec.md#requirement-work-logins-are-kept-in-team-folders
	 */
	public function ancestorTeamFolders(string $folderId): array {
		$found = [];
		$current = $folderId;
		$guard = 0;
		while ($this->rules->isChainLink(folderId: $current, hopsLeft: (100 - $guard)) === true) {
			++$guard;
			$teamFolder = $this->teamFolderAt(folderId: $current);
			if ($teamFolder !== null) {
				$found[] = $teamFolder;
			}

			$current = $this->parentFolderId(folderId: $current);
		}

		return $found;
	}//end ancestorTeamFolders()

	/**
	 * The team folder shared at one folder, or null when that level is not shared.
	 *
	 * @param string $folderId The folder
	 *
	 * @return TeamFolder|null
	 */
	private function teamFolderAt(string $folderId): ?TeamFolder {
		try {
			return $this->mapper->findByFolder(folderId: $folderId);
		} catch (DoesNotExistException) {
			return null;
		}
	}//end teamFolderAt()
}//end class
