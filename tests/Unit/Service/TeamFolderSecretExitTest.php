<?php

/**
 * Tests for TeamFolderSecretExit.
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

use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Service\TeamFolderSecretExit;
use OCA\Keepiq\Service\TeamFolderShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

/**
 * A secret leaving a team folder loses only that folder's copies.
 */
class TeamFolderSecretExitTest extends TestCase {
	/**
	 * Moving out of a team folder revokes that team folder's copies of the secret.
	 *
	 * @return void
	 */
	public function testLeavingATeamFolderRevokesItsCopiesOfTheSecret(): void {
		$teamFolder = new TeamFolder();
		$teamFolder->setId('tf-1');
		$folders = $this->createMock(TeamFolderMapper::class);
		$folders->expects($this->once())->method('findByFolder')->with('folder-A')->willReturn($teamFolder);
		$shares = $this->createMock(TeamFolderShareService::class);
		$shares->expects($this->once())->method('revokeForSecretLeaving')->with('tf-1', 'S')->willReturn(2);

		$exit = new TeamFolderSecretExit(teamFolders: $folders, shares: $shares);

		$this->assertSame(expected: 2, actual: $exit->leave(oldFolderId: 'folder-A', newFolderId: null, secretId: 'S'));
	}//end testLeavingATeamFolderRevokesItsCopiesOfTheSecret()

	/**
	 * A folder that is not shared as a team folder revokes nothing.
	 *
	 * @return void
	 */
	public function testLeavingAPlainFolderRevokesNothing(): void {
		$folders = $this->createStub(TeamFolderMapper::class);
		$folders->method('findByFolder')->willThrowException(new DoesNotExistException('none'));
		$shares = $this->createMock(TeamFolderShareService::class);
		$shares->expects($this->never())->method('revokeForSecretLeaving');

		$exit = new TeamFolderSecretExit(teamFolders: $folders, shares: $shares);

		$this->assertSame(expected: 0, actual: $exit->leave(oldFolderId: 'folder-B', newFolderId: 'folder-C', secretId: 'S'));
	}//end testLeavingAPlainFolderRevokesNothing()

	/**
	 * No old folder, or no change of folder, looks nothing up.
	 *
	 * @return void
	 */
	public function testNoMoveLooksNothingUp(): void {
		$folders = $this->createMock(TeamFolderMapper::class);
		$folders->expects($this->never())->method('findByFolder');
		$shares = $this->createMock(TeamFolderShareService::class);
		$shares->expects($this->never())->method('revokeForSecretLeaving');

		$exit = new TeamFolderSecretExit(teamFolders: $folders, shares: $shares);

		$this->assertSame(expected: 0, actual: $exit->leave(oldFolderId: null, newFolderId: 'folder-A', secretId: 'S'));
		$this->assertSame(expected: 0, actual: $exit->leave(oldFolderId: 'folder-A', newFolderId: 'folder-A', secretId: 'S'));
	}//end testNoMoveLooksNothingUp()
}//end class
