<?php

/**
 * Unit tests for the DescribesCopyRestrictions trait.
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

use OCA\Keepiq\Service\DescribesCopyRestrictions;
use PHPUnit\Framework\TestCase;

/**
 * The quarantine report words the restrictions a copy carries.
 */
class DescribesCopyRestrictionsTest extends TestCase {

	/**
	 * The words for one row, through an object that uses the trait.
	 *
	 * @param string $useOnly   '1' when the copy is use-only
	 * @param string $accessEnd The copy's access end date, '' when none
	 *
	 * @return string
	 */
	private function note(string $useOnly, string $accessEnd): string {
		$user = new class () {
			use DescribesCopyRestrictions;

			/**
			 * Expose the trait's note.
			 *
			 * @param array<string,string> $row The row.
			 *
			 * @return string
			 */
			public function say(array $row): string {
				return $this->restrictionNote(row: $row);
			}//end say()
		};

		return $user->say(row: ['copyUseOnly' => $useOnly, 'copyAccessEndsAt' => $accessEnd]);
	}//end note()

	/**
	 * A copy with no restriction adds nothing to the report.
	 *
	 * @return void
	 */
	public function testNoRestrictionGivesAnEmptyNote(): void {
		self::assertSame(expected: '', actual: $this->note(useOnly: '0', accessEnd: ''));
	}//end testNoRestrictionGivesAnEmptyNote()

	/**
	 * A use-only copy, one with an access end, and one with both each read as such.
	 *
	 * @return void
	 */
	public function testEachRestrictionIsNamed(): void {
		self::assertSame(expected: '; the copy is use-only', actual: $this->note(useOnly: '1', accessEnd: ''));
		self::assertSame(
			expected: '; the copy has its access end at 2027-01-01',
			actual: $this->note(useOnly: '0', accessEnd: '2027-01-01')
		);
		self::assertSame(
			expected: '; the copy is use-only and has its access end at 2027-01-01',
			actual: $this->note(useOnly: '1', accessEnd: '2027-01-01')
		);
	}//end testEachRestrictionIsNamed()
}//end class
