<?php

/**
 * Unit tests for the client handover release gate (REQ-HHD-001) and the trust floor (REQ-PHO-005c).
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
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The gate: off by default, on only with evidence for every item and the acceptance.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverSettingsTest extends TestCase {
	/**
	 * The in-memory app config.
	 *
	 * @var array<string, mixed>
	 */
	private array $values = [];

	/**
	 * Settings over an in-memory IAppConfig.
	 *
	 * @return HandoverSettings
	 */
	private function settings(): HandoverSettings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueBool')->willReturnCallback(fn (string $app, string $key, bool $default = false): bool => (bool)($this->values[$key] ?? $default));
		$config->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => (string)($this->values[$key] ?? $default));
		$config->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value): bool {
				$this->values[$key] = $value;
				return true;
			}
		);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->values[$key] = $value;
				return true;
			}
		);

		return new HandoverSettings(appConfig: $config);
	}//end settings()

	/**
	 * Off by default, with every gate item open.
	 *
	 * @return void
	 */
	public function testHandoversAreOffByDefault(): void {
		$settings = $this->settings();
		$this->assertFalse($settings->isEnabled());
		$this->assertSame(HandoverSettings::GATE_ITEMS, $settings->gate()['openItems']);
	}//end testHandoversAreOffByDefault()

	/**
	 * The switch refuses and names the open item (penetration test still open).
	 *
	 * @return void
	 */
	public function testTheSwitchRefusesAndNamesTheOpenItem(): void {
		$settings = $this->settings();
		foreach (HandoverSettings::GATE_ITEMS as $item) {
			if ($item !== 'penetration_test') {
				$settings->recordEvidence(item: $item, link: 'https://evidence.example/' . $item, note: '', uid: 'admin');
			}
		}

		try {
			$settings->enable();
			$this->fail('The gate opened with an open item');
		} catch (HandoverException $refused) {
			$this->assertSame(409, $refused->getStatus());
			$this->assertStringContainsString('penetration_test', $refused->getMessage());
		}

		$this->assertFalse($settings->isEnabled());
	}//end testTheSwitchRefusesAndNamesTheOpenItem()

	/**
	 * Acceptance cannot be recorded while evidence is missing.
	 *
	 * @return void
	 */
	public function testAcceptanceNeedsAllEvidence(): void {
		$this->expectException(HandoverException::class);
		$this->settings()->recordAcceptance(acceptedBy: 'Ruben', statement: 'accepted', uid: 'admin');
	}//end testAcceptanceNeedsAllEvidence()

	/**
	 * With all evidence but no acceptance the switch still refuses; with both it turns on.
	 *
	 * @return void
	 */
	public function testTheSwitchNeedsEvidenceAndAcceptance(): void {
		$settings = $this->settings();
		foreach (HandoverSettings::GATE_ITEMS as $item) {
			$settings->recordEvidence(item: $item, link: 'https://evidence.example/' . $item, note: '', uid: 'admin');
		}

		try {
			$settings->enable();
			$this->fail('The gate opened without acceptance');
		} catch (HandoverException $refused) {
			$this->assertStringContainsString('acceptance', $refused->getMessage());
		}

		$settings->recordAcceptance(acceptedBy: 'Ruben', statement: 'Findings closed', uid: 'admin');
		$settings->enable();
		$this->assertTrue($settings->isEnabled());

		$settings->clearEvidence(item: 'log_scan');
		$this->assertFalse($settings->isEnabled(), 'Clearing evidence turns handovers off');
	}//end testTheSwitchNeedsEvidenceAndAcceptance()

	/**
	 * Turning off is always possible.
	 *
	 * @return void
	 */
	public function testTurningOffIsAlwaysPossible(): void {
		$this->values[HandoverSettings::KEY_ENABLED] = true;
		$settings = $this->settings();
		$settings->disable();
		$this->assertFalse($settings->isEnabled());
	}//end testTurningOffIsAlwaysPossible()

	/**
	 * The trust floor can be raised to high, never lowered below substantial.
	 *
	 * @return void
	 */
	public function testTheTrustFloorCannotBeLowered(): void {
		$settings = $this->settings();
		$this->assertSame('substantial', $settings->minTrust());
		$settings->update(groups: ['handover-staff'], minTrust: 'high');
		$this->assertSame('high', $settings->minTrust());

		$this->values[HandoverSettings::KEY_MIN_TRUST] = 'low';
		$this->assertSame('substantial', $settings->minTrust());

		$this->expectException(HandoverException::class);
		$settings->update(groups: [], minTrust: 'low');
	}//end testTheTrustFloorCannotBeLowered()

	/**
	 * Evidence must name a known item and a link.
	 *
	 * @return void
	 */
	public function testEvidenceNeedsAKnownItemAndALink(): void {
		$this->expectException(HandoverException::class);
		$this->settings()->recordEvidence(item: 'made_up', link: 'x', note: '', uid: 'admin');
	}//end testEvidenceNeedsAKnownItemAndALink()
}//end class
