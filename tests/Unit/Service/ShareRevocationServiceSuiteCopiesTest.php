<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\QuarantinedShareTargetMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Service\RecipientCopyCleanup;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCA\Keepiq\Service\ShareRevocationService;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A recipient's suite revoke deletes the share-derived copies, never the owners' secrets.
 *
 * @spec openspec/specs/user-sharing/spec.md
 */
#[AllowMockObjectsWithoutExpectations]
class ShareRevocationServiceSuiteCopiesTest extends TestCase {
	use ShareRowJudgeFixture;

	private function copy(string $id, string $ownerId): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setOwnerType('user');
		$secret->setOwnerId($ownerId);
		return $secret;
	}

	private function share(string $copyId, string $target): ShareTarget {
		$share = new ShareTarget();
		$share->setSecretId($copyId);
		$share->setTargetUserId($target);
		return $share;
	}

	private function service(ShareTargetMapper $mapper, SecretMapper $secrets, ?RecipientCopyCleanup $cleanup = null): ShareRevocationService {
		return new ShareRevocationService(
			copyCleanup: ($cleanup ?? $this->createStub(RecipientCopyCleanup::class)),
			mapper: $mapper,
			secretMapper: $secrets,
			db: $this->createStub(IDBConnection::class),
			logger: $this->createStub(LoggerInterface::class),
			auth: $this->createStub(ShareAuthorizationService::class),
			quarantined: $this->createStub(QuarantinedShareTargetMapper::class),
			quarantineScan: $this->clearedQuarantineScan(),
		);
	}

	public function testTheRecipientsCopiesUnderTheSuiteAreDeleted(): void {
		$mapper = $this->createMock(ShareTargetMapper::class);
		$mapper->expects($this->once())->method('findByTargetUserAndSuite')->with('bob', 'suite-1')
			->willReturn([$this->share('copy-1', 'bob'), $this->share('copy-2', 'bob')]);
		$secrets = $this->createStub(SecretMapper::class);
		$secrets->method('findById')->willReturnCallback(fn (string $id): Secret => $this->copy($id, 'bob'));
		$deleted = [];
		$secrets->method('delete')->willReturnCallback(function (Secret $secret) use (&$deleted): Secret {
			$deleted[] = $secret->getId();
			return $secret;
		});

		$count = $this->service($mapper, $secrets)->deleteCopiesUnderSuite('bob', 'suite-1');

		$this->assertSame(2, $count);
		$this->assertSame(['copy-1', 'copy-2'], $deleted);
	}

	public function testASecretTheTargetDoesNotHoldIsKept(): void {
		$mapper = $this->createStub(ShareTargetMapper::class);
		$mapper->method('findByTargetUserAndSuite')->willReturn([$this->share('src-9', 'bob')]);
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->method('findById')->willReturn($this->copy('src-9', 'alice'));
		$secrets->expects($this->never())->method('delete');
		// A kept secret may be another user's: its attachment grants are left alone too.
		$cleanup = $this->createMock(RecipientCopyCleanup::class);
		$cleanup->expects($this->never())->method('deleteAttachmentGrants');

		$this->assertSame(0, $this->service($mapper, $secrets, $cleanup)->deleteCopiesUnderSuite('bob', 'suite-1'));
	}

	public function testACopyThatIsAlreadyGoneIsNotAnError(): void {
		$mapper = $this->createStub(ShareTargetMapper::class);
		$mapper->method('findByTargetUserAndSuite')->willReturn([$this->share('copy-1', 'bob')]);
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$secrets->expects($this->never())->method('delete');
		// Its leftover grants still go.
		$cleanup = $this->createMock(RecipientCopyCleanup::class);
		$cleanup->expects($this->once())->method('deleteAttachmentGrants')->with('copy-1');

		$this->assertSame(0, $this->service($mapper, $secrets, $cleanup)->deleteCopiesUnderSuite('bob', 'suite-1'));
	}
}
