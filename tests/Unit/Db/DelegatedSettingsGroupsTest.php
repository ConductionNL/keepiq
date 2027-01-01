<?php

/**
 * DelegatedSettingsGroups against a recording connection.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use OCA\Keepiq\Db\DelegatedSettingsGroups;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The delegated groups of a settings class are read from `authorized_groups`.
 */
#[CoversClass(DelegatedSettingsGroups::class)]
#[AllowMockObjectsWithoutExpectations]
class DelegatedSettingsGroupsTest extends TestCase {
	use RecordingDatabase;

	/**
	 * Every distinct group id of the class is returned as a string.
	 *
	 * @return void
	 */
	public function testGroupIdsForListsTheDelegatedGroups(): void {
		$this->queueRows(rows: [['group_id' => 'admins-light'], ['group_id' => 42]]);

		$groups = (new DelegatedSettingsGroups(db: $this->recordingConnection()))->groupIdsFor(settingsClass: 'OCA\\Keepiq\\Settings\\Admin');

		$this->assertSame(expected: ['admins-light', '42'], actual: $groups);
		$this->assertSame(
			expected: ['selectDistinct(group_id)', 'from(authorized_groups)', 'where(eq(class, :p0))'],
			actual: $this->opsOf(index: 0)
		);
		$this->assertSame(expected: [':p0' => 'OCA\\Keepiq\\Settings\\Admin'], actual: $this->paramsOf(index: 0));
		$this->assertSame(expected: 'query', actual: $this->ranOf(index: 0));
	}//end testGroupIdsForListsTheDelegatedGroups()

	/**
	 * A class nobody is delegated to answers no groups.
	 *
	 * @return void
	 */
	public function testGroupIdsForAnswersNothingWithoutRows(): void {
		$groups = (new DelegatedSettingsGroups(db: $this->recordingConnection()))->groupIdsFor(settingsClass: 'X');

		$this->assertSame(expected: [], actual: $groups);
	}//end testGroupIdsForAnswersNothingWithoutRows()
}//end class
