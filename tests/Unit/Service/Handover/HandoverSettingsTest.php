<?php

/**
 * Keepiq - HandoverSettings release gate tests
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * The switch is off by default, refuses while a gate item has no evidence or
 * the acceptance is missing, turns on once both are there, and turning off
 * or clearing evidence always works.
 */
class HandoverSettingsTest extends TestCase {
	/**
	 * The stored values.
	 *
	 * @var array<string, mixed>
	 */
	private array $store = [];

	/**
	 * Settings over an in-memory app config.
	 *
	 * @return HandoverSettings
	 */
	private function settings(): HandoverSettings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => (string)($this->store[$key] ?? $default));
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->store[$key] = $value;
			return true;
		});
		$config->method('getValueBool')->willReturnCallback(fn (string $app, string $key, bool $default = false): bool => (bool)($this->store[$key] ?? $default));
		$config->method('setValueBool')->willReturnCallback(function (string $app, string $key, bool $value): bool {
			$this->store[$key] = $value;
			return true;
		});

		return new HandoverSettings(appConfig: $config);
	}

	/**
	 * Off by default; the switch names the open items.
	 *
	 * @return void
	 */
	public function testSwitchRefusesWithoutEvidence(): void {
		$settings = $this->settings();
		$this->assertFalse($settings->isEnabled());
		foreach (array_slice(HandoverSettings::GATE_ITEMS, 0, 8) as $item) {
			$settings->recordEvidence(item: $item, link: 'https://evidence/' . $item, note: '', uid: 'admin');
		}

		try {
			$settings->enable();
			$this->fail('Enabled with an open item');
		} catch (HandoverException $refusal) {
			$this->assertSame(409, $refusal->getStatus());
			$this->assertStringContainsString('penetration_test', $refusal->getMessage());
		}

		$this->assertFalse($settings->isEnabled());
	}

	/**
	 * With every item evidenced the acceptance is still needed.
	 *
	 * @return void
	 */
	public function testAcceptanceIsNeededAndThenEnables(): void {
		$settings = $this->settings();
		foreach (HandoverSettings::GATE_ITEMS as $item) {
			$settings->recordEvidence(item: $item, link: 'https://evidence/' . $item, note: 'ok', uid: 'admin');
		}

		try {
			$settings->enable();
			$this->fail('Enabled without acceptance');
		} catch (HandoverException $refusal) {
			$this->assertStringContainsString('acceptance', $refusal->getMessage());
		}

		$settings->recordAcceptance(acceptedBy: 'Ruben van der Linde', statement: 'Gate accepted', uid: 'admin');
		$settings->enable();
		$this->assertTrue($settings->isEnabled());
		$this->assertSame([], $settings->gate()['openItems']);

		$settings->clearEvidence(item: 'log_scan');
		$this->assertFalse($settings->isEnabled());
		$this->assertSame(['log_scan'], $settings->gate()['openItems']);
	}

	/**
	 * Acceptance cannot be recorded while evidence is missing.
	 *
	 * @return void
	 */
	public function testAcceptanceRefusedWhileOpen(): void {
		$this->expectException(HandoverException::class);
		$this->settings()->recordAcceptance(acceptedBy: 'Ruben', statement: '', uid: 'admin');
	}

	/**
	 * The trust floor can be raised to high, never lowered.
	 *
	 * @return void
	 */
	public function testTrustFloor(): void {
		$settings = $this->settings();
		$this->assertSame('substantial', $settings->minTrust());
		$settings->update(groups: ['handover-staff', '', 7], minTrust: 'high');
		$this->assertSame('high', $settings->minTrust());
		$this->assertSame(['handover-staff'], $settings->staffGroups());

		$this->expectException(HandoverException::class);
		$settings->update(groups: [], minTrust: 'low');
	}

	/**
	 * Unknown gate items and empty links are refused.
	 *
	 * @return void
	 */
	public function testEvidenceNeedsAKnownItemAndALink(): void {
		$this->expectException(HandoverException::class);
		$this->settings()->recordEvidence(item: 'made_up', link: 'x', note: '', uid: 'admin');
	}
}
