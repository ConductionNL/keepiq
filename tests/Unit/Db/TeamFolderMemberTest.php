<?php

/**
 * Unit tests for the TeamFolderMember entity.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\TeamFolderMember;
use PHPUnit\Framework\TestCase;

/**
 * A team folder member is a user or group with a grade on a folder; a grade nobody knows reads as read.
 */
class TeamFolderMemberTest extends TestCase {
	/**
	 * A member of the given grade.
	 *
	 * @param string $grade The stored grade.
	 *
	 * @return TeamFolderMember
	 */
	private function member(string $grade): TeamFolderMember {
		$member = new TeamFolderMember();
		$member->setId('member-1');
		$member->setGrade($grade);
		return $member;
	}//end member()

	/**
	 * Every known grade is kept as it is.
	 *
	 * @return void
	 */
	public function testAKnownGradeIsKept(): void {
		foreach (TeamFolderMember::GRADES as $grade) {
			$this->assertSame($grade, $this->member($grade)->effectiveGrade());
		}
	}//end testAKnownGradeIsKept()

	/**
	 * An empty or unknown grade is the least access, read.
	 *
	 * @return void
	 */
	public function testAnUnknownGradeFallsBackToRead(): void {
		$this->assertSame('read', $this->member('')->effectiveGrade());
		$this->assertSame('read', $this->member('owner')->effectiveGrade());
	}//end testAnUnknownGradeFallsBackToRead()

	/**
	 * The write grades are write and manage, and both are known grades.
	 *
	 * @return void
	 */
	public function testTheWriteGradesAreKnownGrades(): void {
		$this->assertSame(['write', 'manage'], TeamFolderMember::WRITE_GRADES);
		$this->assertSame([], array_diff(TeamFolderMember::WRITE_GRADES, TeamFolderMember::GRADES));
		$this->assertNotContains('read', TeamFolderMember::WRITE_GRADES);
	}//end testTheWriteGradesAreKnownGrades()

	/**
	 * The JSON form shows the effective grade, not the stored one, and the dates as text.
	 *
	 * @return void
	 */
	public function testItSerializesTheEffectiveGradeAndDates(): void {
		$member = $this->member('bogus');
		$member->setTeamFolderId('folder-3');
		$member->setMemberType('group');
		$member->setMemberId('finance');
		$member->setAddedBy('alice');
		$member->setCreatedAt(new DateTime('2026-12-01T10:00:00+00:00'));
		$member->setExpiresAt(new DateTime('2027-01-01T00:00:00+00:00'));
		$member->setUseOnly(true);

		$this->assertSame(
			[
				'id'           => 'member-1',
				'teamFolderId' => 'folder-3',
				'memberType'   => 'group',
				'memberId'     => 'finance',
				'addedBy'      => 'alice',
				'createdAt'    => '2026-12-01T10:00:00+00:00',
				'grade'        => 'read',
				'useOnly'      => true,
				'expiresAt'    => '2027-01-01T00:00:00+00:00',
			],
			$member->jsonSerialize()
		);
	}//end testItSerializesTheEffectiveGradeAndDates()

	/**
	 * A member without a use-only flag or an expiry is not use-only and does not expire.
	 *
	 * @return void
	 */
	public function testADefaultMemberIsNotUseOnlyAndDoesNotExpire(): void {
		$data = $this->member('write')->jsonSerialize();

		$this->assertFalse($data['useOnly']);
		$this->assertNull($data['expiresAt']);
		$this->assertNull($data['createdAt']);
	}//end testADefaultMemberIsNotUseOnlyAndDoesNotExpire()

	/**
	 * A user membership is the user's own only for that user, never for a group of the same id.
	 *
	 * @return void
	 */
	public function testAUserMembershipIsOwnOnlyForThatUser(): void {
		$member = $this->member('write');
		$member->setMemberType('user');
		$member->setMemberId('alice');

		$this->assertTrue(condition: $member->isUserMember(userId: 'alice'));
		$this->assertFalse(condition: $member->isUserMember(userId: 'bob'));

		$member->setMemberType('group');
		$this->assertFalse(condition: $member->isUserMember(userId: 'alice'));
	}//end testAUserMembershipIsOwnOnlyForThatUser()
}//end class
