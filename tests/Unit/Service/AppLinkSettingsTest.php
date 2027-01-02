<?php

/**
 * Unit tests for AppLinkSettings.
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
use OCA\Keepiq\Service\AppLinkSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Apple Team ID setting.
 *
 */
#[CoversClass(AppLinkSettings::class)]
class AppLinkSettingsTest extends TestCase {

	/**
	 * A valid Team ID is stored trimmed and in capitals.
	 *
	 * @return void
	 */
	public function testStoresATrimmedUppercaseTeamId(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueString')->with('keepiq', 'ios_team_id', 'ABCDE12345');

		(new AppLinkSettings(appConfig: $config))->update(data: ['ios_team_id' => ' abcde12345 ']);
	}//end testStoresATrimmedUppercaseTeamId()

	/**
	 * An empty value clears the Team ID.
	 *
	 * @return void
	 */
	public function testEmptyValueClearsTheTeamId(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->once())->method('setValueString')->with('keepiq', 'ios_team_id', '');

		(new AppLinkSettings(appConfig: $config))->update(data: ['ios_team_id' => null]);
	}//end testEmptyValueClearsTheTeamId()

	/**
	 * Input without the key changes nothing.
	 *
	 * @return void
	 */
	public function testInputWithoutTheKeyWritesNothing(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->never())->method('setValueString');

		(new AppLinkSettings(appConfig: $config))->update(data: ['breach_check_enabled' => true]);
	}//end testInputWithoutTheKeyWritesNothing()

	/**
	 * A malformed or non-text Team ID is refused and nothing is stored.
	 *
	 * @param mixed $value The refused input
	 *
	 * @return void
	 */
	#[DataProvider('refusedValues')]
	public function testRefusesAnInvalidTeamId(mixed $value): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects($this->never())->method('setValueString');

		$this->expectException(InvalidArgumentException::class);
		(new AppLinkSettings(appConfig: $config))->update(data: ['ios_team_id' => $value]);
	}//end testRefusesAnInvalidTeamId()

	/**
	 * Inputs that are not a Team ID.
	 *
	 * @return array<string,array<int,mixed>>
	 */
	public static function refusedValues(): array {
		return [
			'too short' => ['ABC123'],
			'symbols' => ['ABCDE-2345'],
			'too long' => ['ABCDE123456'],
			'a number' => [1234567890],
		];
	}//end refusedValues()

	/**
	 * Read returns the stored Team ID under its key.
	 *
	 * @return void
	 */
	public function testReadReturnsTheStoredTeamId(): void {
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueString')->willReturnMap([['keepiq', 'ios_team_id', '', 'ABCDE12345']]);

		$this->assertSame(['ios_team_id' => 'ABCDE12345'], (new AppLinkSettings(appConfig: $config))->read());
	}//end testReadReturnsTheStoredTeamId()
}//end class
