<?php

/**
 * Unit tests for TeamFolderConfirmationScope.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Service\TeamFolderConfirmationScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A confirmation scope carries exactly the folder, subtree, targets and confirmer it was given.
 */
#[CoversClass(TeamFolderConfirmationScope::class)]
#[UsesClass(TeamFolder::class)]
class TeamFolderConfirmationScopeTest extends TestCase {

	/**
	 * Every input comes back unchanged from the scope.
	 *
	 * @return void
	 */
	public function testTheScopeKeepsEveryInput(): void {
		$teamFolder = new TeamFolder();

		$scope = new TeamFolderConfirmationScope(
			teamFolder: $teamFolder,
			subtreeIds: ['s1' => true],
			eligible: ['bob' => true],
			userId: 'carol'
		);

		$this->assertSame(expected: $teamFolder, actual: $scope->teamFolder);
		$this->assertSame(expected: ['s1' => true], actual: $scope->subtreeIds);
		$this->assertSame(expected: ['bob' => true], actual: $scope->eligible);
		$this->assertSame(expected: 'carol', actual: $scope->userId);
	}//end testTheScopeKeepsEveryInput()
}//end class
