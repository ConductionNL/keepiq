<?php

/**
 * RotationPolicyService: configured maximum ages, unknown scopes, policy
 * deletion and the flag calls it hands on.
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

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\ExpiryPolicy;
use OCA\Keepiq\Db\ExpiryPolicyMapper;
use OCA\Keepiq\Db\RotationFlag;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Service\RotationFlagService;
use OCA\Keepiq\Service\RotationPolicyService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The edges of RotationPolicyService the scenario tests leave out.
 *
 * @spec openspec/specs/rotation-expiry-policies/spec.md#requirement-expiry-policies-with-admin-default-and-user-override
 */
#[CoversClass(RotationPolicyService::class)]
#[UsesClass(ExpiryPolicy::class)]
#[UsesClass(Secret::class)]
#[UsesClass(RotationFlag::class)]
#[AllowMockObjectsWithoutExpectations]
class RotationPolicyServiceEdgesTest extends TestCase {

	/**
	 * The policy mapper double.
	 *
	 * @var ExpiryPolicyMapper&MockObject
	 */
	private ExpiryPolicyMapper&MockObject $policies;

	/**
	 * The flag service double.
	 *
	 * @var RotationFlagService&MockObject
	 */
	private RotationFlagService&MockObject $flags;

	/**
	 * The user's own maximum age, as stored in the user config.
	 *
	 * @var string
	 */
	private string $userMax = '0';

	/**
	 * The administrator's default maximum age.
	 *
	 * @var int
	 */
	private int $adminMax = 0;

	/**
	 * Set up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->policies = $this->createMock(ExpiryPolicyMapper::class);
		$this->flags = $this->createMock(RotationFlagService::class);
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @return RotationPolicyService
	 */
	private function service(): RotationPolicyService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(
			fn (string $app, string $key, int $default = 0): int => $key === 'expiry_default_max_age_days' ? $this->adminMax : $default
		);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			fn ($userId, $app, $key, $default = ''): string => ($userId === 'alice' && $key === 'expiry_max_age_days') ? $this->userMax : (string)$default
		);

		return new RotationPolicyService(
			policyMapper: $this->policies,
			flagService: $this->flags,
			appConfig: $appConfig,
			eventDispatcher: null,
			config: $config,
		);
	}//end service()

	/**
	 * Alice's login secret, created on 1 January 2026.
	 *
	 * @return Secret
	 */
	private static function secret(): Secret {
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$secret->setTypeId('type-login');
		$secret->setFolderId('folder-1');
		$secret->setCreatedAt(new DateTime('2026-01-01T00:00:00Z'));
		return $secret;
	}//end secret()

	/**
	 * A policy of the given owner.
	 *
	 * @param string   $ownerId The owner
	 * @param string   $scope   The scope
	 * @param string   $scopeId What the scope names
	 * @param int|null $maxAge  The maximum age in days
	 *
	 * @return ExpiryPolicy
	 */
	private static function policy(string $ownerId, string $scope = 'type', string $scopeId = 'type-login', ?int $maxAge = 30): ExpiryPolicy {
		$policy = new ExpiryPolicy();
		$policy->setId('pol-1');
		$policy->setOwnerId($ownerId);
		$policy->setScope($scope);
		$policy->setScopeId($scopeId);
		$policy->setMaxAgeDays($maxAge);
		return $policy;
	}//end policy()

	/**
	 * The user's own maximum age sets the expiry when no policy applies.
	 *
	 * @return void
	 */
	public function testTheUsersOwnMaximumAgeSetsTheExpiry(): void {
		$this->policies->method('findApplicable')->willReturn([]);
		$this->userMax = '10';

		$this->assertEquals(new DateTime('2026-01-11T00:00:00Z'), $this->service()->resolveEffectiveExpiry(secret: self::secret()));
	}//end testTheUsersOwnMaximumAgeSetsTheExpiry()

	/**
	 * The administrator's default sets the expiry, and the earliest of user and admin wins.
	 *
	 * @return void
	 */
	public function testTheAdminDefaultCountsAndTheEarliestWins(): void {
		$this->policies->method('findApplicable')->willReturn([]);
		$this->adminMax = 20;
		$this->assertEquals(new DateTime('2026-01-21T00:00:00Z'), $this->service()->resolveEffectiveExpiry(secret: self::secret()));

		$this->userMax = '40';
		$this->assertEquals(new DateTime('2026-01-21T00:00:00Z'), $this->service()->resolveEffectiveExpiry(secret: self::secret()));

		$this->userMax = '5';
		$this->assertEquals(new DateTime('2026-01-06T00:00:00Z'), $this->service()->resolveEffectiveExpiry(secret: self::secret()));
	}//end testTheAdminDefaultCountsAndTheEarliestWins()

	/**
	 * A folder policy applies to the secret's folder; a policy of an unknown scope never applies.
	 *
	 * @return void
	 */
	public function testFolderPoliciesApplyAndUnknownScopesDoNot(): void {
		$this->policies->method('findApplicable')->willReturn([
			self::policy(ownerId: 'alice', scope: 'global', scopeId: '', maxAge: 1),
			self::policy(ownerId: 'alice', scope: 'folder', scopeId: 'folder-1', maxAge: 7),
		]);

		$this->assertEquals(new DateTime('2026-01-08T00:00:00Z'), $this->service()->resolveEffectiveExpiry(secret: self::secret()));
	}//end testFolderPoliciesApplyAndUnknownScopesDoNot()

	/**
	 * Listing returns the mapper's applicable rows for the caller.
	 *
	 * @return void
	 */
	public function testListingAsksForTheCallersPolicies(): void {
		$rows = [self::policy(ownerId: 'alice')];
		$this->policies->expects($this->once())->method('findApplicable')->with('alice')->willReturn($rows);

		$this->assertSame($rows, $this->service()->listPolicies(userId: 'alice'));
	}//end testListingAsksForTheCallersPolicies()

	/**
	 * An unknown policy and another user's policy are both not found; only the owner deletes.
	 *
	 * @return void
	 */
	public function testOnlyTheOwnerDeletesAPolicy(): void {
		$own = self::policy(ownerId: 'alice');
		$this->policies->method('findById')->willReturnCallback(
			static fn (string $id): ExpiryPolicy => $id === 'pol-1' ? $own : throw new DoesNotExistException('none')
		);
		$this->policies->expects($this->once())->method('delete')->with($own);

		foreach ([['nope', 'alice'], ['pol-1', 'bob']] as [$id, $userId]) {
			try {
				$this->service()->deletePolicy(policyId: $id, userId: $userId);
				$this->fail('Expected a refusal for ' . $id . ' by ' . $userId);
			} catch (InvalidArgumentException $exception) {
				$this->assertSame('Policy not found', $exception->getMessage());
			}
		}

		$this->service()->deletePolicy(policyId: 'pol-1', userId: 'alice');
	}//end testOnlyTheOwnerDeletesAPolicy()

	/**
	 * Open flags, dismiss and delete-for-secret go to the flag service with the same arguments.
	 *
	 * @return void
	 */
	public function testFlagCallsAreHandedOn(): void {
		$open = [new RotationFlag()];
		$this->flags->expects($this->once())->method('openFlags')->with('alice')->willReturn($open);
		$this->flags->expects($this->once())->method('dismiss')->with('flag-1', 'alice');
		$this->flags->expects($this->once())->method('deleteForSecret')->with('sec-1');

		$service = $this->service();
		$this->assertSame($open, $service->openFlags(userId: 'alice'));
		$service->dismiss(flagId: 'flag-1', userId: 'alice');
		$service->deleteForSecret(secretId: 'sec-1');
	}//end testFlagCallsAreHandedOn()
}//end class
