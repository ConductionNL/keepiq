<?php

/**
 * Unit tests for StaleShareSourceException.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Exception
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

namespace OCA\Keepiq\Tests\Unit\Exception;

use DateTime;
use OCA\Keepiq\Exception\StaleShareSourceException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The stale-source refusal carries the source's current version as an ATOM time.
 */
#[CoversClass(StaleShareSourceException::class)]
class StaleShareSourceExceptionTest extends TestCase {
	/**
	 * The current version is the source's update time in ATOM form, under a fixed message.
	 *
	 * @return void
	 */
	public function testCarriesTheCurrentVersion(): void {
		$current = new DateTime('2026-12-20T10:11:12+00:00');

		$exception = new StaleShareSourceException($current);

		$this->assertInstanceOf(RuntimeException::class, $exception);
		$this->assertSame('stale_source', $exception->getMessage());
		$this->assertSame($current, $exception->current);
		$this->assertSame('2026-12-20T10:11:12+00:00', $exception->currentVersion());
	}//end testCarriesTheCurrentVersion()

	/**
	 * Without a known update time there is no current version.
	 *
	 * @return void
	 */
	public function testNoUpdateTimeMeansNoVersion(): void {
		$this->assertNull((new StaleShareSourceException(null))->currentVersion());
	}//end testNoUpdateTimeMeansNoVersion()
}//end class
