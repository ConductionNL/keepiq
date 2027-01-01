<?php

/**
 * Unit tests for ExpiryScan.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\BackgroundJob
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

namespace OCA\Keepiq\Tests\Unit\BackgroundJob;

use DateTimeImmutable;
use OCA\Keepiq\BackgroundJob\ExpiryScan;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ExpiryScan.
 *
 * @covers \OCA\Keepiq\BackgroundJob\ExpiryScan
 */
class ExpiryScanTest extends TestCase {
	/**
	 * The scan instant every case counts from.
	 *
	 * @var string
	 */
	private const NOW = '2026-12-28 12:00:00';

	/**
	 * Build a scan at the fixed instant.
	 *
	 * @return ExpiryScan
	 */
	private function scan(): ExpiryScan {
		return new ExpiryScan(thresholds: [30, 7, 1], now: new DateTimeImmutable(self::NOW));
	}//end scan()

	/**
	 * The constructor keeps the reminder days and the instant it was given.
	 *
	 * @return void
	 */
	public function testKeepsThresholdsAndInstant(): void {
		$scan = $this->scan();

		$this->assertSame(expected: [30, 7, 1], actual: $scan->thresholds);
		$this->assertSame(expected: self::NOW, actual: $scan->now->format('Y-m-d H:i:s'));
	}//end testKeepsThresholdsAndInstant()

	/**
	 * Whole days left count down from the instant, rounded down.
	 *
	 * @return void
	 */
	public function testDaysUntilCountsWholeDaysRoundedDown(): void {
		$scan = $this->scan();

		$this->assertSame(expected: 7, actual: $scan->daysUntil(new DateTimeImmutable('2027-01-04 12:00:00')));
		$this->assertSame(expected: 6, actual: $scan->daysUntil(new DateTimeImmutable('2027-01-04 11:59:59')));
		$this->assertSame(expected: 0, actual: $scan->daysUntil(new DateTimeImmutable('2026-12-28 23:59:59')));
	}//end testDaysUntilCountsWholeDaysRoundedDown()

	/**
	 * An expiry already passed gives a negative count, so a late scan can tell.
	 *
	 * @return void
	 */
	public function testDaysUntilIsNegativeAfterExpiry(): void {
		$scan = $this->scan();

		$this->assertSame(expected: -1, actual: $scan->daysUntil(new DateTimeImmutable('2026-12-27 12:00:00')));
		$this->assertSame(expected: -1, actual: $scan->daysUntil(new DateTimeImmutable('2026-12-28 11:59:59')));
	}//end testDaysUntilIsNegativeAfterExpiry()
}//end class
