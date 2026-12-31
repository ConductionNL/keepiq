<?php

/**
 * SettingsService: user preferences stored from booleans, unknown keys ignored,
 * and the per-area admin settings handed to AdminSettingsService.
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

use OCA\Keepiq\Service\AdminSettingsService;
use OCA\Keepiq\Service\SettingsService;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Storing user preferences and the per-area admin settings.
 *
 * @spec openspec/specs/user-settings/spec.md
 */
#[CoversClass(SettingsService::class)]
#[AllowMockObjectsWithoutExpectations]
class SettingsServicePreferencesTest extends TestCase {

	/**
	 * The user values written, as [key, value].
	 *
	 * @var array<int,array{0:string,1:string}>
	 */
	private array $written = [];

	/**
	 * The admin settings double.
	 *
	 * @var AdminSettingsService&MockObject
	 */
	private AdminSettingsService&MockObject $admin;

	/**
	 * The service under test.
	 *
	 * @var SettingsService
	 */
	private SettingsService $service;

	/**
	 * Set up the service over recording doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$config = $this->createStub(IConfig::class);
		$config->method('setUserValue')->willReturnCallback(function ($userId, $appId, $key, $value): void {
			$this->written[] = [$key, $value];
		});
		$config->method('getUserValue')->willReturnCallback(static fn ($userId, $appId, $key, $default = '') => $default);
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => $default);
		$this->admin = $this->createMock(AdminSettingsService::class);

		$this->service = new SettingsService(
			appConfig: $appConfig,
			config: $config,
			container: $this->createStub(ContainerInterface::class),
			groupManager: $this->createStub(IGroupManager::class),
			userSession: $this->createStub(IUserSession::class),
			logger: $this->createStub(LoggerInterface::class),
			adminSettings: $this->admin,
		);
	}//end setUp()

	/**
	 * Booleans are stored as '1' and '0'; keys that are not preferences are not stored.
	 *
	 * @return void
	 */
	public function testBooleansAreStoredAsOneAndZeroAndUnknownKeysAreIgnored(): void {
		$this->service->updateUserPreferences(
			userId: 'alice',
			data: ['notify_shares' => false, 'federation_receive' => true, 'is_admin' => true, 'default_view' => 'grid'],
		);

		$this->assertSame(
			[['notify_shares', '0'], ['federation_receive', '1'], ['default_view', 'grid']],
			$this->written
		);
	}//end testBooleansAreStoredAsOneAndZeroAndUnknownKeysAreIgnored()

	/**
	 * Reading and writing one admin area goes to AdminSettingsService for that area.
	 *
	 * @return void
	 */
	public function testAreaSettingsAreHandedToTheAdminSettings(): void {
		$this->admin->expects($this->once())->method('getAreaSettings')->with('sharing')->willReturn(['a' => 1]);
		$this->admin->expects($this->once())->method('updateAreaSettings')->with('sharing', ['a' => 2])->willReturn(['a' => 2]);

		$this->assertSame(['a' => 1], $this->service->getAreaSettings(area: 'sharing'));
		$this->assertSame(['a' => 2], $this->service->updateAreaSettings(area: 'sharing', data: ['a' => 2]));
	}//end testAreaSettingsAreHandedToTheAdminSettings()
}//end class
