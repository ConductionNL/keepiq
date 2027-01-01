<?php

/**
 * Unit tests for RootRenewalTime.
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

use DateTime;
use DateTimeZone;
use OCA\Keepiq\Service\RootRenewalTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Root renewal times travel as strict UTC strings and open a 30-day window.
 */
#[CoversClass(RootRenewalTime::class)]
class RootRenewalTimeTest extends TestCase {
	/**
	 * A time in any zone is written in UTC with a Z suffix, without changing the caller's object.
	 *
	 * @return void
	 */
	public function testFormatWritesUtc(): void {
		$local = new DateTime('2026-12-20T12:30:00', new DateTimeZone('Europe/Amsterdam'));

		$this->assertSame('2026-12-20T11:30:00Z', (new RootRenewalTime())->format($local));
		$this->assertSame('Europe/Amsterdam', $local->getTimezone()->getName());
	}//end testFormatWritesUtc()

	/**
	 * A strict UTC string parses back to the same instant; anything else is refused.
	 *
	 * @return void
	 */
	public function testParseIsStrict(): void {
		$time = new RootRenewalTime();

		$parsed = $time->parse('2026-12-20T11:30:00Z');
		$this->assertNotNull($parsed);
		$this->assertSame('2026-12-20T11:30:00+00:00', $parsed->format(DATE_ATOM));

		$this->assertNull($time->parse('2026-12-20 11:30:00'));
		$this->assertNull($time->parse('2026-12-20T11:30:00+01:00'));
		$this->assertNull($time->parse('2026-02-30T11:30:00Z'));
		$this->assertNull($time->parse(''));
	}//end testParseIsStrict()

	/**
	 * The window ends 30 days after the renewal, in UTC, and the input is left as it was.
	 *
	 * @return void
	 */
	public function testWindowEndsThirtyDaysLater(): void {
		$renewedAt = new DateTime('2026-12-01T00:30:00', new DateTimeZone('Europe/Amsterdam'));

		$end = (new RootRenewalTime())->windowEnd($renewedAt);

		$this->assertSame(30, RootRenewalTime::WINDOW_DAYS);
		$this->assertSame('2026-12-30T23:30:00+00:00', $end->format(DATE_ATOM));
		$this->assertSame('2026-12-01T00:30:00+01:00', $renewedAt->format(DATE_ATOM));
	}//end testWindowEndsThirtyDaysLater()
}//end class
