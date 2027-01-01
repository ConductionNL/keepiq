<?php

/**
 * Unit tests for the edges of the team-folder read side: vanished rows and
 * folders, member listings, covering memberships and manager coverage.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRowWindow;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Service\TeamFolderGradeRules;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Group\ISubAdmin;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Team-folder lookups degrade to "nothing" when a row or folder vanished.
 */
#[CoversClass(TeamFolderQueryService::class)]
#[UsesClass(Folder::class)]
#[UsesClass(Secret::class)]
#[UsesClass(SecretRowWindow::class)]
#[UsesClass(TeamFolder::class)]
#[UsesClass(TeamFolderMember::class)]
#[UsesClass(TeamFolderGradeRules::class)]
#[AllowMockObjectsWithoutExpectations]
class TeamFolderQueryEdgesTest extends TestCase {
	/**
	 * Folder parent ids by folder id; a missing id has vanished.
	 *
	 * @var array<string,string|null>
	 */
	private array $folders = ['root' => null, 'child' => 'root', 'plain' => 'root'];

	/**
	 * Team folders by id.
	 *
	 * @var array<string,TeamFolder>
	 */
	private array $teamFolders = [];

	/**
	 * Membership rows by team-folder id.
	 *
	 * @var array<string,list<TeamFolderMember>>
	 */
	private array $rows = [];

	/**
	 * Secrets by id.
	 *
	 * @var array<string,Secret>
	 */
	private array $secrets = [];

	/**
	 * Subadmins of the known groups, by group id.
	 *
	 * @var array<string,list<string>>
	 */
	private array $subAdmins = ['crew' => ['dora']];

	/**
	 * Build the service over the in-memory state.
	 *
	 * @return TeamFolderQueryService
	 */
	private function service(): TeamFolderQueryService {
		$mapper = $this->createMock(TeamFolderMapper::class);
		$mapper->method('findById')->willReturnCallback(
			fn (string $id): TeamFolder => $this->teamFolders[$id] ?? throw new DoesNotExistException('gone')
		);
		$mapper->method('findByOwner')->willReturnCallback(
			fn (string $ownerId): array => array_values(
				array_filter($this->teamFolders, static fn (TeamFolder $tf): bool => $tf->getOwnerId() === $ownerId)
			)
		);
		$mapper->method('findByFolder')->willReturnCallback(
			function (string $folderId): TeamFolder {
				foreach ($this->teamFolders as $teamFolder) {
					if ($teamFolder->getFolderId() === $folderId) {
						return $teamFolder;
					}
				}

				throw new DoesNotExistException('not shared');
			}
		);
		$members = $this->createMock(TeamFolderMemberMapper::class);
		$members->method('findByTeamFolder')->willReturnCallback(
			fn (string $teamFolderId): array => $this->rows[$teamFolderId] ?? []
		);
		$folders = $this->createMock(FolderMapper::class);
		$folders->method('findById')->willReturnCallback(
			function (string $id): Folder {
				if (array_key_exists($id, $this->folders) === false) {
					throw new DoesNotExistException('vanished');
				}

				$folder = new Folder();
				$folder->setId($id);
				$folder->setName('Name of ' . $id);
				$folder->setParentId($this->folders[$id]);
				return $folder;
			}
		);
		$folders->method('getSubtreeIds')->willReturnCallback(
			fn (string $folderId): array => array_merge(
				[$folderId],
				array_keys(array_filter($this->folders, static fn (?string $parent): bool => $parent === $folderId))
			)
		);
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->method('findById')->willReturnCallback(
			fn (string $id): Secret => $this->secrets[$id] ?? throw new DoesNotExistException('gone')
		);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(
			static fn (string $uid, string $gid): bool => $gid === 'crew' && $uid === 'bob'
		);
		$groups->method('get')->willReturnCallback(
			function (string $gid): ?IGroup {
				if (isset($this->subAdmins[$gid]) === false) {
					return null;
				}

				$group = $this->createMock(IGroup::class);
				$group->method('getGID')->willReturn($gid);
				return $group;
			}
		);
		$subAdmin = $this->createMock(ISubAdmin::class);
		$subAdmin->method('getGroupsSubAdmins')->willReturnCallback(
			fn (IGroup $group): array => array_map(
				function (string $uid): IUser {
					$user = $this->createMock(IUser::class);
					$user->method('getUID')->willReturn($uid);
					return $user;
				},
				$this->subAdmins[$group->getGID()]
			)
		);
		$resolver = $this->createMock(TeamFolderMembershipResolver::class);
		$resolver->method('expandMember')->willReturnCallback(
			static fn (string $memberType, string $memberId): array => $memberType === 'user' ? [$memberId] : ['bob']
		);
		$resolver->method('membershipRowsForUser')->willReturn([]);

		return new TeamFolderQueryService(
			mapper: $mapper,
			memberMapper: $members,
			folderMapper: $folders,
			secretMapper: $secrets,
			groupManager: $groups,
			memberships: $resolver,
			subAdmin: $subAdmin,
		);
	}//end service()

	/**
	 * Add a team folder on a folder.
	 *
	 * @param string $id       The team-folder id
	 * @param string $folderId The shared folder
	 * @param string $owner    The owner
	 *
	 * @return TeamFolder
	 */
	private function teamFolder(string $id, string $folderId, string $owner = 'owner'): TeamFolder {
		$teamFolder = new TeamFolder();
		$teamFolder->setId($id);
		$teamFolder->setFolderId($folderId);
		$teamFolder->setOwnerId($owner);
		$this->teamFolders[$id] = $teamFolder;
		return $teamFolder;
	}//end teamFolder()

	/**
	 * Add a membership row.
	 *
	 * @param string $teamFolderId The team-folder id
	 * @param string $who          "<type>:<id>:<grade>"
	 *
	 * @return TeamFolderMember
	 */
	private function row(string $teamFolderId, string $who): TeamFolderMember {
		[$type, $id, $grade] = explode(':', $who);
		$row = new TeamFolderMember();
		$row->setId('m-' . $teamFolderId . '-' . $id);
		$row->setTeamFolderId($teamFolderId);
		$row->setMemberType($type);
		$row->setMemberId($id);
		$row->setGrade($grade);
		$this->rows[$teamFolderId][] = $row;
		return $row;
	}//end row()

	/**
	 * A secret in a folder.
	 *
	 * @param string      $id       The secret id
	 * @param string|null $folderId The folder, null for none
	 *
	 * @return Secret
	 */
	private function secret(string $id, ?string $folderId): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setOwnerId('owner');
		$secret->setFolderId($folderId);
		$this->secrets[$id] = $secret;
		return $secret;
	}//end secret()

	/**
	 * The member list is for the owner and managers only; a vanished team
	 * folder lists nothing.
	 *
	 * @return void
	 */
	public function testListMembersIsForTheOwnerAndManagers(): void {
		$this->teamFolder(id: 'tf', folderId: 'root');
		$read = $this->row(teamFolderId: 'tf', who: 'user:reader:read');
		$manage = $this->row(teamFolderId: 'tf', who: 'user:boss:manage');
		$service = $this->service();

		$this->assertSame([], $service->listMembers(teamFolderId: 'gone', userId: 'owner'));
		$this->assertSame([$read, $manage], $service->listMembers(teamFolderId: 'tf', userId: 'owner'));
		$this->assertSame([$read, $manage], $service->listMembers(teamFolderId: 'tf', userId: 'boss'));
		$this->assertSame([], $service->listMembers(teamFolderId: 'tf', userId: 'reader'));
	}//end testListMembersIsForTheOwnerAndManagers()

	/**
	 * A vanished secret or one outside any folder has no recipients.
	 *
	 * @return void
	 */
	public function testResolveRecipientsOfAVanishedOrUnfiledSecret(): void {
		$this->secret(id: 'loose', folderId: null);
		$this->secret(id: 'blank', folderId: '');
		$service = $this->service();

		$this->assertSame([], $service->resolveRecipients(secretId: 'gone'));
		$this->assertSame([], $service->resolveRecipients(secretId: 'loose'));
		$this->assertSame([], $service->resolveRecipients(secretId: 'blank'));
	}//end testResolveRecipientsOfAVanishedOrUnfiledSecret()

	/**
	 * The grade climbs past a plain folder to a shared ancestor, and stops
	 * at a vanished folder.
	 *
	 * @return void
	 */
	public function testResolveGradeClimbsPastPlainAndStopsAtVanishedFolders(): void {
		$this->teamFolder(id: 'tf', folderId: 'root');
		$this->row(teamFolderId: 'tf', who: 'user:alice:write');
		$this->row(teamFolderId: 'tf', who: 'link:alice:manage');
		$service = $this->service();

		$this->assertSame('write', $service->resolveGrade(secret: $this->secret(id: 's1', folderId: 'child'), userId: 'alice'));
		$this->assertNull($service->resolveGrade(secret: $this->secret(id: 's2', folderId: 'child'), userId: 'carol'));
		$this->assertNull($service->resolveGrade(secret: $this->secret(id: 's3', folderId: 'vanished'), userId: 'alice'));
	}//end testResolveGradeClimbsPastPlainAndStopsAtVanishedFolders()

	/**
	 * The ancestor walk stops at a vanished folder.
	 *
	 * @return void
	 */
	public function testAncestorWalkStopsAtAVanishedFolder(): void {
		$vanishedShare = $this->teamFolder(id: 'tf-v', folderId: 'vanished');
		$this->teamFolder(id: 'tf', folderId: 'root');
		$service = $this->service();

		$this->assertSame([$vanishedShare], $service->ancestorTeamFolders(folderId: 'vanished'));
		$this->assertSame([$this->teamFolders['tf']], $service->ancestorTeamFolders(folderId: 'child'));
	}//end testAncestorWalkStopsAtAVanishedFolder()

	/**
	 * Managers come from the team folder and nested team folders; a plain
	 * nested folder adds nothing, and the owner is never a manager.
	 *
	 * @return void
	 */
	public function testManagersOfSkipPlainNestedFolders(): void {
		$root = $this->teamFolder(id: 'tf', folderId: 'root');
		$this->teamFolder(id: 'tf-child', folderId: 'child');
		$this->row(teamFolderId: 'tf', who: 'user:boss:manage');
		$this->row(teamFolderId: 'tf', who: 'user:Owner:manage');
		$this->row(teamFolderId: 'tf', who: 'user:reader:read');
		$this->row(teamFolderId: 'tf-child', who: 'user:sub:manage');

		$this->assertSame(['boss', 'sub'], $this->service()->managersOf(teamFolder: $root));
	}//end testManagersOfSkipPlainNestedFolders()

	/**
	 * A user member covers a matching user case-insensitively; an unknown
	 * member type or a vanished group covers no one.
	 *
	 * @return void
	 */
	public function testMayCoverAnyOf(): void {
		$service = $this->service();

		$this->assertTrue($service->mayCoverAnyOf(memberType: 'user', memberId: 'Boss', userIds: ['x', 'boss']));
		$this->assertFalse($service->mayCoverAnyOf(memberType: 'user', memberId: 'boss', userIds: ['x']));
		$this->assertFalse($service->mayCoverAnyOf(memberType: 'link', memberId: 'boss', userIds: ['boss']));
		$this->assertTrue($service->mayCoverAnyOf(memberType: 'group', memberId: 'crew', userIds: ['bob']));
		$this->assertTrue($service->mayCoverAnyOf(memberType: 'group', memberId: 'crew', userIds: ['Dora']));
		$this->assertFalse($service->mayCoverAnyOf(memberType: 'group', memberId: 'crew', userIds: ['eve']));
		$this->assertFalse($service->mayCoverAnyOf(memberType: 'group', memberId: 'ghosts', userIds: ['eve']));
	}//end testMayCoverAnyOf()

	/**
	 * The owner, and a list without members, has no owner-only rows.
	 *
	 * @return void
	 */
	public function testOwnerOnlyMemberIdsAreEmptyForTheOwnerOrNoMembers(): void {
		$teamFolder = $this->teamFolder(id: 'tf', folderId: 'root');
		$row = $this->row(teamFolderId: 'tf', who: 'user:boss:manage');
		$service = $this->service();

		$this->assertSame([], $service->ownerOnlyMemberIds(teamFolder: $teamFolder, members: [$row], userId: 'owner'));
		$this->assertSame([], $service->ownerOnlyMemberIds(teamFolder: $teamFolder, members: [], userId: 'boss'));
		$this->assertSame(['m-tf-boss'], $service->ownerOnlyMemberIds(teamFolder: $teamFolder, members: [$row], userId: 'other'));
	}//end testOwnerOnlyMemberIdsAreEmptyForTheOwnerOrNoMembers()

	/**
	 * A vanished team folder cannot be managed.
	 *
	 * @return void
	 */
	public function testLoadManageableTeamFolderRefusesAVanishedOne(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Team folder not found');

		$this->service()->loadManageableTeamFolder(teamFolderId: 'gone', userId: 'owner');
	}//end testLoadManageableTeamFolderRefusesAVanishedOne()

	/**
	 * The covering memberships are the user and group rows along the
	 * ancestor chain that cover the user; an unfiled secret has none.
	 *
	 * @return void
	 */
	public function testCoveringMemberships(): void {
		$this->teamFolder(id: 'tf', folderId: 'root');
		$this->teamFolder(id: 'tf-child', folderId: 'child');
		$userRow = $this->row(teamFolderId: 'tf', who: 'user:bob:read');
		$this->row(teamFolderId: 'tf', who: 'user:carol:write');
		$groupRow = $this->row(teamFolderId: 'tf-child', who: 'group:crew:write');
		$this->row(teamFolderId: 'tf-child', who: 'link:bob:manage');
		$service = $this->service();

		$this->assertSame([], $service->coveringMemberships(secret: $this->secret(id: 'loose', folderId: null), userId: 'bob'));
		$this->assertSame(
			[$groupRow, $userRow],
			$service->coveringMemberships(secret: $this->secret(id: 's', folderId: 'child'), userId: 'bob')
		);
	}//end testCoveringMemberships()

	/**
	 * A team folder whose folder vanished is listed with an empty name.
	 *
	 * @return void
	 */
	public function testAVanishedFolderIsDescribedWithAnEmptyName(): void {
		$this->teamFolder(id: 'tf', folderId: 'vanished');

		$listing = $this->service()->listForUser(userId: 'owner');

		$this->assertCount(1, $listing['owned']);
		$this->assertSame('', $listing['owned'][0]['folderName']);
		$this->assertSame('tf', $listing['owned'][0]['id']);
	}//end testAVanishedFolderIsDescribedWithAnEmptyName()
}//end class
