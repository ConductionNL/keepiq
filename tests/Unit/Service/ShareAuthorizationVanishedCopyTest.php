<?php

/**
 * Share authorisation when the secret a trusted row names is gone.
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
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\ShareRowVerdict;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A trusted row whose source or copy vanished leads nowhere, and a copy
 * outside any shared group grades as no write.
 */
#[CoversClass(ShareAuthorizationService::class)]
#[UsesClass(ShareRowVerdict::class)]
#[UsesClass(Secret::class)]
#[UsesClass(ShareTarget::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
final class ShareAuthorizationVanishedCopyTest extends TestCase {
	/**
	 * The secret mapper double.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper $secrets;

	/**
	 * The row judge double.
	 *
	 * @var ShareRowJudge&MockObject
	 */
	private ShareRowJudge $judge;

	/**
	 * Alice's source.
	 *
	 * @var Secret
	 */
	private Secret $source;

	/**
	 * Fresh doubles; the judge trusts Bob's row of src-1 naming copy-bob.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->secrets = $this->createMock(SecretMapper::class);
		$this->judge = $this->createMock(ShareRowJudge::class);
		$this->source = $this->secret(id: 'src-1', ownerId: 'alice');

		$row = new ShareTarget();
		$row->setSourceSecretId('src-1');
		$row->setSecretId('copy-bob');
		$row->setTargetUserId('bob');
		$verdict = new ShareRowVerdict(state: ShareRowVerdict::TRUSTED, row: $row);
		$this->judge->method('forCopy')->willReturn($verdict);
		$this->judge->method('forPair')->willReturn($verdict);
	}//end setUp()

	/**
	 * A copy whose source is gone resolves to itself.
	 *
	 * @return void
	 */
	public function testACopyWhoseSourceIsGoneIsItsOwnSource(): void {
		$copy = $this->secret(id: 'copy-bob', ownerId: 'bob');
		$this->secrets->expects($this->once())->method('findById')->with('src-1')
			->willThrowException(new DoesNotExistException('gone'));

		$this->assertSame($copy, $this->service()->resolveShareSource(secret: $copy, userId: 'bob'));
	}//end testACopyWhoseSourceIsGoneIsItsOwnSource()

	/**
	 * A delegate whose copy is gone holds no single copy to share from.
	 *
	 * @return void
	 */
	public function testADelegateWhoseCopyIsGoneMayNotShareOnward(): void {
		$this->secrets->expects($this->once())->method('findById')->with('copy-bob')
			->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('You hold no single copy of this secret to share it from');
		$this->service()->assertMayShareOnward(source: $this->source, userId: 'bob');
	}//end testADelegateWhoseCopyIsGoneMayNotShareOnward()

	/**
	 * A holder whose copy is gone has no grade.
	 *
	 * @return void
	 */
	public function testAVanishedCopyHasNoGrade(): void {
		$this->secrets->expects($this->once())->method('findById')->with('copy-bob')
			->willThrowException(new DoesNotExistException('gone'));

		$this->assertNull($this->service()->copyGrade(source: $this->source, userId: 'bob'));
	}//end testAVanishedCopyHasNoGrade()

	/**
	 * Without group shares wired, a full live copy grades as no write.
	 *
	 * @return void
	 */
	public function testACopyOutsideAnySharedGroupGradesAsNone(): void {
		$this->secrets->expects($this->once())->method('findById')->with('copy-bob')
			->willReturn($this->secret(id: 'copy-bob', ownerId: 'bob'));

		$this->assertSame('none', $this->service()->copyGrade(source: $this->source, userId: 'bob'));
	}//end testACopyOutsideAnySharedGroupGradesAsNone()

	/**
	 * The onward refusal is null for the owner, `restricted` for a delegate
	 * whose copy is gone, and `share_scan_pending` for a row the scan cannot
	 * judge yet.
	 *
	 * @return void
	 */
	public function testTheOnwardRefusalNamesTheReason(): void {
		$this->assertNull(actual: $this->service()->onwardRefusal(source: $this->source, userId: 'alice'));

		$this->secrets->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$this->assertSame(expected: 'restricted', actual: $this->service()->onwardRefusal(source: $this->source, userId: 'bob'));

		$judge = $this->createStub(type: ShareRowJudge::class);
		$judge->method('forPair')->willReturn(new ShareRowVerdict(state: ShareRowVerdict::UNJUDGED, row: null));
		$judge->method('scanPending')->willReturn(new ShareScanPendingException(message: 'waits'));
		$this->judge = $judge;
		$this->assertSame(expected: 'share_scan_pending', actual: $this->service()->onwardRefusal(source: $this->source, userId: 'bob'));
	}//end testTheOnwardRefusalNamesTheReason()

	/**
	 * A user-owned secret.
	 *
	 * @param string $id The id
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

	/**
	 * The service under test, without group shares.
	 *
	 * @return ShareAuthorizationService
	 */
	private function service(): ShareAuthorizationService {
		return new ShareAuthorizationService(
			secretMapper: $this->secrets,
			delegationMapper: $this->createStub(SecretDelegationMapper::class),
			rowJudge: $this->judge,
		);
	}//end service()
}//end class
