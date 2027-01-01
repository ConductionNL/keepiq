<?php

/**
 * Unit tests for PasswordPolicyService (org-password-policies).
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
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Defaults, validation bounds, persistence and the audit event of the org password policy.
 *
 * @spec openspec/changes/org-password-policies/specs/org-password-policies/spec.md
 */
class PasswordPolicyServiceTest extends TestCase {
	/** @var array<string,mixed> */
	private array $store = [];

	/** @var array<int,AuditEvent> */
	private array $events = [];

	private ?IUser $user = null;

	private PasswordPolicyService $service;

	/**
	 * In-memory app config that records every write, plus a capturing dispatcher.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store = [];
		$this->events = [];

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(
			fn (string $app, string $key, bool $default = false): bool => (bool)($this->store[$key] ?? $default)
		);
		$appConfig->method('getValueInt')->willReturnCallback(
			fn (string $app, string $key, int $default = 0): int => (int)($this->store[$key] ?? $default)
		);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => (string)($this->store[$key] ?? $default)
		);
		$appConfig->method('setValueBool')->willReturnCallback(function (string $app, string $key, bool $value): bool {
			$this->store[$key] = $value;
			return true;
		});
		$appConfig->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			$this->store[$key] = $value;
			return true;
		});
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->store[$key] = $value;
			return true;
		});

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			if ($event instanceof AuditEvent) {
				$this->events[] = $event;
			}
		});

		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(fn (): ?IUser => $this->user);

		$this->service = new PasswordPolicyService(
			appConfig: $appConfig,
			userSession: $session,
			eventDispatcher: $dispatcher,
		);
	}//end setUp()

	/**
	 * Nothing stored: the policy is off, the floors are the documented defaults and the exempt list is the default set.
	 *
	 * @return void
	 */
	public function testDefaultsWhenNothingIsStored(): void {
		$policy = $this->service->getPolicy();

		$this->assertFalse($policy['policy_enabled']);
		$this->assertSame(12, $policy['generator_min_length']);
		$this->assertSame(0, $policy['min_zxcvbn_score']);
		$this->assertFalse($policy['block_on_hibp_hit']);
		$this->assertTrue($policy['generator_allow_passphrase']);
		$this->assertFalse($policy['team_folder_auto_confirm']);
		$this->assertSame(
			['note', 'ssh_key', 'certificate', 'passkey', 'card', 'identity'],
			$policy['policy_exempt_types']
		);
		$this->assertSame(12, $policy['master_password_min_length']);
		$this->assertSame(3, $policy['master_password_min_score']);
	}//end testDefaultsWhenNothingIsStored()

	/**
	 * The master-password floors are stored as strings and come back as integers.
	 *
	 * @return void
	 */
	public function testMasterPasswordFloorsAreReadAsIntegers(): void {
		$this->store['master_password_min_length'] = '16';
		$this->store['master_password_min_score'] = '4';

		$policy = $this->service->getPolicy();

		$this->assertSame(16, $policy['master_password_min_length']);
		$this->assertSame(4, $policy['master_password_min_score']);
	}//end testMasterPasswordFloorsAreReadAsIntegers()

	/**
	 * The admin payload is the same reader as the user policy, without any vault policy keys when none are wired.
	 *
	 * @return void
	 */
	public function testAdminKeysEqualThePolicyKeysWithoutVaultPolicies(): void {
		$this->assertSame($this->service->readPolicyKeys(), $this->service->readAdminPolicyKeys());
		$this->assertCount(11, $this->service->readPolicyKeys());
	}//end testAdminKeysEqualThePolicyKeysWithoutVaultPolicies()

	/**
	 * A valid write persists every key it names and audits the before and after of exactly those keys.
	 *
	 * @return void
	 */
	public function testAValidWritePersistsAndAuditsBeforeAndAfter(): void {
		$this->service->updatePolicySettings([
			'policy_enabled' => true,
			'generator_min_length' => '16',
			'min_zxcvbn_score' => 3,
			'generator_require_symbol' => true,
			'policy_exempt_types' => ['note', '', 'card'],
		]);

		$this->assertTrue($this->store['policy_enabled']);
		$this->assertSame(16, $this->store['generator_min_length']);
		$this->assertSame(3, $this->store['min_zxcvbn_score']);
		$this->assertTrue($this->store['generator_require_symbol']);
		$this->assertSame('["note","card"]', $this->store['policy_exempt_types']);

		$this->assertCount(1, $this->events);
		$event = $this->events[0];
		$this->assertSame(AuditEventTypes::PASSWORD_POLICY_UPDATED, $event->getEventType());
		$this->assertSame('settings', $event->getObjectType());
		$this->assertSame('password_policy', $event->getObjectId());
		$this->assertSame('admin', $event->getActorId());

		$metadata = $event->getMetadata();
		$this->assertFalse($metadata['before']['policy_enabled']);
		$this->assertTrue($metadata['after']['policy_enabled']);
		$this->assertSame(12, $metadata['before']['generator_min_length']);
		$this->assertSame(16, $metadata['after']['generator_min_length']);
		$this->assertSame(['note', 'card'], $metadata['after']['policy_exempt_types']);
		$this->assertArrayNotHasKey('block_on_hibp_hit', $metadata['after']);
	}//end testAValidWritePersistsAndAuditsBeforeAndAfter()

	/**
	 * A payload with no policy key writes nothing and audits nothing.
	 *
	 * @return void
	 */
	public function testAPayloadWithoutPolicyKeysIsIgnored(): void {
		$this->service->updatePolicySettings(['unrelated' => 'x']);

		$this->assertSame([], $this->store);
		$this->assertSame([], $this->events);
	}//end testAPayloadWithoutPolicyKeysIsIgnored()

	/**
	 * A generator floor below eight characters is refused and nothing is stored or audited.
	 *
	 * @return void
	 */
	public function testAGeneratorFloorBelowEightIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('generator_min_length must be at least 8');

		try {
			$this->service->updatePolicySettings(['generator_min_length' => 7]);
		} finally {
			$this->assertArrayNotHasKey('generator_min_length', $this->store);
			$this->assertSame([], $this->events);
		}
	}//end testAGeneratorFloorBelowEightIsRefused()

	/**
	 * The lowest accepted generator floor is eight.
	 *
	 * @return void
	 */
	public function testAGeneratorFloorOfEightIsAccepted(): void {
		$this->service->updatePolicySettings(['generator_min_length' => 8]);

		$this->assertSame(8, $this->store['generator_min_length']);
	}//end testAGeneratorFloorOfEightIsAccepted()

	/**
	 * The strength score must lie between 0 and 4 inclusive.
	 *
	 * @return void
	 */
	public function testTheScoreFloorBoundsAreZeroToFour(): void {
		$this->service->updatePolicySettings(['min_zxcvbn_score' => 4]);
		$this->assertSame(4, $this->store['min_zxcvbn_score']);

		foreach ([5, -1] as $bad) {
			try {
				$this->service->updatePolicySettings(['min_zxcvbn_score' => $bad]);
				$this->fail('A score of ' . $bad . ' must be refused');
			} catch (InvalidArgumentException $e) {
				$this->assertSame('min_zxcvbn_score must be between 0 and 4', $e->getMessage());
			}
		}

		$this->assertSame(4, $this->store['min_zxcvbn_score']);
	}//end testTheScoreFloorBoundsAreZeroToFour()

	/**
	 * Blocking on a breach hit needs the instance-wide breach check; without it the write is refused.
	 *
	 * @return void
	 */
	public function testBlockingOnBreachNeedsTheBreachCheckGate(): void {
		try {
			$this->service->updatePolicySettings(['block_on_hibp_hit' => true]);
			$this->fail('Blocking without the breach check gate must be refused');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('block_on_hibp_hit requires breach_check_enabled', $e->getMessage());
		}

		$this->assertArrayNotHasKey('block_on_hibp_hit', $this->store);

		$this->store['breach_check_enabled'] = true;
		$this->service->updatePolicySettings(['block_on_hibp_hit' => true]);
		$this->assertTrue($this->store['block_on_hibp_hit']);
	}//end testBlockingOnBreachNeedsTheBreachCheckGate()

	/**
	 * Switching the block off is always allowed, with the gate off too.
	 *
	 * @return void
	 */
	public function testSwitchingTheBreachBlockOffNeedsNoGate(): void {
		$this->service->updatePolicySettings(['block_on_hibp_hit' => false]);

		$this->assertFalse($this->store['block_on_hibp_hit']);
	}//end testSwitchingTheBreachBlockOffNeedsNoGate()

	/**
	 * A write without a signed-in user is audited as the system actor.
	 *
	 * @return void
	 */
	public function testAWriteWithoutAUserIsAuditedAsSystem(): void {
		$this->user = null;

		$this->service->updatePolicySettings(['team_folder_auto_confirm' => true]);

		$this->assertTrue($this->store['team_folder_auto_confirm']);
		$this->assertCount(1, $this->events);
		$this->assertSame('system', $this->events[0]->getActorId());
	}//end testAWriteWithoutAUserIsAuditedAsSystem()
}//end class
