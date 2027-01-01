<?php

/**
 * Unit tests for the trash and the archive of a vault (vault-trash-and-archive).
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
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Audit\AuditMetadataPolicy;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Service\AuditService;
use OCA\Keepiq\Service\LinkShareService;
use OCA\Keepiq\Service\SecretRequestService;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Service\SecretSharingRevoker;
use OCA\Keepiq\Service\SecretTrashService;
use OCA\Keepiq\Service\ShareService;
use OCA\Keepiq\Service\ShareSaveRequiredGuard;
use OCA\Keepiq\Service\ViewOnlyCopyGuard;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Trash, restore, purge, archive and unarchive against the real service and
 * the real sharing revoker.
 */
#[AllowMockObjectsWithoutExpectations]
class SecretTrashServiceTest extends TestCase {
	/** @var SecretMapper&MockObject */
	private SecretMapper $mapper;

	/** @var SecretService&MockObject */
	private SecretService $secretService;

	/** @var LinkShareService&MockObject */
	private LinkShareService $linkShares;

	/** @var SecretRequestService&MockObject */
	private SecretRequestService $requests;

	/** @var ShareService&MockObject */
	private ShareService $shares;

	/** @var GroupShareMapper&MockObject */
	private GroupShareMapper $groupShares;

	/** @var SecretDelegationMapper&MockObject */
	private SecretDelegationMapper $delegations;

	/**
	 * The order the trash's steps ran in, with the transaction as 'begin' and 'commit'.
	 *
	 * @var list<string>
	 */
	private array $calls = [];

	/** @var IDBConnection&MockObject */
	private IDBConnection $secretDb;

	/** @var list<AuditEvent> */
	private array $recorded = [];

	private SecretTrashService $service;

	/**
	 * Wire the real service and revoker over mocked storage.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(SecretMapper::class);
		$this->secretService = $this->createMock(SecretService::class);
		$this->linkShares = $this->createMock(LinkShareService::class);
		$this->requests = $this->createMock(SecretRequestService::class);
		$this->shares = $this->createMock(ShareService::class);
		$this->groupShares = $this->createMock(GroupShareMapper::class);
		$this->delegations = $this->createMock(SecretDelegationMapper::class);
		$this->secretService->method('inTransaction')->willReturnCallback(
			function (\Closure $write): void {
				$this->calls[] = 'begin';
				try {
					$write();
				} catch (\Throwable $e) {
					$this->calls[] = 'rollback';
					throw $e;
				}

				$this->calls[] = 'commit';
			}
		);

		$audit = $this->createStub(AuditService::class);
		$audit->method('record')->willReturnCallback(
			function (AuditEvent $event) {
				$this->recorded[] = $event;
				return $this->createStub(\OCA\Keepiq\Db\AuditEntry::class);
			}
		);

		$this->service = new SecretTrashService(
			mapper: $this->mapper,
			secretService: $this->secretService,
			sharingRevoker: new SecretSharingRevoker(
				linkShareService: $this->linkShares,
				secretRequestService: $this->requests,
				shareService: $this->shares,
				groupShareMapper: $this->groupShares,
				delegationMapper: $this->delegations,
			),
			auditService: $audit,
			logger: $this->createStub(LoggerInterface::class),
		);
	}//end setUp()

	/**
	 * A secret owned by alice.
	 *
	 * @param DateTime|null $trashedAt  When it was trashed
	 * @param DateTime|null $archivedAt When it was archived
	 *
	 * @return Secret
	 */
	private function secret(?DateTime $trashedAt = null, ?DateTime $archivedAt = null): Secret {
		$secret = new Secret();
		$secret->setId('s-1');
		$secret->setName('Router');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$secret->setTrashedAt($trashedAt);
		$secret->setArchivedAt($archivedAt);
		$this->secretService->method('findOwned')->willReturnMap([['s-1', 'alice', $secret]]);
		return $secret;
	}//end secret()

	/**
	 * Trashing ends every share, request and delegation now, and keeps the
	 * secret's own data: nothing is purged.
	 *
	 * @return void
	 */
	public function testTrashRevokesSharingAndKeepsTheSecret(): void {
		$secret = $this->secret(archivedAt: new DateTime());
		$this->linkShares->expects($this->once())->method('deleteBySecretId')->with('s-1');
		$this->requests->expects($this->once())->method('deleteAllForSecret')->with('s-1');
		$this->shares->expects($this->once())->method('revokeAllForSecret')->with('s-1');
		$this->groupShares->expects($this->once())->method('deleteBySecret')->with('s-1');
		$this->delegations->expects($this->once())->method('deleteBySecret')->with('s-1');
		$this->secretService->expects($this->never())->method('delete');
		$this->mapper->expects($this->never())->method('advanceVersion');
		$this->mapper->expects($this->once())->method('update')->with($secret);

		$this->service->trash('s-1', 'alice');

		$this->assertNotNull($secret->getTrashedAt());
		$this->assertNull($secret->getArchivedAt(), 'a trashed item is never also archived');
		$this->assertSame(AuditEventTypes::SECRET_TRASHED, $this->recorded[0]->getEventType());
	}//end testTrashRevokesSharingAndKeepsTheSecret()

	/**
	 * A trash refused because a share of the secret waits for the share
	 * quarantine scan changes nothing: no link share, request, group share or
	 * delegation goes, and the trash write is rolled back with the transaction.
	 *
	 * @return void
	 */
	public function testATrashTheShareScanRefusesChangesNothing(): void {
		$secret = $this->secret();
		$this->shares->method('revokeAllForSecret')->willThrowException(new ShareScanPendingException('waits for the share quarantine scan'));
		$this->linkShares->expects($this->never())->method('deleteBySecretId');
		$this->requests->expects($this->never())->method('deleteAllForSecret');
		$this->groupShares->expects($this->never())->method('deleteBySecret');
		$this->delegations->expects($this->never())->method('deleteBySecret');
		$this->mapper->method('update')->willReturnCallback(
			function () use ($secret): Secret {
				$this->calls[] = 'update';
				return $secret;
			}
		);

		try {
			$this->service->trash('s-1', 'alice');
			$this->fail('the trash went through');
		} catch (ShareScanPendingException) {
			$this->assertSame(['begin', 'update', 'rollback'], $this->calls, 'the trash write is rolled back, never committed');
			$this->assertSame([], $this->recorded);
		}
	}//end testATrashTheShareScanRefusesChangesNothing()

	/**
	 * The share quarantine scan judges the secret's shares before the trash's
	 * transaction opens, so a quarantine it makes stays when the trash is
	 * refused; the trash write and the revoke commit together, the source row
	 * first, as a share-save locks it, so the two cannot deadlock.
	 *
	 * @return void
	 */
	public function testSharesAreJudgedBeforeTheTrashTransaction(): void {
		$secret = $this->secret();
		$log = function (string $call): \Closure {
			return function () use ($call): void {
				$this->calls[] = $call;
			};
		};
		$this->shares->method('judgeAllForSecret')->willReturnCallback($log('judge'));
		$this->shares->method('revokeAllForSecret')->willReturnCallback($log('revoke'));
		$this->mapper->method('update')->willReturnCallback(
			function () use ($secret): Secret {
				$this->calls[] = 'update';
				return $secret;
			}
		);

		$this->service->trash('s-1', 'alice');

		$this->assertSame(['judge', 'begin', 'update', 'revoke', 'commit'], $this->calls);
	}//end testSharesAreJudgedBeforeTheTrashTransaction()

	/**
	 * Another user's secret is refused before anything is revoked.
	 *
	 * @return void
	 */
	public function testTrashRefusesAnotherUser(): void {
		$this->secretService->method('findOwned')->willThrowException(new ForbiddenException(message: 'no'));
		$this->linkShares->expects($this->never())->method('deleteBySecretId');

		$this->expectException(ForbiddenException::class);
		$this->service->trash('s-1', 'mallory');
	}//end testTrashRefusesAnotherUser()

	/**
	 * Restore takes the secret out of the trash.
	 *
	 * @return void
	 */
	public function testRestoreClearsTheTrashMark(): void {
		$secret = $this->secret(trashedAt: new DateTime('-2 days'));
		$this->mapper->expects($this->once())->method('update')->with($secret);
		// Restore keeps value, attachments and versions, and brings no shares back.
		$this->secretService->expects($this->never())->method('delete');
		$this->mapper->expects($this->never())->method('advanceVersion');
		$this->shares->expects($this->never())->method('revokeAllForSecret');
		$this->linkShares->expects($this->never())->method('deleteBySecretId');
		$name = $secret->getName();

		$this->service->restore('s-1', 'alice');

		$this->assertNull($secret->getTrashedAt());
		$this->assertSame($name, $secret->getName());
		$this->assertSame(AuditEventTypes::SECRET_RESTORED, $this->recorded[0]->getEventType());
	}//end testRestoreClearsTheTrashMark()

	/**
	 * Restore and purge only act on a trashed secret.
	 *
	 * @return void
	 */
	public function testPurgeRefusesALiveSecret(): void {
		$this->secret();
		$this->secretService->expects($this->never())->method('delete');

		$this->expectException(InvalidArgumentException::class);
		$this->service->purge('s-1', 'alice');
	}//end testPurgeRefusesALiveSecret()

	/**
	 * Purge runs the full delete cascade with the owner as the reason.
	 *
	 * @return void
	 */
	public function testPurgeRunsTheFullDelete(): void {
		$this->secret(trashedAt: new DateTime('-1 day'));
		$this->secretService->expects($this->once())->method('delete')->with('s-1', 'alice', 'owner');

		$this->service->purge('s-1', 'alice');
	}//end testPurgeRunsTheFullDelete()

	/**
	 * Archive keeps shares and marks the secret; unarchive clears it.
	 *
	 * @return void
	 */
	public function testArchiveAndUnarchiveKeepShares(): void {
		$secret = $this->secret();
		$this->linkShares->expects($this->never())->method('deleteBySecretId');
		$this->shares->expects($this->never())->method('deleteAllForSecret');

		$this->service->archive('s-1', 'alice');
		$this->assertNotNull($secret->getArchivedAt());

		$this->service->unarchive('s-1', 'alice');
		$this->assertNull($secret->getArchivedAt());
		$this->assertSame(
			[AuditEventTypes::SECRET_ARCHIVED, AuditEventTypes::SECRET_UNARCHIVED],
			array_map(static fn (AuditEvent $e) => $e->getEventType(), $this->recorded)
		);
	}//end testArchiveAndUnarchiveKeepShares()

	/**
	 * A holder archives a copy that was shared with them to view only: the copy
	 * is their own row, so only its archive date is set and the value stays as
	 * the owner saved it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-view-only-copies
	 */
	public function testAViewOnlyCopyIsArchivedWithItsValueUntouched(): void {
		$secret = $this->secret();
		$secret->setKey('CIPHERTEXT');
		$secret->setLogin('LOGIN-CIPHERTEXT');
		$this->mapper->expects($this->once())->method('update')->with($secret);

		$archived = $this->service->archive('s-1', 'alice');

		$this->assertNotNull($archived->getArchivedAt());
		$this->assertSame('CIPHERTEXT', $archived->getKey());
		$this->assertSame('LOGIN-CIPHERTEXT', $archived->getLogin());
		$this->assertSame('Router', $archived->getName());
	}//end testAViewOnlyCopyIsArchivedWithItsValueUntouched()

	/**
	 * A trashed secret cannot be archived.
	 *
	 * @return void
	 */
	public function testArchiveRefusesATrashedSecret(): void {
		$this->secret(trashedAt: new DateTime());

		$this->expectException(InvalidArgumentException::class);
		$this->service->archive('s-1', 'alice');
	}//end testArchiveRefusesATrashedSecret()

	/**
	 * Every trash and archive event type is known to the audit whitelist and
	 * records the item name only.
	 *
	 * @return void
	 */
	public function testEventTypesAreWhitelisted(): void {
		foreach (['secret.trashed', 'secret.restored', 'secret.purged', 'secret.archived', 'secret.unarchived'] as $type) {
			$this->assertTrue(AuditMetadataPolicy::isKnown($type), $type);
		}

		$this->assertSame(['reason'], AuditMetadataPolicy::WHITELIST[AuditEventTypes::SECRET_PURGED]);
	}//end testEventTypesAreWhitelisted()

	/**
	 * A trash service over the REAL SecretService, so the offline delete
	 * precondition runs through findOwned as in production.
	 *
	 * @param Secret      $stored The secret the store holds
	 * @param Secret|null $later  The row a read after the first one finds, or null for the same row
	 *
	 * @return SecretTrashService
	 */
	private function serviceOverRealSecretService(Secret $stored, ?Secret $later = null): SecretTrashService {
		$store = $this->createStub(SecretMapper::class);
		if ($later === null) {
			$store->method('findById')->willReturn($stored);
		} else {
			$store->method('findById')->willReturnOnConsecutiveCalls($stored, $later);
		}
		$this->secretDb = $this->createMock(IDBConnection::class);
		$secretService = new SecretService(
			mapper: $store,
			typeService: $this->createStub(\OCA\Keepiq\Service\SecretTypeService::class),
			suiteMapper: $this->createStub(\OCA\Keepiq\Db\EncryptionSuiteMapper::class),
			migrationService: $this->createStub(\OCA\Keepiq\Service\MigrationService::class),
			linkShareService: $this->linkShares,
			logger: $this->createStub(LoggerInterface::class),
			db: $this->secretDb,
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
		);

		return new SecretTrashService(
			mapper: $this->mapper,
			secretService: $secretService,
			sharingRevoker: new SecretSharingRevoker(
				linkShareService: $this->linkShares,
				secretRequestService: $this->requests,
				shareService: $this->shares,
				groupShareMapper: $this->groupShares,
				delegationMapper: $this->delegations,
			),
			auditService: $this->createStub(AuditService::class),
			logger: $this->createStub(LoggerInterface::class),
		);
	}//end serviceOverRealSecretService()

	/**
	 * A stored secret owned by alice, last changed at 10:00.
	 *
	 * @return Secret
	 */
	private function storedSecret(): Secret {
		$secret = new Secret();
		$secret->setId('s-1');
		$secret->setName('Router');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$secret->setUpdatedAt(new DateTime('2026-10-02T10:00:00+00:00'));
		return $secret;
	}//end storedSecret()

	/**
	 * An offline delete based on an older version leaves the secret and its
	 * sharing alone (offline-edit-queue).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testTrashWithAStaleBaseChangesNothing(): void {
		$secret = $this->storedSecret();
		$service = $this->serviceOverRealSecretService($secret);
		$this->linkShares->expects($this->never())->method('deleteBySecretId');
		$this->mapper->expects($this->never())->method('update');
		// The base check refuses before anything else runs: no share is
		// judged, no transaction opens, no version lock is tried.
		$this->mapper->expects($this->never())->method('advanceVersion');
		$this->secretDb->expects($this->never())->method('beginTransaction');
		$this->shares->expects($this->never())->method('judgeAllForSecret');

		$this->expectException(\OCA\Keepiq\Exception\StaleWriteException::class);
		try {
			$service->trash('s-1', 'alice', '2026-10-01T10:00:00+00:00');
		} finally {
			$this->assertNull($secret->getTrashedAt());
		}
	}//end testTrashWithAStaleBaseChangesNothing()

	/**
	 * A matching base trashes as before.
	 *
	 * @return void
	 */
	public function testTrashWithAMatchingBaseTrashes(): void {
		$secret = $this->storedSecret();
		$service = $this->serviceOverRealSecretService($secret);
		$this->mapper->expects($this->once())->method('advanceVersion')
			->with('s-1', $this->equalTo(new DateTime('2026-10-02T10:00:00+00:00')), $this->greaterThan(new DateTime('2026-10-02T10:00:00+00:00')))
			->willReturn(1);
		$this->mapper->expects($this->once())->method('update');
		$this->secretDb->expects($this->once())->method('commit');
		$this->secretDb->expects($this->never())->method('rollBack');

		$service->trash('s-1', 'alice', '2026-10-02T10:00:00+00:00');

		$this->assertNotNull($secret->getTrashedAt());
	}//end testTrashWithAMatchingBaseTrashes()

	/**
	 * A retried offline delete, sent again with the same base after the
	 * first one committed (its answer was lost), gets the trashed secret,
	 * not a conflict, although the first delete moved the version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testARetriedOfflineDeleteGetsTheTrashedSecret(): void {
		$secret = $this->storedSecret();
		$service = $this->serviceOverRealSecretService($secret);
		$this->mapper->expects($this->once())->method('advanceVersion')->willReturn(1);
		$this->mapper->expects($this->once())->method('update');
		$this->shares->expects($this->once())->method('revokeAllForSecret');

		$service->trash('s-1', 'alice', '2026-10-02T10:00:00+00:00');
		$trashedAt = $secret->getTrashedAt();
		$this->assertNotEquals(new DateTime('2026-10-02T10:00:00+00:00'), $secret->getUpdatedAt(), 'the first delete moved the version');

		$this->assertSame($secret, $service->trash('s-1', 'alice', '2026-10-02T10:00:00+00:00'));
		$this->assertSame($trashedAt, $secret->getTrashedAt());
	}//end testARetriedOfflineDeleteGetsTheTrashedSecret()

	/**
	 * An empty base is no base, as OfflineEditGuard counts it: the delete
	 * takes no version lock and does not move the version.
	 *
	 * @return void
	 */
	public function testAnEmptyBaseTakesNoVersionLock(): void {
		$secret = $this->storedSecret();
		$service = $this->serviceOverRealSecretService($secret);
		$this->mapper->expects($this->never())->method('advanceVersion');
		$this->mapper->expects($this->once())->method('update')->with($secret);

		$service->trash('s-1', 'alice', '');

		$this->assertNotNull($secret->getTrashedAt());
		$this->assertEquals(new DateTime('2026-10-02T10:00:00+00:00'), $secret->getUpdatedAt());
	}//end testAnEmptyBaseTakesNoVersionLock()

	/**
	 * An offline delete whose base matched when the secret was read, but that
	 * a save overtook before the trash write, changes nothing and answers with
	 * the row as it is now.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function testATrashASaveOvertookChangesNothing(): void {
		$secret = $this->storedSecret();
		// The row as the save that overtook the delete left it.
		$saved = $this->storedSecret();
		$saved->setUpdatedAt(new DateTime('2026-10-02T10:05:00+00:00'));
		$service = $this->serviceOverRealSecretService($secret, $saved);
		$this->mapper->expects($this->once())->method('advanceVersion')->willReturn(0);
		$this->secretDb->expects($this->once())->method('rollBack');
		$this->secretDb->expects($this->never())->method('commit');
		$this->shares->expects($this->never())->method('revokeAllForSecret');
		$this->linkShares->expects($this->never())->method('deleteBySecretId');
		$this->mapper->expects($this->never())->method('update');

		try {
			$service->trash('s-1', 'alice', '2026-10-02T10:00:00+00:00');
			$this->fail('the trash went through');
		} catch (StaleWriteException $e) {
			$this->assertSame($saved, $e->getCurrent(), 'the row is read again after the lock failed');
			$this->assertEquals(new DateTime('2026-10-02T10:05:00+00:00'), $e->getCurrent()->getUpdatedAt());
			$this->assertNull($secret->getTrashedAt());
		}
	}//end testATrashASaveOvertookChangesNothing()

	/**
	 * A trash the share quarantine scan refuses while judging the shares
	 * never opens the transaction: nothing is locked, written or revoked.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-planted-share-rows-are-quarantined
	 */
	public function testARefusalWhileJudgingOpensNoTransaction(): void {
		$secret = $this->secret();
		$this->shares->method('judgeAllForSecret')->willThrowException(new ShareScanPendingException('waits for the share quarantine scan'));
		$this->shares->expects($this->never())->method('revokeAllForSecret');
		$this->linkShares->expects($this->never())->method('deleteBySecretId');
		$this->mapper->expects($this->never())->method('advanceVersion');
		$this->mapper->expects($this->never())->method('update');

		try {
			$this->service->trash('s-1', 'alice');
			$this->fail('the trash went through');
		} catch (ShareScanPendingException) {
			$this->assertSame([], $this->calls, 'no transaction was opened');
			$this->assertNull($secret->getTrashedAt());
			$this->assertSame([], $this->recorded);
		}
	}//end testARefusalWhileJudgingOpensNoTransaction()
	/**
	 * Trashing a secret already in the trash changes nothing and records nothing.
	 *
	 * @return void
	 */
	public function testTrashingATrashedSecretChangesNothing(): void {
		$when = new DateTime('2026-01-01');
		$secret = $this->secret(trashedAt: $when);
		$this->shares->expects($this->never())->method('revokeAllForSecret');
		$this->linkShares->expects($this->never())->method('deleteBySecretId');
		$this->mapper->expects($this->never())->method('update');

		$this->assertSame($secret, $this->service->trash('s-1', 'alice'));
		$this->assertSame($when, $secret->getTrashedAt());
		$this->assertSame([], $this->recorded);
	}//end testTrashingATrashedSecretChangesNothing()

	/**
	 * An audit entry that cannot be recorded is logged; the trash still goes through.
	 *
	 * @return void
	 */
	public function testAFailedAuditEntryIsLoggedAndTheTrashStands(): void {
		$secret = $this->secret();
		$audit = $this->createStub(AuditService::class);
		$failure = new \RuntimeException('audit table locked');
		$audit->method('record')->willThrowException($failure);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'Keepiq: audit entry could not be recorded: audit table locked',
			['exception' => $failure]
		);
		$this->mapper->expects($this->once())->method('update')->with($secret);
		$service = new SecretTrashService(
			mapper: $this->mapper,
			secretService: $this->secretService,
			sharingRevoker: new SecretSharingRevoker(
				linkShareService: $this->linkShares,
				secretRequestService: $this->requests,
				shareService: $this->shares,
				groupShareMapper: $this->groupShares,
				delegationMapper: $this->delegations,
			),
			auditService: $audit,
			logger: $logger,
		);

		$service->trash('s-1', 'alice');

		$this->assertNotNull($secret->getTrashedAt());
	}//end testAFailedAuditEntryIsLoggedAndTheTrashStands()
}//end class
