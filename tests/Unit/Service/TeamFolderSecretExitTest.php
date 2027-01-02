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
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Service\FolderMove;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\TeamFolderSecretExit;
use OCA\Keepiq\Service\TeamFolderShareService;
use PHPUnit\Framework\TestCase;

/**
 * A secret leaving a team folder loses only the copies of the team folders it no longer sits under.
 */
class TeamFolderSecretExitTest extends TestCase {
	/**
	 * The team folders along each folder's ancestor chain: A is a team folder, A/sub is its subfolder, P is plain.
	 *
	 * @return TeamFolderQueryService
	 */
	private function chains(): TeamFolderQueryService {
		$teamFolder = new TeamFolder();
		$teamFolder->setId('tf-A');
		$queries = $this->createStub(TeamFolderQueryService::class);
		$queries->method('ancestorTeamFolders')->willReturnCallback(
			static fn (string $folderId): array => in_array($folderId, ['A', 'A/sub'], true) === true ? [$teamFolder] : []
		);

		return $queries;
	}//end chains()

	/**
	 * Moving out of a team folder revokes that team folder's copies of the secret.
	 *
	 * @return void
	 */
	public function testLeavingATeamFolderRevokesItsCopiesOfTheSecret(): void {
		$shares = $this->createMock(TeamFolderShareService::class);
		$shares->expects($this->once())->method('revokeForSecretLeaving')->with('tf-A', 'S')->willReturn(2);

		$exit = new TeamFolderSecretExit(queries: $this->chains(), shares: $shares);

		$this->assertSame(expected: 2, actual: $exit->leave(move: new FolderMove(from: 'A', to: 'P', secretId: 'S')));
	}//end testLeavingATeamFolderRevokesItsCopiesOfTheSecret()

	/**
	 * A subfolder of a team folder is still under it: leaving it for another folder revokes, moving within does not.
	 *
	 * @return void
	 */
	public function testAMoveWithinTheTeamFolderRevokesNothingAndLeavingItsSubfolderDoes(): void {
		$shares = $this->createMock(TeamFolderShareService::class);
		$shares->expects($this->once())->method('revokeForSecretLeaving')->with('tf-A', 'S')->willReturn(1);

		$exit = new TeamFolderSecretExit(queries: $this->chains(), shares: $shares);

		$this->assertSame(expected: 0, actual: $exit->leave(move: new FolderMove(from: 'A', to: 'A/sub', secretId: 'S')));
		$this->assertSame(expected: 1, actual: $exit->leave(move: new FolderMove(from: 'A/sub', to: null, secretId: 'S')));
	}//end testAMoveWithinTheTeamFolderRevokesNothingAndLeavingItsSubfolderDoes()

	/**
	 * A plain folder, no old folder, or no change of folder revokes nothing.
	 *
	 * @return void
	 */
	public function testNoTeamFolderLeftRevokesNothing(): void {
		$shares = $this->createMock(TeamFolderShareService::class);
		$shares->expects($this->never())->method('revokeForSecretLeaving');

		$exit = new TeamFolderSecretExit(queries: $this->chains(), shares: $shares);

		$this->assertSame(expected: 0, actual: $exit->leave(move: new FolderMove(from: 'P', to: 'A', secretId: 'S')));
		$this->assertSame(expected: 0, actual: $exit->leave(move: new FolderMove(from: null, to: 'A', secretId: 'S')));
		$this->assertSame(expected: 0, actual: $exit->leave(move: new FolderMove(from: 'A', to: 'A', secretId: 'S')));
	}//end testNoTeamFolderLeftRevokesNothing()

	/**
	 * The check before the write asks about the same team folders and passes on the scan's refusal.
	 *
	 * @return void
	 */
	public function testTheCheckBeforeTheWriteRefusesWhileACopyIsUnjudged(): void {
		$shares = $this->createMock(TeamFolderShareService::class);
		$shares->expects($this->once())->method('assertSecretMayLeave')->with('tf-A', 'S')
			->willThrowException($this->createStub(ShareScanPendingException::class));
		$shares->expects($this->never())->method('revokeForSecretLeaving');

		$exit = new TeamFolderSecretExit(queries: $this->chains(), shares: $shares);

		$this->expectException(ShareScanPendingException::class);
		$exit->assertMayLeave(move: new FolderMove(from: 'A', to: 'P', secretId: 'S'));
	}//end testTheCheckBeforeTheWriteRefusesWhileACopyIsUnjudged()
}//end class
