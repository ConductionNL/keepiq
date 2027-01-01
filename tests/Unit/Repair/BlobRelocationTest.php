<?php

/**
 * Unit tests for BlobRelocation.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Repair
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

namespace OCA\Keepiq\Tests\Unit\Repair;

use OCA\Keepiq\Repair\BlobRelocation;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The relocation counts each blob as moved or left in place.
 *
 * @covers \OCA\Keepiq\Repair\BlobRelocation
 */
class BlobRelocationTest extends TestCase {
	/**
	 * A relocation over mock folder and output.
	 *
	 * @return BlobRelocation
	 */
	private function relocation(): BlobRelocation {
		return new BlobRelocation(
			target: $this->createStub(ISimpleFolder::class),
			output: $this->createStub(IOutput::class)
		);
	}//end relocation()

	/**
	 * A new relocation has counted nothing.
	 *
	 * @return void
	 */
	public function testStartsWithZeroCounts(): void {
		$relocation = $this->relocation();

		$this->assertSame(expected: 0, actual: $relocation->moved);
		$this->assertSame(expected: 0, actual: $relocation->skipped);
	}//end testStartsWithZeroCounts()

	/**
	 * Moved and skipped blobs are counted apart.
	 *
	 * @return void
	 */
	public function testMovedAndSkippedAreCountedApart(): void {
		$relocation = $this->relocation();

		$relocation->count(moved: true);
		$relocation->count(moved: true);
		$relocation->count(moved: false);

		$this->assertSame(expected: 2, actual: $relocation->moved);
		$this->assertSame(expected: 1, actual: $relocation->skipped);
	}//end testMovedAndSkippedAreCountedApart()

	/**
	 * The relocation keeps the folder and output it was built with.
	 *
	 * @return void
	 */
	public function testKeepsItsTargetAndOutput(): void {
		$target = $this->createStub(ISimpleFolder::class);
		$output = $this->createStub(IOutput::class);

		$relocation = new BlobRelocation(target: $target, output: $output);

		$this->assertSame(expected: $target, actual: $relocation->target);
		$this->assertSame(expected: $output, actual: $relocation->output);
	}//end testKeepsItsTargetAndOutput()
}//end class
