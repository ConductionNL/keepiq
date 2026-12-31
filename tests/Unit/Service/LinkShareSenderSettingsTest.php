<?php

/**
 * Tests for LinkShareSenderSettings: the share-via-link dialog's defaults.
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

use OCA\Keepiq\Service\LinkShareSenderSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * @spec openspec/changes/archive/2026-12-15-keepiq-share-sender/design.md
 */
#[AllowMockObjectsWithoutExpectations]
class LinkShareSenderSettingsTest extends TestCase {

	/**
	 * Settings over the given config values; anything else reads its default.
	 *
	 * @param array<string, string|int> $values The config values by key.
	 *
	 * @return LinkShareSenderSettings The settings.
	 */
	private function settings(array $values): LinkShareSenderSettings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static fn (string $app, string $key, string $default = ''): string => (string)($values[$key] ?? $default)
		);
		$config->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default = 0): int => (int)($values[$key] ?? $default)
		);
		return new LinkShareSenderSettings(appConfig: $config);
	}//end settings()

	/**
	 * Without config the dialog offers seven days, a reminder after 48 hours and the built-in words.
	 *
	 * @return void
	 */
	public function testDefaultsWithoutConfig(): void {
		$this->assertSame(
			expected: [
				'defaultExpiry' => '7d',
				'expiryChoices' => ['24h', '7d', '30d'],
				'reminderHours' => 48,
				'passphraseWords' => LinkShareSenderSettings::BUILT_IN_WORDS,
			],
			actual: $this->settings(values: [])->forDialog(),
		);
	}//end testDefaultsWithoutConfig()

	/**
	 * A known expiry and a reminder in range are taken; anything else falls back.
	 *
	 * @return void
	 */
	public function testConfiguredExpiryAndReminder(): void {
		$this->assertSame(expected: '24h', actual: $this->settings(values: ['share_default_expiry' => '24h'])->defaultExpiry());
		$this->assertSame(expected: '7d', actual: $this->settings(values: ['share_default_expiry' => '1y'])->defaultExpiry());
		$this->assertSame(expected: 24, actual: $this->settings(values: ['share_reminder_hours' => 24])->reminderHours());
		$this->assertSame(expected: 48, actual: $this->settings(values: ['share_reminder_hours' => 0])->reminderHours());
		$this->assertSame(expected: 48, actual: $this->settings(values: ['share_reminder_hours' => 721])->reminderHours());
	}//end testConfiguredExpiryAndReminder()

	/**
	 * A configured list keeps its well formed words once each; a short list falls back to the built-in one.
	 *
	 * @return void
	 */
	public function testConfiguredWords(): void {
		$own = array_map(static fn (int $i): string => 'woord' . str_repeat('a', $i % 5) . chr(97 + ($i % 26)) . chr(97 + intdiv($i, 26)), range(0, 39));
		$raw = implode("\n", $own) . "\nEXTRAWOORD, x, met-streep, 123, " . $own[0];
		$words = $this->settings(values: ['share_passphrase_words' => $raw])->passphraseWords();

		$this->assertSame(expected: count(array_unique($own)) + 1, actual: count($words));
		$this->assertContains(needle: 'extrawoord', haystack: $words);
		$this->assertNotContains(needle: 'x', haystack: $words);
		$this->assertNotContains(needle: '123', haystack: $words);

		$short = $this->settings(values: ['share_passphrase_words' => 'een, twee, drie'])->passphraseWords();
		$this->assertSame(expected: LinkShareSenderSettings::BUILT_IN_WORDS, actual: $short);
	}//end testConfiguredWords()
}//end class
