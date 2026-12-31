<?php

/**
 * Unit tests for the auto-confirm policy switch (admin-auto-confirm-members §1.1).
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

use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\AdminSettingsService;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The switch is off by default, readable by every user, written by the
 * admin settings and audited with a before and after value.
 */
#[AllowMockObjectsWithoutExpectations]
class AdminSettingsServiceTest extends TestCase {
	/** @var IAppConfig&MockObject */
	private IAppConfig $appConfig;

	/** @var array<string,bool> */
	private array $bools = [];

	/** @var array<int,AuditEvent> */
	private array $events = [];

	private AdminSettingsService $service;

	/**
	 * Build the real settings service over an in-memory bool store.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueInt')->willReturnArgument(2);
		$this->appConfig->method('getValueString')->willReturnArgument(2);
		$this->appConfig->method('getValueBool')->willReturnCallback(
			fn (string $app, string $key, bool $default): bool => ($this->bools[$key] ?? $default)
		);
		$this->appConfig->method('setValueBool')->willReturnCallback(
			function (string $app, string $key, bool $value): bool {
				$this->bools[$key] = $value;
				return true;
			}
		);

		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			if ($event instanceof AuditEvent) {
				$this->events[] = $event;
			}
		});
		$admin = $this->createStub(IUser::class);
		$admin->method('getUID')->willReturn('admin');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($admin);

		$this->service = new AdminSettingsService(
			appConfig: $this->appConfig,
			container: $this->createStub(ContainerInterface::class),
			userSession: $session,
			logger: $this->createStub(LoggerInterface::class),
			eventDispatcher: $dispatcher,
		);
	}//end setUp()

	/**
	 * Off by default, in both the admin payload and the user policy.
	 *
	 * @return void
	 */
	public function testAutoConfirmIsOffByDefault(): void {
		$this->assertFalse($this->service->getAdminSettings()['team_folder_auto_confirm']);
		$this->assertFalse($this->service->getPolicy()['team_folder_auto_confirm']);
	}//end testAutoConfirmIsOffByDefault()

	/**
	 * Scenario "Administrator turns on automatic confirmation": the policy
	 * reads true and one policy audit event records before and after.
	 *
	 * @return void
	 */
	public function testSwitchingOnIsStoredExposedAndAudited(): void {
		$this->service->updateAdminSettings(['team_folder_auto_confirm' => true]);

		$this->assertTrue($this->service->getPolicy()['team_folder_auto_confirm']);
		$this->assertCount(1, $this->events);
		$this->assertSame(AuditEventTypes::PASSWORD_POLICY_UPDATED, $this->events[0]->getEventType());
		$metadata = $this->events[0]->getMetadata();
		$this->assertSame(['team_folder_auto_confirm' => false], $metadata['before']);
		$this->assertSame(['team_folder_auto_confirm' => true], $metadata['after']);
	}//end testSwitchingOnIsStoredExposedAndAudited()
	/**
	 * Passphrases are allowed by default, in both the admin payload and the
	 * user policy, and switching them off is stored, exposed and audited.
	 *
	 * @return void
	 */
	public function testPassphraseSwitchDefaultsOnAndIsAudited(): void {
		$this->assertTrue($this->service->getAdminSettings()['generator_allow_passphrase']);
		$this->assertTrue($this->service->getPolicy()['generator_allow_passphrase']);

		$this->service->updateAdminSettings(['generator_allow_passphrase' => false]);

		$this->assertFalse($this->service->getPolicy()['generator_allow_passphrase']);
		$this->assertCount(1, $this->events);
		$metadata = $this->events[0]->getMetadata();
		$this->assertSame(['generator_allow_passphrase' => true], $metadata['before']);
		$this->assertSame(['generator_allow_passphrase' => false], $metadata['after']);
	}//end testPassphraseSwitchDefaultsOnAndIsAudited()

	/**
	 * The "enforce expiry policy" switch is gone (keepiq#746): the earliest
	 * expiry always wins, so there is nothing to enforce. The admin payload
	 * no longer carries it, and an update naming it stores nothing.
	 *
	 * @return void
	 */
	public function testTheExpiryEnforceSwitchIsGone(): void {
		$this->assertArrayNotHasKey('expiry_policy_enforced', $this->service->getAdminSettings());

		$this->service->updateAdminSettings(['expiry_policy_enforced' => true]);

		$this->assertArrayNotHasKey('expiry_policy_enforced', $this->bools);
		$this->assertArrayNotHasKey('expiry_policy_enforced', $this->service->getAdminSettings());
	}//end testTheExpiryEnforceSwitchIsGone()
}//end class
