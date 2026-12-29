<?php

/**
 * StoredDateTime reads a stored datetime, and gives null for one it cannot read.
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

use OCA\Keepiq\Service\StoredDateTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Keepiq\Service\StoredDateTime::class)]
class StoredDateTimeTest extends TestCase {
	/**
	 * A stored datetime comes back as that moment.
	 *
	 * @return void
	 */
	public function testAReadableValueIsThatMoment(): void {
		$parsed = (new StoredDateTime())->parse(value: '2026-12-29 10:00:00');

		$this->assertNotNull(actual: $parsed);
		$this->assertSame(expected: '2026-12-29 10:00:00', actual: $parsed->format('Y-m-d H:i:s'));
	}//end testAReadableValueIsThatMoment()

	/**
	 * An empty or unreadable value is null, never a moment.
	 *
	 * @return void
	 */
	public function testAnEmptyOrUnreadableValueIsNull(): void {
		$this->assertNull(actual: (new StoredDateTime())->parse(value: ''));
		$this->assertNull(actual: (new StoredDateTime())->parse(value: 'not a date'));
	}//end testAnEmptyOrUnreadableValueIsNull()
}//end class
