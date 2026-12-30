<?php

/**
 * Unit tests for PassworkTeamFolderCheck, which refuses a team folder the sync owner cannot fill.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Passwork
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\Passwork;

use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Service\Passwork\PassworkTeamFolderCheck;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tests for PassworkTeamFolderCheck.
 */
#[AllowMockObjectsWithoutExpectations]
class PassworkTeamFolderCheckTest extends TestCase {

	/**
	 * Team folders.
	 *
	 * @var TeamFolderMapper&MockObject
	 */
	private TeamFolderMapper&MockObject $teamFolders;

	/**
	 * The caller's grade on a team folder.
	 *
	 * @var TeamFolderQueryService&MockObject
	 */
	private TeamFolderQueryService&MockObject $grades;

	/**
	 * The check under test.
	 *
	 * @var PassworkTeamFolderCheck
	 */
	private PassworkTeamFolderCheck $check;

	/**
	 * Set up the mocks and the check.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->teamFolders = $this->createMock(type: TeamFolderMapper::class);
		$this->grades      = $this->createMock(type: TeamFolderQueryService::class);
		$this->check       = new PassworkTeamFolderCheck(teamFolders: $this->teamFolders, grades: $this->grades);
	}//end setUp()

	/**
	 * An unknown team folder is refused with 404.
	 *
	 * @return void
	 */
	public function testUnknownFolderIsRefusedWith404(): void {
		$this->teamFolders->method('findById')->willThrowException(new DoesNotExistException(msg: 'gone'));
		$this->grades->expects($this->never())->method('gradeOnTeamFolder');

		try {
			$this->check->assertMayFill(uid: 'alice', teamFolderId: 'tf-1');
			$this->fail(message: 'An unknown team folder must be refused');
		} catch (PassworkSyncException $e) {
			$this->assertSame(expected: 404, actual: $e->getStatus());
			$this->assertSame(expected: 'teamFolderId', actual: $e->getCheck());
		}
	}//end testUnknownFolderIsRefusedWith404()

	/**
	 * The folder's owner may fill it without a grade lookup.
	 *
	 * @return void
	 */
	public function testOwnerMayFill(): void {
		$this->teamFolders->method('findById')->with('tf-1')->willReturn($this->folder(ownerId: 'alice'));
		$this->grades->expects($this->never())->method('gradeOnTeamFolder');

		$this->check->assertMayFill(uid: 'alice', teamFolderId: 'tf-1');
		$this->addToAssertionCount(count: 1);
	}//end testOwnerMayFill()

	/**
	 * Grades that hold a write right.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function writeGrades(): array {
		return [
			'write'  => ['write'],
			'manage' => ['manage'],
		];
	}//end writeGrades()

	/**
	 * A member with a write grade may fill the folder.
	 *
	 * @param string $grade The member's grade
	 *
	 * @return void
	 */
	#[DataProvider('writeGrades')]
	public function testMemberWithWriteGradeMayFill(string $grade): void {
		$folder = $this->folder(ownerId: 'alice');
		$this->teamFolders->method('findById')->willReturn($folder);
		$this->grades->expects($this->once())->method('gradeOnTeamFolder')->with($folder, 'bob')->willReturn($grade);

		$this->check->assertMayFill(uid: 'bob', teamFolderId: 'tf-1');
		$this->addToAssertionCount(count: 1);
	}//end testMemberWithWriteGradeMayFill()

	/**
	 * Grades that do not hold a write right, and no grade at all.
	 *
	 * @return array<string, array{0: string|null}>
	 */
	public static function readGrades(): array {
		return [
			'read'    => ['read'],
			'none'    => [null],
			'unknown' => ['owner'],
		];
	}//end readGrades()

	/**
	 * A member without a write grade, or a stranger, is refused with 403.
	 *
	 * @param string|null $grade The caller's grade
	 *
	 * @return void
	 */
	#[DataProvider('readGrades')]
	public function testCallerWithoutWriteGradeIsRefusedWith403(?string $grade): void {
		$this->teamFolders->method('findById')->willReturn($this->folder(ownerId: 'alice'));
		$this->grades->method('gradeOnTeamFolder')->willReturn($grade);

		try {
			$this->check->assertMayFill(uid: 'bob', teamFolderId: 'tf-1');
			$this->fail(message: 'A caller without a write grade must be refused');
		} catch (PassworkSyncException $e) {
			$this->assertSame(expected: 403, actual: $e->getStatus());
			$this->assertSame(expected: 'teamFolderId', actual: $e->getCheck());
		}
	}//end testCallerWithoutWriteGradeIsRefusedWith403()

	/**
	 * A team folder with the given owner.
	 *
	 * @param string $ownerId The owner
	 *
	 * @return TeamFolder
	 */
	private function folder(string $ownerId): TeamFolder {
		$folder = new TeamFolder();
		$folder->setOwnerId($ownerId);

		return $folder;
	}//end folder()
}//end class
