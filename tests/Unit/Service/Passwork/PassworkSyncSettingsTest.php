<?php

/**
 * Tests for PassworkSyncSettings.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Passwork
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\Passwork;

use DateTime;
use OCA\Keepiq\Db\PassworkVaultMapMapper;
use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Service\Passwork\PassworkSyncSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Sync owners save only existing users and write nothing on a refusal; stop
 * is one-way, records who and when once, and disables the vault maps.
 */
#[CoversClass(PassworkSyncSettings::class)]
#[CoversClass(PassworkSyncException::class)]
#[AllowMockObjectsWithoutExpectations]
class PassworkSyncSettingsTest extends TestCase {
	/**
	 * The in-memory app config values.
	 *
	 * @var array<string, string>
	 */
	private array $values = [];

	/**
	 * The vault map mapper.
	 *
	 * @var PassworkVaultMapMapper&MockObject
	 */
	private PassworkVaultMapMapper $vaultMaps;

	/**
	 * Settings over an in-memory IAppConfig; alice and bob exist.
	 *
	 * @return PassworkSyncSettings
	 */
	private function settings(): PassworkSyncSettings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => ($this->values[$key] ?? $default));
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->values[$key] = $value;
				return true;
			}
		);
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturnCallback(static fn (string $uid): bool => in_array($uid, ['alice', 'bob'], true));
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-12-13T19:40:00+00:00'));
		$this->vaultMaps = $this->createMock(PassworkVaultMapMapper::class);

		return new PassworkSyncSettings(appConfig: $config, users: $users, vaultMaps: $this->vaultMaps, time: $time);
	}//end settings()

	/**
	 * Nobody is a sync owner by default, and the sync runs.
	 *
	 * @return void
	 */
	public function testNobodyOwnsTheSyncByDefault(): void {
		$settings = $this->settings();

		$this->assertSame([], $settings->syncOwners());
		$this->assertFalse($settings->isSyncOwner(uid: 'alice'));
		$this->assertFalse($settings->isSyncOwner(uid: ''));
		$this->assertSame(['owners' => [], 'stopped' => false, 'stoppedAt' => null, 'stoppedBy' => null], $settings->state());
	}//end testNobodyOwnsTheSyncByDefault()

	/**
	 * Saving owners trims and de-duplicates existing users.
	 *
	 * @return void
	 */
	public function testSavesExistingUsers(): void {
		$settings = $this->settings();

		$settings->updateOwners(owners: [' alice', 'bob', 'alice']);

		$this->assertSame(['alice', 'bob'], $settings->syncOwners());
		$this->assertTrue($settings->isSyncOwner(uid: 'bob'));
		$this->assertFalse($settings->isSyncOwner(uid: 'carol'));
	}//end testSavesExistingUsers()

	/**
	 * An unknown user or a non-string refuses the whole list and writes nothing.
	 *
	 * @return void
	 */
	public function testRefusesUnknownUsersAndWritesNothing(): void {
		$settings = $this->settings();
		$settings->updateOwners(owners: ['alice']);

		foreach ([['bob', 'mallory'], ['bob', 7], ['']] as $owners) {
			try {
				$settings->updateOwners(owners: $owners);
				$this->fail('Saved ' . json_encode($owners));
			} catch (PassworkSyncException $exception) {
				$this->assertSame(400, $exception->getStatus());
				$this->assertSame('owners', $exception->getCheck());
			}
		}

		$this->assertSame(['alice'], $settings->syncOwners());
	}//end testRefusesUnknownUsersAndWritesNothing()

	/**
	 * A blank or non-string entry says an owner is a user id; an unknown user is named in the refusal.
	 *
	 * @return void
	 */
	public function testTheRefusalSaysWhatIsWrongWithTheEntry(): void {
		$settings = $this->settings();

		foreach ([[''], ['  '], [7]] as $owners) {
			try {
				$settings->updateOwners(owners: $owners);
				$this->fail('Saved '.json_encode($owners));
			} catch (PassworkSyncException $exception) {
				$this->assertSame('A sync owner is a user id', $exception->getMessage());
			}
		}

		try {
			$settings->updateOwners(owners: [' mallory ']);
			$this->fail('Saved an unknown user');
		} catch (PassworkSyncException $exception) {
			$this->assertSame('Unknown user: mallory', $exception->getMessage());
		}
	}//end testTheRefusalSaysWhatIsWrongWithTheEntry()

	/**
	 * A broken stored value reads as nobody.
	 *
	 * @return void
	 */
	public function testABrokenStoredValueIsNobody(): void {
		$this->values[PassworkSyncSettings::KEY_OWNERS] = '{"x":';
		$this->assertSame([], $this->settings()->syncOwners());

		$this->values[PassworkSyncSettings::KEY_OWNERS] = '["alice", 3, ""]';
		$this->assertSame(['alice'], $this->settings()->syncOwners());
	}//end testABrokenStoredValueIsNobody()

	/**
	 * Stop records who and when once, disables the maps every time, and keeps
	 * the owners; owners can no longer change.
	 *
	 * @return void
	 */
	public function testStopIsOneWay(): void {
		$settings = $this->settings();
		$settings->updateOwners(owners: ['alice']);
		$this->vaultMaps->expects($this->exactly(2))->method('disableAll')->willReturn(1);

		$settings->stop(uid: 'admin');
		$settings->stop(uid: 'other-admin');

		$this->assertTrue($settings->isStopped());
		$this->assertSame(
			['owners' => ['alice'], 'stopped' => true, 'stoppedAt' => '2026-12-13T19:40:00+00:00', 'stoppedBy' => 'admin'],
			$settings->state()
		);

		$this->expectException(PassworkSyncException::class);
		$this->expectExceptionCode(409);
		$settings->updateOwners(owners: ['bob']);
	}//end testStopIsOneWay()
}//end class
