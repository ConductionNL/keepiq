<?php

/**
 * Share authorisation guards: who may reshare, who is a delegate, how a copy grades.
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
use OCA\Keepiq\Db\SecretDelegation;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\ShareRowVerdict;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests the authorisation decisions of ShareAuthorizationService that the reshare, source and grade paths share.
 *
 * @covers \OCA\Keepiq\Service\ShareAuthorizationService
 * @uses   \OCA\Keepiq\Service\ShareRowVerdict
 * @uses   \OCA\Keepiq\Db\Secret
 * @uses   \OCA\Keepiq\Db\ShareTarget
 * @uses   \OCA\Keepiq\Db\StringPrimaryKey
 */
#[CoversClass(ShareAuthorizationService::class)]
#[UsesClass(ShareRowVerdict::class)]
#[UsesClass(Secret::class)]
#[UsesClass(ShareTarget::class)]
#[UsesClass(SecretDelegation::class)]
final class ShareAuthorizationGuardsTest extends TestCase {

	/**
	 * The secret mapper.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper&MockObject $secrets;

	/**
	 * The delegation mapper.
	 *
	 * @var SecretDelegationMapper&MockObject
	 */
	private SecretDelegationMapper&MockObject $delegations;

	/**
	 * Alice's source secret.
	 *
	 * @var Secret
	 */
	private Secret $source;

	/**
	 * Bob's received copy of it.
	 *
	 * @var Secret
	 */
	private Secret $copy;

	/**
	 * Wire a trusted share row from alice's source to bob's copy.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->secrets     = $this->createMock(originalClassName: SecretMapper::class);
		$this->delegations = $this->createMock(originalClassName: SecretDelegationMapper::class);
		$this->source      = $this->secret(id: 'src-1', ownerId: 'alice');
		$this->copy        = $this->secret(id: 'copy-bob', ownerId: 'bob');

		$row = new ShareTarget();
		$row->setSourceSecretId('src-1');
		$row->setSecretId('copy-bob');
		$row->setTargetUserId('bob');
		$verdict = new ShareRowVerdict(state: ShareRowVerdict::TRUSTED, row: $row);
		$judge   = $this->createMock(originalClassName: ShareRowJudge::class);
		$judge->method('forCopy')->willReturn($verdict);
		$judge->method('forPair')->willReturn($verdict);

		$this->secrets->method('findById')->willReturnCallback(
			fn (string $id): Secret => match ($id) {
				'src-1' => $this->source,
				'copy-bob' => $this->copy,
				default => throw new DoesNotExistException('no such secret'),
			}
		);

		$this->service = new ShareAuthorizationService(
			secretMapper: $this->secrets,
			delegationMapper: $this->delegations,
			rowJudge: $judge,
		);
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @var ShareAuthorizationService
	 */
	private ShareAuthorizationService $service;

	/**
	 * A user who is neither the owner nor a delegate of the source gets "not found".
	 *
	 * @return void
	 */
	public function testAStrangerIsToldTheSecretIsNotFound(): void {
		$this->delegations->method('findActiveBySecretAndUser')->willThrowException(new DoesNotExistException('none'));

		$this->expectException(exception: DoesNotExistException::class);
		$this->expectExceptionMessage(message: 'Secret not found');
		$this->service->assertMayReshare(secretId: 'copy-bob', userId: 'carol');
	}//end testAStrangerIsToldTheSecretIsNotFound()

	/**
	 * A delegate who names someone else's copy is told it is not found.
	 *
	 * @return void
	 */
	public function testADelegateMayNotShareFromACopyThatIsNotTheirs(): void {
		$this->delegations->method('findActiveBySecretAndUser')->willReturn(new SecretDelegation());

		$this->expectException(exception: DoesNotExistException::class);
		$this->expectExceptionMessage(message: 'Secret not found');
		$this->service->assertMayReshare(secretId: 'copy-bob', userId: 'dave');
	}//end testADelegateMayNotShareFromACopyThatIsNotTheirs()

	/**
	 * A delegate the row was shared to resolves a copy to its source.
	 *
	 * @return void
	 */
	public function testADelegateTheRowWasSharedToResolvesTheSource(): void {
		$this->delegations->method('findActiveBySecretAndUser')->willReturn(new SecretDelegation());

		$this->assertSame(expected: $this->source, actual: $this->service->resolveShareSource(secret: $this->copy, userId: 'bob'));
	}//end testADelegateTheRowWasSharedToResolvesTheSource()

	/**
	 * A plain recipient, who is no delegate, keeps the copy as it is.
	 *
	 * @return void
	 */
	public function testAPlainRecipientKeepsTheCopy(): void {
		$this->delegations->method('findActiveBySecretAndUser')->willThrowException(new DoesNotExistException('none'));

		$this->assertSame(expected: $this->copy, actual: $this->service->resolveShareSource(secret: $this->copy, userId: 'bob'));
	}//end testAPlainRecipientKeepsTheCopy()

	/**
	 * A user the row was not shared to keeps the secret as it is, even as a delegate.
	 *
	 * @return void
	 */
	public function testAUserTheRowWasNotSharedToKeepsTheSecret(): void {
		$this->delegations->method('findActiveBySecretAndUser')->willReturn(new SecretDelegation());

		$this->assertSame(expected: $this->copy, actual: $this->service->resolveShareSource(secret: $this->copy, userId: 'dave'));
	}//end testAUserTheRowWasNotSharedToKeepsTheSecret()

	/**
	 * The owner of the source, whom the row names, is not a delegate: the copy stays.
	 *
	 * @return void
	 */
	public function testTheOwnerOfTheSourceIsNotTreatedAsADelegate(): void {
		$this->source->setOwnerId('bob');
		$this->delegations->method('findActiveBySecretAndUser')->willReturn(new SecretDelegation());

		$this->assertSame(expected: $this->copy, actual: $this->service->resolveShareSource(secret: $this->copy, userId: 'bob'));
	}//end testTheOwnerOfTheSourceIsNotTreatedAsADelegate()

	/**
	 * A use-only copy never grades above none.
	 *
	 * @return void
	 */
	public function testAUseOnlyCopyGradesAsNone(): void {
		$this->copy->setUseOnly(true);

		$this->assertSame(expected: 'none', actual: $this->service->copyGrade(source: $this->source, userId: 'bob'));
	}//end testAUseOnlyCopyGradesAsNone()

	/**
	 * A read-only copy never grades above none.
	 *
	 * @return void
	 */
	public function testAReadOnlyCopyGradesAsNone(): void {
		$this->copy->setReadOnly(true);

		$this->assertSame(expected: 'none', actual: $this->service->copyGrade(source: $this->source, userId: 'bob'));
	}//end testAReadOnlyCopyGradesAsNone()

	/**
	 * A user-owned secret.
	 *
	 * @param string $id      The id
	 * @param string $ownerId The owner
	 *
	 * @return Secret
	 */
	private function secret(string $id, string $ownerId): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setOwnerType('user');
		$secret->setOwnerId($ownerId);
		return $secret;
	}//end secret()
}//end class
