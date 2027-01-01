<?php

/**
 * Unit tests for BackupSettings, which reads and validates the backup settings.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Backup
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/vault-backups/spec.md#requirement-administrator-schedules-vault-backups
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Backup;

use InvalidArgumentException;
use OCA\Keepiq\Backup\ArchiveCipher;
use OCA\Keepiq\Backup\BackupSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Tests for BackupSettings.
 */
class BackupSettingsTest extends TestCase {

	/**
	 * The app config.
	 *
	 * @var IAppConfig&MockObject
	 */
	private IAppConfig&MockObject $appConfig;

	/**
	 * The key validator, a stub unless a test replaces it with useCipherMock().
	 *
	 * @var ArchiveCipher&Stub
	 */
	private ArchiveCipher&Stub $cipher;

	/**
	 * The settings under test.
	 *
	 * @var BackupSettings
	 */
	private BackupSettings $settings;

	/**
	 * Set up the mocks and the settings.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->appConfig = $this->createMock(type: IAppConfig::class);
		$this->cipher    = $this->createStub(type: ArchiveCipher::class);
		$this->settings  = new BackupSettings(appConfig: $this->appConfig, cipher: $this->cipher);
	}//end setUp()

	/**
	 * Swap the cipher stub for a mock, for a test that counts its calls.
	 *
	 * @return ArchiveCipher&MockObject
	 */
	private function useCipherMock(): ArchiveCipher&MockObject {
		$cipher         = $this->createMock(type: ArchiveCipher::class);
		$this->cipher   = $cipher;
		$this->settings = new BackupSettings(appConfig: $this->appConfig, cipher: $cipher);

		return $cipher;
	}//end useCipherMock()

	/**
	 * Reading asks the app config for each key with its default.
	 *
	 * @return void
	 */
	public function testReadReturnsTheStoredValuesWithTheirDefaults(): void {
		$this->appConfig->expects($this->once())->method('getValueBool')->with('keepiq', BackupSettings::ENABLED, false)->willReturn(true);
		$this->appConfig->method('getValueInt')->willReturnMap([
			['keepiq', BackupSettings::INTERVAL, BackupSettings::INTERVAL_DEFAULT, false, 12],
			['keepiq', BackupSettings::RETENTION, BackupSettings::RETENTION_DEFAULT, false, 30],
		]);
		$this->appConfig->expects($this->once())->method('getValueString')->with('keepiq', BackupSettings::PUBLIC_KEY, '')->willReturn('PEM');

		$this->assertSame(
			expected: [
				BackupSettings::ENABLED => true,
				BackupSettings::INTERVAL => 12,
				BackupSettings::RETENTION => 30,
				BackupSettings::PUBLIC_KEY => 'PEM',
			],
			actual: $this->settings->read(),
		);
	}//end testReadReturnsTheStoredValuesWithTheirDefaults()

	/**
	 * A full valid save stores every key.
	 *
	 * @return void
	 */
	public function testUpdateStoresEveryValidKey(): void {
		$this->useCipherMock()->expects($this->once())->method('isValidPublicKey')->with('PEM')->willReturn(true);
		$this->appConfig->expects($this->once())->method('setValueBool')->with('keepiq', BackupSettings::ENABLED, true);
		$ints = [];
		$this->appConfig->expects($this->exactly(count: 2))->method('setValueInt')->willReturnCallback(
			function (string $app, string $key, int $value) use (&$ints): bool {
				$ints[$key] = $value;

				return true;
			}
		);
		$this->appConfig->expects($this->once())->method('setValueString')->with('keepiq', BackupSettings::PUBLIC_KEY, 'PEM');

		$this->settings->update(
			data: [
				BackupSettings::ENABLED => 'yes',
				BackupSettings::INTERVAL => '48',
				BackupSettings::RETENTION => 365,
				BackupSettings::PUBLIC_KEY => "  PEM\n",
			]
		);

		$this->assertSame(expected: [BackupSettings::INTERVAL => 48, BackupSettings::RETENTION => 365], actual: $ints);
	}//end testUpdateStoresEveryValidKey()

	/**
	 * Keys absent from the save are left alone.
	 *
	 * @return void
	 */
	public function testUpdateWritesOnlyTheKeysPresent(): void {
		$this->appConfig->expects($this->never())->method('setValueBool');
		$this->appConfig->expects($this->never())->method('setValueString');
		$this->appConfig->expects($this->once())->method('setValueInt')->with('keepiq', BackupSettings::RETENTION, 3);

		$this->settings->update(data: [BackupSettings::RETENTION => 3, 'other_key' => 'x']);
	}//end testUpdateWritesOnlyTheKeysPresent()

	/**
	 * An empty key clears the stored key without asking the cipher.
	 *
	 * @return void
	 */
	public function testUpdateClearsTheKeyWithAnEmptyValue(): void {
		$this->useCipherMock()->expects($this->never())->method('isValidPublicKey');
		$this->appConfig->expects($this->once())->method('setValueString')->with('keepiq', BackupSettings::PUBLIC_KEY, '');

		$this->settings->update(data: [BackupSettings::PUBLIC_KEY => '   ']);
	}//end testUpdateClearsTheKeyWithAnEmptyValue()

	/**
	 * Saves that must be refused.
	 *
	 * @return array<string, array{0: array<string,mixed>, 1: string}>
	 */
	public static function invalidSaves(): array {
		return [
			'enabled not a boolean' => [[BackupSettings::ENABLED => 'maybe'], 'backup_enabled must be true or false'],
			'interval zero'         => [[BackupSettings::INTERVAL => 0], 'backup_interval_hours must be between 1 and 8760'],
			'interval above max'    => [[BackupSettings::INTERVAL => 8761], 'backup_interval_hours must be between 1 and 8760'],
			'interval not a number' => [[BackupSettings::INTERVAL => 'daily'], 'backup_interval_hours must be between 1 and 8760'],
			'retention above max'   => [[BackupSettings::RETENTION => 366], 'backup_retention_count must be between 1 and 365'],
			'retention fractional'  => [[BackupSettings::RETENTION => '2.5'], 'backup_retention_count must be between 1 and 365'],
		];
	}//end invalidSaves()

	/**
	 * An out-of-range or malformed value is refused and nothing is stored.
	 *
	 * @param array<string,mixed> $data    The save
	 * @param string              $message The refusal
	 *
	 * @return void
	 */
	#[DataProvider('invalidSaves')]
	public function testUpdateRefusesAnInvalidValue(array $data, string $message): void {
		$this->appConfig->expects($this->never())->method('setValueBool');
		$this->appConfig->expects($this->never())->method('setValueInt');

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: $message);

		$this->settings->update(data: $data);
	}//end testUpdateRefusesAnInvalidValue()

	/**
	 * An unusable key is refused, and no other key of the same save is stored.
	 *
	 * @return void
	 */
	public function testUpdateRefusesAnUnusableKeyAndStoresNothing(): void {
		$this->cipher->method('isValidPublicKey')->willReturn(false);
		$this->appConfig->expects($this->never())->method('setValueBool');
		$this->appConfig->expects($this->never())->method('setValueInt');
		$this->appConfig->expects($this->never())->method('setValueString');

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'backup_recipient_public_key must be an RSA public key or certificate in PEM form');

		$this->settings->update(
			data: [
				BackupSettings::ENABLED => true,
				BackupSettings::INTERVAL => 24,
				BackupSettings::PUBLIC_KEY => 'not a key',
			]
		);
	}//end testUpdateRefusesAnUnusableKeyAndStoresNothing()
}//end class
