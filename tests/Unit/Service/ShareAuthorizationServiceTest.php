<?php

/**
 * Unit tests for ShareAuthorizationService's fallbacks: without a share-target
 * mapper a re-share is refused and the named secret is its own share source,
 * and a copy that resolves to more than one share row is refused as not found.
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

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The share-target fallbacks of ShareAuthorizationService.
 *
 * @spec openspec/specs/link-sharing/spec.md#requirement-who-may-create-a-link-share
 */
#[AllowMockObjectsWithoutExpectations]
class ShareAuthorizationServiceTest extends TestCase {
	use ShareRowJudgeFixture;

	/**
	 * A secret held by bob, as a copy or a source.
	 *
	 * @return Secret
	 */
	private function secret(): Secret {
		$secret = new Secret();
		$secret->setId('s1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('bob');

		return $secret;
	}//end secret()

	/**
	 * Build the service, with or without a share-target mapper.
	 *
	 * @param ShareTargetMapper|null $targets The share-target mapper, or null for none
	 *
	 * @return ShareAuthorizationService
	 */
	private function service(?ShareTargetMapper $targets): ShareAuthorizationService {
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->method('findById')->willReturn($this->secret());

		return new ShareAuthorizationService(
			secretMapper: $secrets,
			delegationMapper: $this->createStub(SecretDelegationMapper::class),
			rowJudge: $this->shareRowJudge(targets: $targets, secrets: $secrets),
		);
	}//end service()

	/**
	 * A secret no share row names is its owner's own, so its owner may share it onward.
	 *
	 * @return void
	 */
	public function testASecretNoShareRowNamesMayBeResharedByItsOwner(): void {
		$this->service(targets: null)->assertMayReshare(secretId: 's1', userId: 'bob');
		$this->addToAssertionCount(1);
	}//end testASecretNoShareRowNamesMayBeResharedByItsOwner()

	/**
	 * Without a share-target mapper the named secret is its own share source.
	 *
	 * @return void
	 */
	public function testTheNamedSecretIsTheSourceWithoutAShareTargetMapper(): void {
		$secret = $this->secret();

		$this->assertSame(expected: $secret, actual: $this->service(targets: null)->resolveShareSource(secret: $secret, userId: 'bob'));
	}//end testTheNamedSecretIsTheSourceWithoutAShareTargetMapper()

	/**
	 * A copy that resolves to two share rows has no single grant to judge: refused as not found.
	 *
	 * @return void
	 */
	public function testACopyWithTwoShareRowsIsRefusedAsNotFound(): void {
		$targets = $this->createStub(ShareTargetMapper::class);
		$targets->method('findByRecipientSecret')->willThrowException(new MultipleObjectsReturnedException('two rows'));

		$this->expectException(exception: DoesNotExistException::class);
		$this->expectExceptionMessage(message: 'Secret not found');

		$this->service(targets: $targets)->assertMayReshare(secretId: 's1', userId: 'bob');
	}//end testACopyWithTwoShareRowsIsRefusedAsNotFound()
}//end class
