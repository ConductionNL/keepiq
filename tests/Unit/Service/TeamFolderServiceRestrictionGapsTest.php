<?php

/**
 * TeamFolderService: a grade change with the restriction resolver wired
 * recomputes the copies of every user the membership covers.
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

use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Service\GradeChange;
use OCA\Keepiq\Service\JudgedShareRows;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\ShareRestriction;
use OCA\Keepiq\Service\ShareRestrictionResolver;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\TeamFolderAuditor;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCA\Keepiq\Service\TeamFolderOffboardingService;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\TeamFolderService;
use OCA\Keepiq\Service\TeamFolderShareService;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TeamFolderService::class)]
#[UsesClass(ShareTarget::class)]
#[UsesClass(TeamFolder::class)]
#[UsesClass(TeamFolderMember::class)]
#[UsesClass(StringPrimaryKey::class)]
#[UsesClass(JudgedShareRows::class)]
#[UsesClass(ShareRestriction::class)]
#[UsesClass(GradeChange::class)]
class TeamFolderServiceRestrictionGapsTest extends TestCase {

	/**
	 * Every user a group membership covers has their copies resolved.
	 *
	 * @return void
	 */
	public function testAGradeChangeResolvesTheCopiesOfEveryCoveredUser(): void {
		$teamFolder = new TeamFolder();
		$teamFolder->setId('tf-1');
		$teamFolder->setOwnerId('alice');

		$member = new TeamFolderMember();
		$member->setId('m-1');
		$member->setTeamFolderId('tf-1');
		$member->setMemberType('group');
		$member->setMemberId('staff');
		$member->setGrade('read');

		$queries = $this->createMock(originalClassName: TeamFolderQueryService::class);
		$queries->method('loadManageableTeamFolder')->willReturn($teamFolder);

		$memberMapper = $this->createMock(originalClassName: TeamFolderMemberMapper::class);
		$memberMapper->method('findById')->willReturn($member);
		$memberMapper->method('update')->willReturnArgument(0);

		$memberships = $this->createMock(originalClassName: TeamFolderMembershipResolver::class);
		$memberships->expects($this->once())->method('expandMember')
			->with('group', 'staff')
			->willReturn(['bob', 'carol']);

		$rows = [];
		foreach (['bob', 'carol'] as $userId) {
			$row = new ShareTarget();
			$row->setId('target-' . $userId);
			$rows[$userId] = [$row];
		}

		$rowJudge = $this->createMock(originalClassName: ShareRowJudge::class);
		$rowJudge->expects($this->exactly(count: 2))->method('rowsOfTarget')->willReturnCallback(
			static fn (string $targetUserId): JudgedShareRows => new JudgedShareRows(rows: $rows[$targetUserId], judge: static fn (): ?string => null)
		);

		$resolved = [];
		$restrictions = $this->createMock(originalClassName: ShareRestrictionResolver::class);
		$restrictions->expects($this->exactly(count: 2))->method('resolveTargets')->willReturnCallback(
			static function (array $targets) use (&$resolved): int {
				$resolved[] = $targets[0]->getId();
				return 1;
			}
		);

		$service = new TeamFolderService(
			mapper: $this->createMock(originalClassName: TeamFolderMapper::class),
			memberMapper: $memberMapper,
			queries: $queries,
			memberships: $memberships,
			shares: $this->createMock(originalClassName: TeamFolderShareService::class),
			offboarding: $this->createMock(originalClassName: TeamFolderOffboardingService::class),
			audit: $this->createMock(originalClassName: TeamFolderAuditor::class),
			notificationService: $this->createMock(originalClassName: NotificationService::class),
			db: $this->createMock(originalClassName: IDBConnection::class),
			rowJudge: $rowJudge,
			restrictions: $restrictions,
		);

		$result = $service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'm-1', change: new GradeChange(grade: 'write'), ownerId: 'alice');

		$this->assertSame(expected: 'write', actual: $result->getGrade());
		$this->assertSame(expected: ['target-bob', 'target-carol'], actual: $resolved);
	}//end testAGradeChangeResolvesTheCopiesOfEveryCoveredUser()
}//end class
