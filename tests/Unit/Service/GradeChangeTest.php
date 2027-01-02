<?php

/**
 * Unit tests for the GradeChange value.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Service\GradeChange;
use OCA\Keepiq\Service\ShareRestriction;
use PHPUnit\Framework\TestCase;

/**
 * A grade change keeps the restriction it was sent with; an editing grade without one keeps the end date and drops use-only.
 */
class GradeChangeTest extends TestCase {
	/**
	 * A restriction that was sent is applied as it is, whatever the grade.
	 *
	 * @return void
	 */
	public function testASentRestrictionIsKept(): void {
		$sent = new ShareRestriction(useOnly: true, expiresAt: null);

		$read = (new GradeChange(grade: 'read', restriction: $sent))->restrictionKeeping(expiresAt: new DateTime(datetime: '2027-01-01'));

		$this->assertSame(expected: $sent, actual: $read);
		$this->assertSame(expected: $sent, actual: (new GradeChange(grade: 'write', restriction: $sent))->restrictionKeeping(expiresAt: null));
	}//end testASentRestrictionIsKept()

	/**
	 * Moving to read without a restriction leaves the restriction alone.
	 *
	 * @return void
	 */
	public function testReadWithoutARestrictionChangesNothing(): void {
		$this->assertNull(actual: (new GradeChange(grade: 'read'))->restrictionKeeping(expiresAt: new DateTime(datetime: '2027-01-01')));
	}//end testReadWithoutARestrictionChangesNothing()

	/**
	 * An editing grade without a restriction keeps the end date and turns use-only off.
	 *
	 * @return void
	 */
	public function testAnEditingGradeKeepsTheEndDateAndDropsUseOnly(): void {
		$endsAt = new DateTime(datetime: '2027-01-01');

		foreach (['write', 'manage'] as $grade) {
			$restriction = (new GradeChange(grade: $grade))->restrictionKeeping(expiresAt: $endsAt);

			$this->assertInstanceOf(expected: ShareRestriction::class, actual: $restriction);
			$this->assertFalse(condition: $restriction->useOnly);
			$this->assertSame(expected: $endsAt, actual: $restriction->expiresAt);
		}
	}//end testAnEditingGradeKeepsTheEndDateAndDropsUseOnly()
}//end class
