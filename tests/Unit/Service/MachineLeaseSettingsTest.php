<?php

/**
 * Unit tests for the machine lease settings.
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

use InvalidArgumentException;
use OCA\Keepiq\Service\MachineLeaseSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The lease settings read with their defaults, and a TTL under 60 seconds is refused.
 */
#[AllowMockObjectsWithoutExpectations]
class MachineLeaseSettingsTest extends TestCase {

	/** @var IAppConfig&MockObject */
	private IAppConfig $config;

	/**
	 * A config that answers every read with the supplied default.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock(IAppConfig::class);
		$this->config->method('getValueInt')->willReturnCallback(
			fn (string $app, string $key, int $default): int => $default
		);
		$this->config->method('getValueBool')->willReturnCallback(
			fn (string $app, string $key, bool $default): bool => $default
		);
	}//end setUp()

	/**
	 * Without stored values the lease is 15 minutes by default, 24 hours at most, renewable, and a revocation does not block a refetch.
	 *
	 * @return void
	 */
	public function testReadsTheDefaults(): void {
		$this->assertSame(
			[
				'lease_default_ttl_seconds' => 900,
				'lease_max_ttl_seconds' => 86400,
				'lease_renewable' => true,
				'lease_revocation_blocks_refetch' => false,
			],
			(new MachineLeaseSettings($this->config))->read()
		);
	}//end testReadsTheDefaults()

	/**
	 * Present TTLs and flags are written, TTLs as integers and flags as booleans; absent ones are left alone.
	 *
	 * @return void
	 */
	public function testPersistsOnlyWhatTheInputCarries(): void {
		$ints = [];
		$bools = [];
		$this->config = $this->createMock(IAppConfig::class);
		$this->config->method('setValueInt')->willReturnCallback(
			function (string $app, string $key, int $value) use (&$ints): bool {
				$ints[$key] = $value;
				return true;
			}
		);
		$this->config->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value) use (&$bools): bool {
				$bools[$key] = $value;
				return true;
			}
		);

		(new MachineLeaseSettings($this->config))->update(['lease_max_ttl_seconds' => '3600', 'lease_renewable' => 0]);

		$this->assertSame(['lease_max_ttl_seconds' => 3600], $ints);
		$this->assertSame(['lease_renewable' => false], $bools);
	}//end testPersistsOnlyWhatTheInputCarries()

	/**
	 * A TTL under 60 seconds is refused, names the key, and nothing is written.
	 *
	 * @return void
	 */
	public function testATtlUnderSixtySecondsIsRefused(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->config->expects($this->never())->method('setValueInt');
		$this->config->expects($this->never())->method('setValueBool');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('lease_default_ttl_seconds must be at least 60 seconds');

		(new MachineLeaseSettings($this->config))->update(['lease_default_ttl_seconds' => 59, 'lease_renewable' => true]);
	}//end testATtlUnderSixtySecondsIsRefused()

	/**
	 * Exactly 60 seconds is accepted.
	 *
	 * @return void
	 */
	public function testSixtySecondsIsTheFloor(): void {
		$this->config = $this->createMock(IAppConfig::class);
		$this->config->expects($this->once())->method('setValueInt')->with('keepiq', 'lease_max_ttl_seconds', 60)->willReturn(true);

		(new MachineLeaseSettings($this->config))->update(['lease_max_ttl_seconds' => 60]);
	}//end testSixtySecondsIsTheFloor()
}//end class
