<?php

/**
 * Keepiq HoneyAlertRecorder Test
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
use OCA\Keepiq\Db\HoneyAlert;
use OCA\Keepiq\Db\HoneyAlertMapper;
use OCA\Keepiq\Db\HoneyFlag;
use OCA\Keepiq\Service\HoneyAccess;
use OCA\Keepiq\Service\HoneyAlertRecorder;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * Whether one honey access raises a new alert or folds onto the latest one.
 *
 * @spec openspec/changes/honey-credentials/specs/honey-credentials/spec.md
 */
class HoneyAlertRecorderTest extends TestCase {

	/**
	 * Calls made on the alert mapper, in order.
	 *
	 * @var array<int,array<int,mixed>>
	 */
	private array $calls = [];

	/**
	 * Record one access with the given latest alert and dedup window.
	 *
	 * @param HoneyAlert|null $latest The accessor's latest alert
	 * @param int $window The configured dedup window in seconds
	 *
	 * @return bool Whether a new alert was raised
	 */
	private function record(?HoneyAlert $latest, int $window = 3600): bool {
		$this->calls = [];
		$calls = &$this->calls;

		$flag = new HoneyFlag();
		$flag->setId('flag-1');
		$flag->setSecretId('secret-1');
		$flag->setOwnerId('alice');

		$alerts = $this->createStub(HoneyAlertMapper::class);
		$alerts->method('findLatestForAccessor')->willReturnCallback(static function (...$args) use (&$calls, $latest): ?HoneyAlert {
			$calls[] = array_merge(['findLatest'], $args);
			return $latest;
		});
		foreach (['insert', 'update'] as $method) {
			$alerts->method($method)->willReturnCallback(static function (HoneyAlert $alert) use (&$calls, $method): HoneyAlert {
				$calls[] = [$method, $alert];
				return $alert;
			});
		}

		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueInt')->willReturnCallback(static function (string $app, string $key, int $default) use (&$calls, $window): int {
			$calls[] = ['config', $app, $key, $default];
			return $window;
		});

		$recorder = new HoneyAlertRecorder(alertMapper: $alerts, appConfig: $config);
		$access = new HoneyAccess(
			secretId: 'secret-1',
			accessorType: 'user',
			accessorId: 'mallory',
			channel: 'reveal',
			remoteIp: '10.0.0.7',
			userAgent: 'curl/8',
		);

		return $recorder->record(flag: $flag, access: $access);
	}//end record()

	/**
	 * An earlier alert of the same accessor.
	 *
	 * @param string $accessedAt When it was last accessed
	 * @param string|null $snoozedUntil Until when it is snoozed
	 *
	 * @return HoneyAlert
	 */
	private function latest(string $accessedAt, ?string $snoozedUntil = null): HoneyAlert {
		$alert = new HoneyAlert();
		$alert->setId('alert-1');
		$alert->setHoneyFlagId('flag-1');
		$alert->setAccessCount(4);
		$alert->setAccessedAt(new DateTime($accessedAt));
		if ($snoozedUntil !== null) {
			$alert->setSnoozedUntil(new DateTime($snoozedUntil));
		}

		return $alert;
	}//end latest()

	/**
	 * The method names of the mapper writes made.
	 *
	 * @return array<int,string>
	 */
	private function writes(): array {
		return array_values(
			array_map(
				static fn (array $call): string => $call[0],
				array_filter($this->calls, static fn (array $call): bool => in_array($call[0], ['insert', 'update'], true))
			)
		);
	}//end writes()

	/**
	 * A first access raises a new alert built from the access.
	 *
	 * @return void
	 */
	public function testFirstAccessRaisesNewAlert(): void {
		$this->assertTrue($this->record(latest: null));
		$this->assertSame(['insert'], $this->writes());

		$this->assertSame(['config', 'keepiq', 'honey_dedup_window_seconds', 3600], $this->calls[0]);
		$this->assertSame(['findLatest', 'flag-1', 'user', 'mallory', 'reveal'], $this->calls[1]);

		/** @var HoneyAlert $inserted */
		$inserted = $this->calls[2][1];
		$this->assertSame('flag-1', $inserted->getHoneyFlagId());
		$this->assertSame('secret-1', $inserted->getSecretId());
		$this->assertSame('mallory', $inserted->getAccessorId());
		$this->assertSame('reveal', $inserted->getChannel());
		$this->assertSame(1, $inserted->getAccessCount());
	}//end testFirstAccessRaisesNewAlert()

	/**
	 * A repeat inside the window folds onto the latest alert: one more access,
	 * a fresh access time, and no new page.
	 *
	 * @return void
	 */
	public function testRepeatInsideWindowCollapses(): void {
		$latest = $this->latest(accessedAt: '-10 minutes');
		$before = new DateTime('-1 second');

		$this->assertFalse($this->record(latest: $latest));
		$this->assertSame(['update'], $this->writes());
		$this->assertSame(5, $latest->getAccessCount());
		$this->assertGreaterThan($before, $latest->getAccessedAt());
	}//end testRepeatInsideWindowCollapses()

	/**
	 * A repeat after the window raises a new alert and leaves the old one.
	 *
	 * @return void
	 */
	public function testRepeatAfterWindowRaisesNewAlert(): void {
		$latest = $this->latest(accessedAt: '-2 hours');

		$this->assertTrue($this->record(latest: $latest));
		$this->assertSame(['insert'], $this->writes());
		$this->assertSame(4, $latest->getAccessCount());
	}//end testRepeatAfterWindowRaisesNewAlert()

	/**
	 * The configured window decides: a 10-minute-old alert is outside a
	 * 5-minute window.
	 *
	 * @return void
	 */
	public function testConfiguredWindowIsUsed(): void {
		$this->assertTrue($this->record(latest: $this->latest(accessedAt: '-10 minutes'), window: 300));
		$this->assertSame(['insert'], $this->writes());
	}//end testConfiguredWindowIsUsed()

	/**
	 * A negative window counts as zero, so even a recent repeat raises anew.
	 *
	 * @return void
	 */
	public function testNegativeWindowNeverCollapses(): void {
		$this->assertTrue($this->record(latest: $this->latest(accessedAt: '-5 seconds'), window: -60));
		$this->assertSame(['insert'], $this->writes());
	}//end testNegativeWindowNeverCollapses()

	/**
	 * A snoozed alert collapses even when the window has passed.
	 *
	 * @return void
	 */
	public function testSnoozedAlertCollapsesOutsideWindow(): void {
		$latest = $this->latest(accessedAt: '-3 days', snoozedUntil: '+1 day');

		$this->assertFalse($this->record(latest: $latest));
		$this->assertSame(['update'], $this->writes());
		$this->assertSame(5, $latest->getAccessCount());
	}//end testSnoozedAlertCollapsesOutsideWindow()

	/**
	 * A snooze that has run out no longer collapses.
	 *
	 * @return void
	 */
	public function testExpiredSnoozeRaisesNewAlert(): void {
		$this->assertTrue($this->record(latest: $this->latest(accessedAt: '-3 days', snoozedUntil: '-1 hour')));
		$this->assertSame(['insert'], $this->writes());
	}//end testExpiredSnoozeRaisesNewAlert()

	/**
	 * A latest alert without an access time is treated as outside the window.
	 *
	 * @return void
	 */
	public function testLatestWithoutAccessTimeRaisesNewAlert(): void {
		$latest = new HoneyAlert();
		$latest->setId('alert-1');

		$this->assertTrue($this->record(latest: $latest));
		$this->assertSame(['insert'], $this->writes());
	}//end testLatestWithoutAccessTimeRaisesNewAlert()
}//end class
