<?php

/**
 * Keepiq AccountTeamFolderCleanupTest
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Service\AccountTeamFolderCleanup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * The team-folder step of the account-deletion cascade.
 */
#[CoversClass(AccountTeamFolderCleanup::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[UsesClass(TeamFolder::class)]
#[UsesClass(TeamFolderMember::class)]
final class AccountTeamFolderCleanupTest extends TestCase {
	/**
	 * Every team folder the user owned goes with its member rows, and the user's memberships elsewhere go too.
	 *
	 * @return void
	 */
	public function testTheOwnedFoldersTheirMembersAndTheUsersMembershipsAreRemoved(): void {
		$first  = new TeamFolder();
		$first->setId('folder-1');
		$second = new TeamFolder();
		$second->setId('folder-2');
		$membership = new TeamFolderMember();

		$folders = $this->createMock(TeamFolderMapper::class);
		$folders->expects($this->once())->method('findByOwner')->with(ownerId: 'alice')->willReturn([$first, $second]);
		$folders->expects($this->exactly(2))->method('delete');

		$members = $this->createMock(TeamFolderMemberMapper::class);
		$members->expects($this->exactly(2))->method('deleteByTeamFolder')
			->willReturnCallback(function (string $teamFolderId): void {
				$this->assertContains($teamFolderId, ['folder-1', 'folder-2']);
			});
		$members->expects($this->once())->method('findUserMemberships')->with(userId: 'alice')->willReturn([$membership]);
		$members->expects($this->once())->method('delete')->with(entity: $membership);

		$count = (new AccountTeamFolderCleanup(teamFolderMapper: $folders, memberMapper: $members))->removeFor(userId: 'alice');

		$this->assertSame(2, $count);
	}//end testTheOwnedFoldersTheirMembersAndTheUsersMembershipsAreRemoved()

	/**
	 * A user without team folders or memberships removes nothing.
	 *
	 * @return void
	 */
	public function testAUserWithoutTeamFoldersRemovesNothing(): void {
		$folders = $this->createMock(TeamFolderMapper::class);
		$folders->method('findByOwner')->willReturn([]);
		$folders->expects($this->never())->method('delete');
		$members = $this->createMock(TeamFolderMemberMapper::class);
		$members->method('findUserMemberships')->willReturn([]);
		$members->expects($this->never())->method('delete');

		$this->assertSame(0, (new AccountTeamFolderCleanup(teamFolderMapper: $folders, memberMapper: $members))->removeFor(userId: 'bob'));
	}//end testAUserWithoutTeamFoldersRemovesNothing()
}//end class
