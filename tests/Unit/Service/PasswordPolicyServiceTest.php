<?php

/**
 * Unit tests for PasswordPolicyService.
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
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\PasswordPolicyService;
use OCA\Keepiq\Service\VaultPolicyService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * The password policy reads its defaults, validates the floors an
 * administrator sets, refuses blocking on breaches without the breach gate,
 * and audits exactly the keys that changed, before and after.
 *
 * @covers \OCA\Keepiq\Service\PasswordPolicyService
 * @uses   \OCA\Keepiq\Event\Audit\AuditEvent
 * @uses   \OCA\Keepiq\Event\Audit\AuditEventFactory
 */
class PasswordPolicyServiceTest extends TestCase {
	/**
	 * The stored app config values, keyed by config key.
	 *
	 * @var array<string,mixed>
	 */
	private array $store = [];

	/**
	 * Every audit event the service dispatched.
	 *
	 * @var list<AuditEvent>
	 */
	private array $events = [];

	/**
	 * An app config backed by $this->store, for the keepiq app only.
	 *
	 * @return IAppConfig
	 */
	private function appConfig(): IAppConfig {
		$config = $this->createMock(IAppConfig::class);
		$get = function (string $app, string $key, mixed $default): mixed {
			$this->assertSame('keepiq', $app);
			return array_key_exists($key, $this->store) === true ? $this->store[$key] : $default;
		};
		$set = function (string $app, string $key, mixed $value): bool {
			$this->assertSame('keepiq', $app);
			$this->store[$key] = $value;
			return true;
		};
		$config->method('getValueString')->willReturnCallback($get);
		$config->method('getValueBool')->willReturnCallback($get);
		$config->method('getValueInt')->willReturnCallback($get);
		$config->method('setValueString')->willReturnCallback($set);
		$config->method('setValueBool')->willReturnCallback($set);
		$config->method('setValueInt')->willReturnCallback($set);

		return $config;
	}//end appConfig()

	/**
	 * The service under test, signed in as the given user.
	 *
	 * @param string|null             $uid    The signed-in user, or null for none
	 * @param VaultPolicyService|null $vaults The vault policies, if any
	 *
	 * @return PasswordPolicyService
	 */
	private function service(?string $uid = 'admin', ?VaultPolicyService $vaults = null): PasswordPolicyService {
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}
		$session->method('getUser')->willReturn($user);

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (AuditEvent $event): void {
			$this->events[] = $event;
		});

		return new PasswordPolicyService(
			appConfig: $this->appConfig(),
			userSession: $session,
			eventDispatcher: $dispatcher,
			vaultPolicies: $vaults,
		);
	}//end service()

	public function testDefaultsWhenNothingIsStored(): void {
		$policy = $this->service()->getPolicy();

		$this->assertSame(12, $policy['master_password_min_length']);
		$this->assertSame(3, $policy['master_password_min_score']);
		$this->assertFalse($policy['policy_enabled']);
		$this->assertSame(12, $policy['generator_min_length']);
		$this->assertTrue($policy['generator_allow_passphrase']);
		$this->assertFalse($policy['generator_require_symbol']);
		$this->assertSame(0, $policy['min_zxcvbn_score']);
		$this->assertFalse($policy['block_on_hibp_hit']);
		$this->assertFalse($policy['team_folder_auto_confirm']);
		$this->assertSame(
			['note', 'ssh_key', 'certificate', 'passkey', 'card', 'identity'],
			$policy['policy_exempt_types']
		);
	}//end testDefaultsWhenNothingIsStored()

	public function testStoredMasterPasswordFloorsAreReadAsNumbers(): void {
		$this->store['master_password_min_length'] = '16';
		$this->store['master_password_min_score'] = '4';

		$policy = $this->service()->getPolicy();

		$this->assertSame(16, $policy['master_password_min_length']);
		$this->assertSame(4, $policy['master_password_min_score']);
	}//end testStoredMasterPasswordFloorsAreReadAsNumbers()

	public function testVaultPoliciesAreMergedOnlyForAUser(): void {
		$vaults = $this->createMock(VaultPolicyService::class);
		$vaults->expects($this->once())
			->method('effectiveFor')
			->with('bob')
			->willReturn(['vault_export_blocked' => true]);
		$service = $this->service(vaults: $vaults);

		$this->assertArrayNotHasKey('vault_export_blocked', $service->getPolicy());
		$this->assertTrue($service->getPolicy('bob')['vault_export_blocked']);
	}//end testVaultPoliciesAreMergedOnlyForAUser()

	public function testAdminKeysAddTheVaultPolicyListsWhenPresent(): void {
		$this->assertArrayHasKey('policy_enabled', $this->service()->readAdminPolicyKeys());

		$vaults = $this->createMock(VaultPolicyService::class);
		$vaults->method('read')->willReturn(['vault_export_groups' => ['finance']]);

		$keys = $this->service(vaults: $vaults)->readAdminPolicyKeys();

		$this->assertSame(['finance'], $keys['vault_export_groups']);
		$this->assertArrayHasKey('generator_min_length', $keys);
	}//end testAdminKeysAddTheVaultPolicyListsWhenPresent()

	public function testUpdateWritesTheValuesAndAuditsOnlyTheTouchedKeys(): void {
		$service = $this->service('alice');

		$service->updatePolicySettings(
			[
				'policy_enabled' => 1,
				'generator_min_length' => '20',
				'min_zxcvbn_score' => 2,
				'policy_exempt_types' => ['note', '', 7],
				'not_a_policy_key' => 'ignored',
			]
		);

		$this->assertTrue($this->store['policy_enabled']);
		$this->assertSame(20, $this->store['generator_min_length']);
		$this->assertSame(2, $this->store['min_zxcvbn_score']);
		$this->assertSame('["note","7"]', $this->store['policy_exempt_types']);
		$this->assertArrayNotHasKey('not_a_policy_key', $this->store);

		$this->assertCount(1, $this->events);
		$event = $this->events[0];
		$this->assertSame(AuditEventTypes::PASSWORD_POLICY_UPDATED, $event->getEventType());
		$this->assertSame('alice', $event->getActorId());
		$this->assertSame('settings', $event->getObjectType());
		$this->assertSame('password_policy', $event->getObjectId());
		$metadata = $event->getMetadata();
		$this->assertSame(
			[
				'policy_enabled' => false,
				'generator_min_length' => 12,
				'min_zxcvbn_score' => 0,
				'policy_exempt_types' => ['note', 'ssh_key', 'certificate', 'passkey', 'card', 'identity'],
			],
			$metadata['before']
		);
		$this->assertSame(
			[
				'policy_enabled' => true,
				'generator_min_length' => 20,
				'min_zxcvbn_score' => 2,
				'policy_exempt_types' => ['note', '7'],
			],
			$metadata['after']
		);
	}//end testUpdateWritesTheValuesAndAuditsOnlyTheTouchedKeys()

	public function testUpdateWithoutPolicyKeysWritesAndAuditsNothing(): void {
		$vaults = $this->createMock(VaultPolicyService::class);
		$vaults->expects($this->once())->method('update')->with(['vault_export_groups' => ['finance']]);

		$this->service(vaults: $vaults)->updatePolicySettings(['vault_export_groups' => ['finance']]);

		$this->assertSame([], $this->store);
		$this->assertSame([], $this->events);
	}//end testUpdateWithoutPolicyKeysWritesAndAuditsNothing()

	public function testWithoutASignedInUserTheSystemIsTheActor(): void {
		$this->service(null)->updatePolicySettings(['team_folder_auto_confirm' => true]);

		$this->assertTrue($this->store['team_folder_auto_confirm']);
		$this->assertSame('system', $this->events[0]->getActorId());
	}//end testWithoutASignedInUserTheSystemIsTheActor()

	public function testGeneratorLengthBelowEightIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('generator_min_length must be at least 8');

		try {
			$this->service()->updatePolicySettings(['generator_min_length' => 7]);
		} finally {
			$this->assertArrayNotHasKey('generator_min_length', $this->store);
			$this->assertSame([], $this->events);
		}
	}//end testGeneratorLengthBelowEightIsRefused()

	public function testGeneratorLengthOfEightIsAccepted(): void {
		$this->service()->updatePolicySettings(['generator_min_length' => 8]);

		$this->assertSame(8, $this->store['generator_min_length']);
	}//end testGeneratorLengthOfEightIsAccepted()

	public function testStrengthScoreOutsideZeroToFourIsRefused(): void {
		foreach ([-1, 5] as $score) {
			try {
				$this->service()->updatePolicySettings(['min_zxcvbn_score' => $score]);
				$this->fail("score {$score} was accepted");
			} catch (InvalidArgumentException $e) {
				$this->assertSame('min_zxcvbn_score must be between 0 and 4', $e->getMessage());
			}
		}
		$this->assertArrayNotHasKey('min_zxcvbn_score', $this->store);

		$this->service()->updatePolicySettings(['min_zxcvbn_score' => 4]);
		$this->assertSame(4, $this->store['min_zxcvbn_score']);
	}//end testStrengthScoreOutsideZeroToFourIsRefused()

	public function testBlockingOnBreachesNeedsTheBreachCheckGate(): void {
		try {
			$this->service()->updatePolicySettings(['block_on_hibp_hit' => true]);
			$this->fail('blocking was accepted without the breach check gate');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('breach_check_enabled', $e->getMessage());
		}
		$this->assertArrayNotHasKey('block_on_hibp_hit', $this->store);

		$this->store['breach_check_enabled'] = true;
		$this->service()->updatePolicySettings(['block_on_hibp_hit' => true]);

		$this->assertTrue($this->store['block_on_hibp_hit']);
	}//end testBlockingOnBreachesNeedsTheBreachCheckGate()

	public function testSwitchingBreachBlockingOffNeedsNoGate(): void {
		$this->service()->updatePolicySettings(['block_on_hibp_hit' => false]);

		$this->assertFalse($this->store['block_on_hibp_hit']);
	}//end testSwitchingBreachBlockingOffNeedsNoGate()
}//end class
