<?php

/**
 * Unit tests for PasskeyCeremony.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use Error;
use OCA\Keepiq\Service\PasskeyCeremony;
use PHPUnit\Framework\TestCase;

/**
 * A passkey ceremony carries the user, relying party and runner it was created with, unchanged.
 */
class PasskeyCeremonyTest extends TestCase {
	/**
	 * The three values read back exactly as given.
	 *
	 * @return void
	 */
	public function testValuesReadBackAsGiven(): void {
		$ceremony = new PasskeyCeremony('alice', 'cloud.example.org', true);

		$this->assertSame('alice', $ceremony->uid);
		$this->assertSame('cloud.example.org', $ceremony->rpId);
		$this->assertTrue($ceremony->extension);
	}//end testValuesReadBackAsGiven()

	/**
	 * A ceremony run by the page itself says so.
	 *
	 * @return void
	 */
	public function testPageRunnerIsNotAnExtension(): void {
		$this->assertFalse((new PasskeyCeremony('bob', 'cloud.example.org', false))->extension);
	}//end testPageRunnerIsNotAnExtension()

	/**
	 * The relying party cannot be swapped after the ceremony starts.
	 *
	 * @return void
	 */
	public function testRelyingPartyCannotBeChanged(): void {
		$ceremony = new PasskeyCeremony('alice', 'cloud.example.org', false);

		$this->expectException(Error::class);
		$ceremony->rpId = 'evil.example.net';
	}//end testRelyingPartyCannotBeChanged()
}//end class
