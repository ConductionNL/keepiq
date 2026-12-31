<?php

/**
 * Unit tests for the extension passkey settings the admin writes.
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
use OCA\Keepiq\Service\ExtensionSettings;
use OCA\Keepiq\Service\TrustedExtensionOrigins;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The origin list is validated and stored as JSON, and the switch must be a real boolean.
 */
#[AllowMockObjectsWithoutExpectations]
class ExtensionSettingsPasskeysTest extends TestCase {

	/**
	 * The settings and the writes they made.
	 *
	 * @param array<int,array{0:string,1:mixed}> $writes Filled with each written key and value.
	 *
	 * @return ExtensionSettings
	 */
	private function settings(array &$writes): ExtensionSettings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$writes): bool {
				$writes[] = [$key, $value];
				return true;
			}
		);
		$config->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value) use (&$writes): bool {
				$writes[] = [$key, $value];
				return true;
			}
		);

		return new ExtensionSettings($config, new TrustedExtensionOrigins($config));
	}//end settings()

	/**
	 * A valid origin list and switch are both stored.
	 *
	 * @return void
	 */
	public function testOriginsAndSwitchArePersisted(): void {
		$origin = 'chrome-extension://'.str_repeat('a', 32);
		$writes = [];
		$this->settings(writes: $writes)->update(['extension_passkeys_enabled' => true, 'extension_passkey_origins' => [$origin]]);

		$this->assertSame(
			[[TrustedExtensionOrigins::ORIGINS_KEY, (string)json_encode([$origin])], [TrustedExtensionOrigins::ENABLED_KEY, true]],
			$writes
		);
	}//end testOriginsAndSwitchArePersisted()

	/**
	 * Input without either key writes nothing.
	 *
	 * @return void
	 */
	public function testNothingIsWrittenWithoutTheKeys(): void {
		$writes = [];
		$this->settings(writes: $writes)->update([]);

		$this->assertSame([], $writes);
	}//end testNothingIsWrittenWithoutTheKeys()

	/**
	 * A switch that is not a boolean is refused, even as the string "true".
	 *
	 * @return void
	 */
	public function testANonBooleanSwitchIsRefused(): void {
		$writes = [];
		$settings = $this->settings(writes: $writes);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('extension_passkeys_enabled must be true or false');
		try {
			$settings->update(['extension_passkeys_enabled' => 'true']);
		} finally {
			$this->assertSame([], $writes);
		}
	}//end testANonBooleanSwitchIsRefused()

	/**
	 * An origin that is not an exact extension origin is refused and nothing is written.
	 *
	 * @return void
	 */
	public function testAnInvalidOriginIsRefused(): void {
		$writes = [];
		$settings = $this->settings(writes: $writes);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Not an exact extension origin: https://example.com');
		try {
			$settings->update(['extension_passkey_origins' => ['https://example.com'], 'extension_passkeys_enabled' => true]);
		} finally {
			$this->assertSame([], $writes);
		}
	}//end testAnInvalidOriginIsRefused()
}//end class
