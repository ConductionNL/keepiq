<?php

/**
 * Unit tests for the grade and membership rules of the team-folder read side.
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

use DateTime;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Service\TeamFolderGradeRules;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCP\Group\ISubAdmin;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The rules answer from the row and the group manager alone.
 */
#[CoversClass(TeamFolderGradeRules::class)]
#[UsesClass(TeamFolderMember::class)]
class TeamFolderGradeRulesTest extends TestCase {
	private IGroupManager&MockObject $groupManager;

	private ISubAdmin&MockObject $subAdmin;

	private TeamFolderMembershipResolver&MockObject $memberships;

	private TeamFolderGradeRules $rules;

	protected function setUp(): void {
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->subAdmin = $this->createMock(ISubAdmin::class);
		$this->memberships = $this->createMock(TeamFolderMembershipResolver::class);
		$this->rules = new TeamFolderGradeRules($this->groupManager, $this->subAdmin, $this->memberships);
	}

	private function row(string $type, string $id): TeamFolderMember {
		$row = new TeamFolderMember();
		$row->setMemberType($type);
		$row->setMemberId($id);

		return $row;
	}

	public function testChainStopsAtEmptyFolderAndAtTheHopLimit(): void {
		$this->assertTrue($this->rules->isChainLink(folderId: 'f1', hops: 0, limit: 50));
		$this->assertFalse($this->rules->isChainLink(folderId: null, hops: 0, limit: 50));
		$this->assertFalse($this->rules->isChainLink(folderId: '', hops: 0, limit: 50));
		$this->assertFalse($this->rules->isChainLink(folderId: 'f1', hops: 50, limit: 50));
	}

	public function testHigherGradeRanksReadWriteManage(): void {
		$this->assertSame('read', $this->rules->higherGrade(current: null, candidate: 'read'));
		$this->assertSame('write', $this->rules->higherGrade(current: 'read', candidate: 'write'));
		$this->assertSame('manage', $this->rules->higherGrade(current: 'write', candidate: 'manage'));
		$this->assertSame('manage', $this->rules->higherGrade(current: 'manage', candidate: 'read'));
	}

	public function testRowHasExpiredOnlyPastItsEndDate(): void {
		$row = $this->row('user', 'alice');
		$this->assertFalse($this->rules->hasExpired($row));

		$row->setExpiresAt(new DateTime('-1 day'));
		$this->assertTrue($this->rules->hasExpired($row));

		$row->setExpiresAt(new DateTime('+1 day'));
		$this->assertFalse($this->rules->hasExpired($row));
	}

	public function testUserIsAmongIgnoresCase(): void {
		$this->assertTrue($this->rules->isUserAmong(userId: 'Alice', userIds: ['bob', 'ALICE']));
		$this->assertFalse($this->rules->isUserAmong(userId: 'carol', userIds: ['bob', 'alice']));
		$this->assertFalse($this->rules->isUserAmong(userId: 'carol', userIds: []));
	}

	public function testMembershipCoversUserDirectlyOrThroughGroup(): void {
		$this->groupManager->method('isInGroup')->willReturnCallback(
			static fn (string $user, string $group): bool => $user === 'alice' && $group === 'staff'
		);

		$this->assertTrue($this->rules->membershipCovers($this->row('user', 'alice'), 'alice'));
		$this->assertFalse($this->rules->membershipCovers($this->row('user', 'bob'), 'alice'));
		$this->assertTrue($this->rules->membershipCovers($this->row('group', 'staff'), 'alice'));
		$this->assertFalse($this->rules->membershipCovers($this->row('group', 'staff'), 'bob'));
		$this->assertFalse($this->rules->membershipCovers($this->row('circle', 'x'), 'alice'));
	}

	public function testRowNamesUserMatchesCaseInsensitivelyOrByGroup(): void {
		$this->groupManager->method('isInGroup')->willReturnCallback(
			static fn (string $user, string $group): bool => $user === 'alice' && $group === 'staff'
		);

		$this->assertTrue($this->rules->rowNamesUser($this->row('user', 'Alice'), 'alice'));
		$this->assertFalse($this->rules->rowNamesUser($this->row('user', 'bob'), 'alice'));
		$this->assertTrue($this->rules->rowNamesUser($this->row('group', 'staff'), 'alice'));
		$this->assertFalse($this->rules->rowNamesUser($this->row('group', 'staff'), 'bob'));
		$this->assertFalse($this->rules->rowNamesUser($this->row('circle', 'x'), 'alice'));
	}

	public function testHasMemberAmongFindsAUserInTheGroup(): void {
		$this->groupManager->method('isInGroup')->willReturnCallback(
			static fn (string $user, string $group): bool => $user === 'bob' && $group === 'staff'
		);

		$this->assertTrue($this->rules->hasMemberAmong(groupId: 'staff', userIds: ['alice', 'bob']));
		$this->assertFalse($this->rules->hasMemberAmong(groupId: 'staff', userIds: ['alice']));
		$this->assertFalse($this->rules->hasMemberAmong(groupId: 'staff', userIds: []));
	}

	public function testHasSubAdminAmongReadsTheGroupsSubadmins(): void {
		$group = $this->createMock(IGroup::class);
		$this->groupManager->method('get')->willReturnCallback(
			static fn (string $id): ?IGroup => $id === 'staff' ? $group : null
		);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('Bob');
		$this->subAdmin->method('getGroupsSubAdmins')->willReturn([$user]);

		$this->assertTrue($this->rules->hasSubAdminAmong(groupId: 'staff', userIds: ['bob']));
		$this->assertFalse($this->rules->hasSubAdminAmong(groupId: 'staff', userIds: ['alice']));
		$this->assertFalse($this->rules->hasSubAdminAmong(groupId: 'gone', userIds: ['bob']));
	}

	public function testManagersFromExpandsRowsAndLeavesTheOwnerOut(): void {
		$this->memberships->method('expandMember')->willReturnCallback(
			static fn (string $memberType, string $memberId): array => $memberType === 'group' ? ['bob', 'Owner'] : [$memberId]
		);

		$managers = $this->rules->managersFrom(
			manageRows: [$this->row('user', 'alice'), $this->row('group', 'staff'), $this->row('user', 'bob')],
			ownerId: 'owner'
		);

		$this->assertSame(['alice', 'bob'], $managers);
		$this->assertSame([], $this->rules->managersFrom(manageRows: [], ownerId: 'owner'));
	}
}
