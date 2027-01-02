<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use DateTime;
use OCA\Keepiq\Controller\ShareController;
use OCA\Keepiq\Controller\UseOnlyController;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Service\DirectShareRegistrar;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\RecipientSecretCopyFactory;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCA\Keepiq\Service\ShareRestrictionResolver;
use OCA\Keepiq\Service\RecipientCopyCleanup;
use OCA\Keepiq\Service\ShareRevocationService;
use OCA\Keepiq\Service\ShareService;
use OCA\Keepiq\Service\SecretVersionService;
use OCA\Keepiq\Service\ShareSync\ShareSyncGuards;
use OCA\Keepiq\Service\ShareSync\ShareWriteContext;
use OCA\Keepiq\Service\ShareSyncService;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\UseOnlyUseRecorder;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The server-side refusals of use-only and expiring shares, driven through
 * the controllers with the real services behind them
 * (sharing-use-only-and-expiring-shares tasks 2.1, 3.1, 3.2 and 3.3).
 *
 * Alice owns `src`. Bob holds `copy`, his recipient copy of it. Mallory
 * holds nothing.
 *
 * @spec openspec/specs/use-only-shares/spec.md#requirement-the-server-refuses-what-it-can-enforce
 */
#[AllowMockObjectsWithoutExpectations]
class UseOnlyShareRefusalTest extends TestCase {
	use ShareRowJudgeFixture;

	/** @var ShareTargetMapper&Stub */
	private ShareTargetMapper $targets;

	/** @var SecretMapper&MockObject */
	private SecretMapper $secrets;

	/** @var EncryptionSuiteMapper&MockObject */
	private EncryptionSuiteMapper $suites;

	/** @var array<string,Secret> */
	private array $rows = [];

	private ShareTarget $share;

	protected function setUp(): void {
		$this->targets = $this->createMock(ShareTargetMapper::class);
		$this->secrets = $this->createMock(SecretMapper::class);
		$this->suites  = $this->createStub(EncryptionSuiteMapper::class);

		$this->rows['src']  = $this->secret('src', 'alice');
		$this->rows['copy'] = $this->secret('copy', 'bob');
		$this->secrets->method('findById')->willReturnCallback(
			function (string $id): Secret {
				return $this->rows[$id] ?? throw new DoesNotExistException('no');
			}
		);

		$suite = new EncryptionSuite();
		$suite->setCertificate('CERT');
		$this->suites->method('findActiveByOwner')->willReturn($suite);

		$this->share = new ShareTarget();
		$this->share->setId('share-1');
		$this->share->setSourceSecretId('src');
		$this->share->setTargetUserId('bob');
		$this->share->setSecretId('copy');
		$this->targets->method('findById')->willReturn($this->share);
		$this->targets->method('findBySourceSecretAndTargetUser')->willThrowException(new DoesNotExistException('none'));
		$this->targets->method('findByRecipientSecret')->willReturnCallback(
			fn (string $id): ShareTarget => ($id === 'copy') ? $this->share : throw new DoesNotExistException('none')
		);
	}

	private function secret(string $id, string $owner): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setName('Supplier portal');
		$secret->setOwnerType('user');
		$secret->setOwnerId($owner);
		$secret->setUpdatedAt(new DateTime('2026-10-01T00:00:00Z'));
		return $secret;
	}

	private function session(string $uid): IUserSession {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}

	private function shareController(string $uid): ShareController {
		$delegations = $this->createStub(SecretDelegationMapper::class);
		$delegations->method('findActiveBySecretAndUser')->willThrowException(new DoesNotExistException('none'));
		$auth = new ShareAuthorizationService(
			secretMapper: $this->secrets,
			delegationMapper: $delegations,
			rowJudge: $this->shareRowJudge(secrets: $this->secrets),
		);
		$groupShares = $this->createStub(GroupShareMapper::class);
		$groupShares->method('findBySecret')->willReturn([]);
		$teamFolders = $this->createStub(TeamFolderQueryService::class);
		$teamFolders->method('coveringMemberships')->willReturn([]);
		$resolver = new ShareRestrictionResolver(
			secretMapper: $this->secrets,
			shareTargetMapper: $this->targets,
			groupShareMapper: $groupShares,
			teamFolders: $teamFolders,
			groupManager: $this->createStub(IGroupManager::class),
			quarantineScan: $this->clearedQuarantineScan(),
		);
		$notifications = $this->createStub(NotificationService::class);
		$db = $this->createStub(IDBConnection::class);

		$service = new ShareService(
			mapper: $this->targets,
			auth: $auth,
			directRegistrar: new DirectShareRegistrar(
				mapper: $this->targets,
				secretMapper: $this->secrets,
				copyFactory: new RecipientSecretCopyFactory(secretMapper: $this->secrets, suiteMapper: $this->suites),
				notificationService: $notifications,
				groupShareMapper: $groupShares,
				restrictions: $resolver,
				rowJudge: $this->shareRowJudge(targets: $this->targets, secrets: $this->secrets),
			),
			syncService: new ShareSyncService(
				rowJudge: $this->shareRowJudge(targets: $this->targets, secrets: $this->secrets),
				secretMapper: $this->secrets,
				db: $db,
				auth: $auth,
				versionService: $this->createStub(SecretVersionService::class),
				guards: new ShareSyncGuards(rowJudge: $this->shareRowJudge(targets: $this->targets, secrets: $this->secrets), secrets: $this->secrets, suites: $this->suites, auth: $auth),
				contexts: new ShareWriteContext(rowJudge: $this->shareRowJudge(targets: $this->targets), suites: $this->suites, auth: $auth),
			),
			revocationService: new ShareRevocationService(
				copyCleanup: $this->createStub(RecipientCopyCleanup::class),
				mapper: $this->targets,
				secretMapper: $this->secrets,
				db: $db,
				logger: $this->createStub(LoggerInterface::class),
				auth: $auth,
				quarantineScan: $this->clearedQuarantineScan(),
			),
			restrictions: $resolver,
			quarantineScan: $this->clearedQuarantineScan(),
		);

		return new ShareController($this->createStub(IRequest::class), $service, $this->session($uid));
	}

	/**
	 * The recipient cannot change the restriction of a share made to them.
	 *
	 * @return void
	 */
	public function testTheRecipientCannotChangeTheRestriction(): void {
		$this->targets->expects($this->never())->method('update');

		$response = $this->shareController('bob')->update('share-1', false, null);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * A stranger cannot either.
	 *
	 * @return void
	 */
	public function testANonOwnerCannotChangeTheRestriction(): void {
		$this->targets->expects($this->never())->method('update');

		$response = $this->shareController('mallory')->update('share-1', true, '2099-01-01T00:00:00Z');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	/**
	 * The owner can, and the copy follows.
	 *
	 * @return void
	 */
	public function testTheOwnerSetsUseOnlyAndTheCopyFollows(): void {
		$this->targets->expects($this->once())->method('update')->willReturnArgument(0);
		$this->secrets->expects($this->once())->method('update')->with($this->identicalTo($this->rows['copy']));

		$response = $this->shareController('alice')->update('share-1', true, '2099-01-01T00:00:00Z');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertTrue($this->rows['copy']->getUseOnly());
		$this->assertSame('2099-01-01T00:00:00+00:00', $this->rows['copy']->getAccessExpiresAt()?->format('c'));
	}

	/**
	 * A past end date is a bad request, for the owner too.
	 *
	 * @return void
	 */
	public function testAPastEndDateIsABadRequest(): void {
		$this->targets->expects($this->never())->method('update');
		$this->targets->expects($this->never())->method('insert');

		$controller = $this->shareController('alice');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $controller->update('share-1', false, '2020-01-01T00:00:00Z')->getStatus());
	}

	/**
	 * Bob cannot share his use-only copy onward through the register-batch
	 * route (the only share-create surface), even from a modified client.
	 *
	 * @return void
	 */
	public function testAUseOnlyCopyCannotBeSharedOnward(): void {
		$this->rows['copy']->setUseOnly(true);
		$this->targets->expects($this->never())->method('insert');
		$controller = $this->shareController('bob');

		$batch = $controller->registerBatch(
			[['sourceSecretId' => 'copy', 'targetUserId' => 'bob-private', 'encryptedKey' => 'CIPHER']]
		);
		$this->assertSame('restricted', $batch->getData()['items'][0]['status']);
	}

	/**
	 * An expiring copy cannot extend itself by being shared onward.
	 *
	 * @return void
	 */
	public function testAnExpiringCopyCannotBeSharedOnward(): void {
		$this->rows['copy']->setAccessExpiresAt(new DateTime('2099-01-01T00:00:00Z'));
		$this->targets->expects($this->never())->method('insert');

		$batch = $this->shareController('bob')->registerBatch(
			[['sourceSecretId' => 'copy', 'targetUserId' => 'bob-private', 'encryptedKey' => 'CIPHER']]
		);

		$this->assertSame('restricted', $batch->getData()['items'][0]['status']);
	}

	private function useController(string $uid, IEventDispatcher $dispatcher): UseOnlyController {
		return new UseOnlyController(
			$this->createStub(IRequest::class),
			new UseOnlyUseRecorder(
				secretMapper: $this->secrets,
				rowJudge: $this->shareRowJudge(targets: $this->targets, secrets: $this->secrets),
				eventDispatcher: $dispatcher
			),
			$this->session($uid),
		);
	}

	/**
	 * Only the holder of a use-only copy may report a use of it; everyone
	 * else gets the answer an unknown id gets, and nothing is recorded.
	 *
	 * @return void
	 */
	public function testAUseIsRecordedOnlyForTheHolderOfAUseOnlyCopy(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->never())->method('dispatchTyped');
		$this->secrets->expects($this->never())->method('markUsed');

		$this->rows['copy']->setUseOnly(true);
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->useController('mallory', $dispatcher)->used('copy')->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->useController('alice', $dispatcher)->used('src')->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->useController('bob', $dispatcher)->used('nope')->getStatus());

		$this->rows['copy']->setUseOnly(false);
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->useController('bob', $dispatcher)->used('copy')->getStatus());

		$this->rows['copy']->setUseOnly(true);
		$this->rows['copy']->setAccessExpiresAt(new DateTime('2020-01-01T00:00:00Z'));
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->useController('bob', $dispatcher)->used('copy')->getStatus());
	}

	/**
	 * Without a signed-in user a use is refused as unauthorized, unrecorded.
	 *
	 * @return void
	 */
	public function testAUseWithoutASessionIsUnauthorized(): void {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->never())->method('dispatchTyped');
		$this->secrets->expects($this->never())->method('markUsed');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$controller = new UseOnlyController(
			$this->createStub(IRequest::class),
			new UseOnlyUseRecorder(
				secretMapper: $this->secrets,
				rowJudge: $this->shareRowJudge(targets: $this->targets, secrets: $this->secrets),
				eventDispatcher: $dispatcher
			),
			$session,
		);

		$response = $controller->used('copy');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame(['message' => 'Unauthorized'], $response->getData());
	}

	/**
	 * Bob's use lands in the owner's activity of the source, identifiers only.
	 *
	 * @return void
	 */
	public function testTheOwnerSeesTheUseOnTheSource(): void {
		$this->rows['copy']->setUseOnly(true);
		$recorded = null;
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())->method('dispatchTyped')->willReturnCallback(
			function (AuditEvent $event) use (&$recorded): void {
				$recorded = $event;
			}
		);

		$response = $this->useController('bob', $dispatcher)->used('copy');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertInstanceOf(AuditEvent::class, $recorded);
		$this->assertSame('secret.used', $recorded->getEventType());
		$this->assertSame('src', $recorded->getObjectId());
		$this->assertSame('bob', $recorded->getActorId());
		$this->assertSame(['copyId' => 'copy'], $recorded->getMetadata());
	}
}
