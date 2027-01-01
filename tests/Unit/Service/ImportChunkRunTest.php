<?php

/**
 * Unit tests for ImportChunkRun.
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

use OCA\Keepiq\Service\ImportChunkRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * What one import chunk remembers about the folders it resolved and created.
 *
 * @spec openspec/specs/secret-import/spec.md#requirement-chunked-batch-commit
 */
#[CoversClass(ImportChunkRun::class)]
class ImportChunkRunTest extends TestCase {

	/**
	 * The run keeps the session user it was built for.
	 *
	 * @return void
	 */
	public function testTheRunKeepsItsSessionUser(): void {
		$this->assertSame('alice', (new ImportChunkRun(userId: 'alice'))->userId);
	}//end testTheRunKeepsItsSessionUser()

	/**
	 * A path is unknown until it is remembered, then it answers its folder id.
	 *
	 * @return void
	 */
	public function testARememberedPathAnswersItsFolder(): void {
		$run = new ImportChunkRun(userId: 'alice');

		$this->assertFalse($run->hasFolder('Work/Servers'));

		$run->remember('Work/Servers', 'folder-1');

		$this->assertTrue($run->hasFolder('Work/Servers'));
		$this->assertSame('folder-1', $run->folderAt('Work/Servers'));
		$this->assertFalse($run->hasFolder('Work'), 'Remembering a path does not resolve its parent.');
	}//end testARememberedPathAnswersItsFolder()

	/**
	 * Remembering a path again replaces its folder id.
	 *
	 * @return void
	 */
	public function testRememberingAPathAgainReplacesItsFolder(): void {
		$run = new ImportChunkRun(userId: 'alice');
		$run->remember('Work', 'folder-1');
		$run->remember('Work', 'folder-2');

		$this->assertSame('folder-2', $run->folderAt('Work'));
	}//end testRememberingAPathAgainReplacesItsFolder()

	/**
	 * Created paths come back distinct and in the order they were first created.
	 *
	 * @return void
	 */
	public function testCreatedPathsAreDistinctAndInCreationOrder(): void {
		$run = new ImportChunkRun(userId: 'alice');
		$this->assertSame([], $run->createdPaths());

		$run->markCreated('Work');
		$run->markCreated('Work/Servers');
		$run->markCreated('Work');

		$this->assertSame(['Work', 'Work/Servers'], $run->createdPaths());
	}//end testCreatedPathsAreDistinctAndInCreationOrder()
}//end class
