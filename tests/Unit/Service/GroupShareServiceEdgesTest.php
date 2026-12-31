<?php

/**
 * Unit tests for the edges of GroupShareService: vanished rows, the
 * quarantine scan's held-back rows on a member's leave, and the rollback of
 * a refused revoke or restriction change.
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
use OCA\Keepiq\Db\BulkGrantShareTargetMapper;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\GroupShare;
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Exception\ConflictException;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Service\GroupShareRequest;
use OCA\Keepiq\Service\GroupShareService;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCA\Keepiq\Service\ShareQuarantineScanner;
use OCA\Keepiq\Service\ShareRestriction;
use OCA\Keepiq\Service\ShareRestrictionResolver;
use OCA\Keepiq\Service\ShareRevocationService;
use OCA\Keepiq\Service\ShareRowJudge;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Group shares degrade safely when a row vanished, keep what the quarantine
 * scan holds back, and roll back a refused change.
 */
#[CoversClass(GroupShareService::class)]
#[UsesClass(GroupShare::class)]
#[UsesClass(GroupShareRequest::class)]
#[UsesClass(Secret::class)]
#[UsesClass(ShareRestriction::class)]
#[UsesClass(ShareTarget::class)]
#[AllowMockObjectsWithoutExpectations]
class GroupShareServiceEdgesTest extends TestCase {
	private GroupShareMapper&MockObject $mapper;

	private ShareTargetMapper&Stub $shareTargetMapper;

	private BulkGrantShareTargetMapper&MockObject $bulkGrantMapper;

	private SecretMapper&MockObject $secretMapper;

	private IGroupManager&Stub $groupManager;

	private NotificationService&MockObject $notifications;

	private ShareRevocationService&MockObject $revocation;

	private ShareQuarantineScanner&MockObject $scan;

	private ShareRestrictionResolver&Stub $restrictions;

	private IDBConnection&MockObject $db;

	/**
	 * The warnings logged.
	 *
	 * @var string[]
	 */
	private array $warnings = [];

	private GroupShareService $service;

	/**
	 * The service over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(GroupShareMapper::class);
		$this->shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$this->bulkGrantMapper = $this->createMock(BulkGrantShareTargetMapper::class);
		$this->secretMapper = $this->createMock(SecretMapper::class);
		$this->groupManager = $this->createStub(IGroupManager::class);
		$this->notifications = $this->createMock(NotificationService::class);
		$this->revocation = $this->createMock(ShareRevocationService::class);
		$this->scan = $this->createMock(ShareQuarantineScanner::class);
		$this->restrictions = $this->createStub(ShareRestrictionResolver::class);
		$this->db = $this->createMock(IDBConnection::class);
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			$this->warnings[] = $message;
		});
		$auth = $this->createStub(ShareAuthorizationService::class);
		$auth->method('resolveShareSource')->willReturnArgument(0);
		$shareManager = $this->createStub(IShareManager::class);
		$shareManager->method('allowGroupSharing')->willReturn(true);
		$shareManager->method('shareWithGroupMembersOnly')->willReturn(false);

		$this->service = new GroupShareService(
			mapper: $this->mapper,
			shareTargetMapper: $this->shareTargetMapper,
			rowJudge: $this->createStub(ShareRowJudge::class),
			bulkGrantMapper: $this->bulkGrantMapper,
			secretMapper: $this->secretMapper,
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
			delegationMapper: $this->createStub(SecretDelegationMapper::class),
			groupManager: $this->groupManager,
			notificationService: $this->notifications,
			logger: $logger,
			shareManager: $shareManager,
			revocationService: $this->revocation,
			quarantineScan: $this->scan,
			restrictions: $this->restrictions,
			auth: $auth,
			db: $this->db,
		);
	}//end setUp()

	/**
	 * A user-owned secret.
	 *
	 * @param string $id    The secret id
	 * @param string $owner The owner
	 *
	 * @return Secret
	 */
	private static function secret(string $id, string $owner): Secret {
		$secret = new Secret();
		$secret->setId($id);
		$secret->setOwnerType('user');
		$secret->setOwnerId($owner);
		$secret->setName('demo');
		return $secret;
	}//end secret()

	/**
	 * A group share of a secret.
	 *
	 * @param string $id       The group share id
	 * @param string $secretId The shared secret
	 *
	 * @return GroupShare
	 */
	private static function groupShare(string $id, string $secretId): GroupShare {
		$groupShare = new GroupShare();
		$groupShare->setId($id);
		$groupShare->setSecretId($secretId);
		$groupShare->setGroupId('crew');
		$groupShare->setUseOnly(false);
		return $groupShare;
	}//end groupShare()

	/**
	 * A member's share row on its copy.
	 *
	 * @param string $id     The row id
	 * @param string $member The member
	 *
	 * @return ShareTarget
	 */
	private static function row(string $id, string $member): ShareTarget {
		$row = new ShareTarget();
		$row->setId($id);
		$row->setTargetUserId($member);
		$row->setSecretId('copy-' . $member);
		$row->setGroupShareId('gs-1');
		return $row;
	}//end row()

	/**
	 * Revoking a vanished group share, or one of a vanished secret, is refused.
	 *
	 * @return void
	 */
	public function testRevokeRefusesAVanishedGroupShareOrSecret(): void {
		$this->mapper->method('findById')->willReturnCallback(
			static fn (string $id): GroupShare => $id === 'gs-1' ? self::groupShare(id: 'gs-1', secretId: 'gone') : throw new DoesNotExistException('gone')
		);
		$this->secretMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$this->mapper->expects($this->never())->method('delete');

		try {
			$this->service->revokeGroupShare(groupShareId: 'gs-x', userId: 'alice');
			$this->fail('A vanished group share was revoked');
		} catch (InvalidArgumentException $exception) {
			$this->assertSame('Group share not found', $exception->getMessage());
		}

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Secret not found');
		$this->service->revokeGroupShare(groupShareId: 'gs-1', userId: 'alice');
	}//end testRevokeRefusesAVanishedGroupShareOrSecret()

	/**
	 * A member share the pending scan cannot judge mid-revoke rolls the
	 * whole revoke back and rethrows.
	 *
	 * @return void
	 */
	public function testRevokeRollsBackWhenAMemberShareWaitsForTheScan(): void {
		$this->mapper->method('findById')->willReturn(self::groupShare(id: 'gs-1', secretId: 'src'));
		$this->secretMapper->method('findById')->willReturn(self::secret(id: 'src', owner: 'alice'));
		$this->bulkGrantMapper->method('findByGroupShare')->willReturn([self::row(id: 'st-bob', member: 'bob')]);
		$this->scan->method('refuseUnjudged')->willReturn(false);
		$pending = new ShareScanPendingException('waits for the scan');
		$this->revocation->method('revokeShare')->willThrowException($pending);
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');
		$this->bulkGrantMapper->expects($this->never())->method('deleteByGroupShare');
		$this->mapper->expects($this->never())->method('delete');

		try {
			$this->service->revokeGroupShare(groupShareId: 'gs-1', userId: 'alice');
			$this->fail('The revoke went on past an unjudged member share');
		} catch (ShareScanPendingException $exception) {
			$this->assertSame($pending, $exception);
		}
	}//end testRevokeRollsBackWhenAMemberShareWaitsForTheScan()

	/**
	 * A vanished secret has no group shares to list.
	 *
	 * @return void
	 */
	public function testGroupSharesOfAVanishedSecretAreEmpty(): void {
		$this->secretMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));
		$this->mapper->expects($this->never())->method('findBySecret');

		$this->assertSame([], $this->service->getGroupSharesForSecret(secretId: 'gone', userId: 'alice'));
	}//end testGroupSharesOfAVanishedSecretAreEmpty()

	/**
	 * A new member is not announced for a vanished secret or a secret they own.
	 *
	 * @return void
	 */
	public function testANewMemberIsNotAnnouncedForAVanishedOrOwnSecret(): void {
		$this->mapper->method('findByGroup')->willReturn([
			self::groupShare(id: 'gs-1', secretId: 'gone'),
			self::groupShare(id: 'gs-2', secretId: 'own'),
			self::groupShare(id: 'gs-3', secretId: 'other'),
		]);
		$this->secretMapper->method('findById')->willReturnCallback(
			static fn (string $id): Secret => match ($id) {
				'own' => self::secret(id: 'own', owner: 'bob'),
				'other' => self::secret(id: 'other', owner: 'alice'),
				default => throw new DoesNotExistException('gone'),
			}
		);
		$this->notifications->expects($this->once())->method('notify')
			->with('group_member_added', 'alice', $this->anything(), 'secret', 'other');

		$this->assertSame(1, $this->service->handleNewGroupMember(userId: 'bob', groupId: 'crew'));
	}//end testANewMemberIsNotAnnouncedForAVanishedOrOwnSecret()

	/**
	 * On a member's leave a vanished copy's row goes; a row the scan
	 * quarantined stays with its copy; an unjudged row goes and keeps its copy.
	 *
	 * @return void
	 */
	public function testAMemberLeaveKeepsWhatTheScanHoldsBack(): void {
		$this->mapper->method('findByGroup')->willReturn([self::groupShare(id: 'gs-1', secretId: 'src')]);
		$vanished = self::row(id: 'st-vanished', member: 'bob');
		$vanished->setSecretId('gone');
		$quarantined = self::row(id: 'st-quarantined', member: 'bob');
		$unjudged = self::row(id: 'st-unjudged', member: 'bob');
		$unjudged->setSecretId('copy-unjudged');
		$this->bulkGrantMapper->method('findByGroupShare')->willReturn([$vanished, $quarantined, $unjudged]);
		$this->secretMapper->method('findById')->willReturnCallback(
			static fn (string $id): Secret => match ($id) {
				'copy-bob' => self::secret(id: 'copy-bob', owner: 'bob'),
				'copy-unjudged' => self::secret(id: 'copy-unjudged', owner: 'bob'),
				default => throw new DoesNotExistException('gone'),
			}
		);
		$this->scan->method('heldBack')->willReturnCallback(
			static fn (ShareTarget $row): ?string => match ($row->getId()) {
				'st-quarantined' => ShareQuarantineScanner::HELD_QUARANTINED,
				default => ShareQuarantineScanner::HELD_UNJUDGED,
			}
		);
		$deleted = [];
		$this->shareTargetMapper->method('delete')->willReturnCallback(
			static function (ShareTarget $row) use (&$deleted): ShareTarget {
				$deleted[] = $row->getId();
				return $row;
			}
		);
		$this->secretMapper->expects($this->never())->method('delete');
		$this->revocation->expects($this->never())->method('endCopyPartnerShares');

		$this->assertSame(2, $this->service->handleMemberLeave(userId: 'bob', groupId: 'crew'));
		$this->assertSame(['st-vanished', 'st-unjudged'], $deleted);
		$this->assertSame(
			[
				'Kept the departing member\'s share row and copy the pending quarantine scan quarantined',
				'Kept the copy of the departing member\'s share row the pending quarantine scan cannot judge',
			],
			$this->warnings
		);
	}//end testAMemberLeaveKeepsWhatTheScanHoldsBack()

	/**
	 * A restriction change judges every member row first, and a refused
	 * re-judgement rolls the change back.
	 *
	 * @return void
	 */
	public function testARefusedRestrictionChangeRollsBack(): void {
		$this->secretMapper->method('findById')->willReturn(self::secret(id: 'src', owner: 'alice'));
		$group = $this->createStub(IGroup::class);
		$group->method('getUsers')->willReturn([]);
		$this->groupManager->method('get')->willReturn($group);
		$existing = self::groupShare(id: 'gs-1', secretId: 'src');
		$this->mapper->method('findBySecretAndGroup')->willReturn($existing);
		$this->mapper->method('update')->willReturnArgument(0);
		$member = self::row(id: 'st-bob', member: 'bob');
		$this->bulkGrantMapper->method('findByGroupShare')->willReturn([$member]);
		$this->scan->expects($this->once())->method('refuseUnjudged')
			->with($member, 'A share of this group waits for the share quarantine scan, so its restriction cannot be changed yet')
			->willReturn(false);
		$refusal = new ConflictException('cannot judge');
		$this->restrictions->method('resolveTargetsOrRefuse')->willThrowException($refusal);
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		try {
			$this->service->createGroupShare(secretId: 'src', groupId: 'crew', userId: 'alice', restriction: new ShareRestriction(useOnly: true));
			$this->fail('A refused restriction change was kept');
		} catch (ConflictException $exception) {
			$this->assertSame($refusal, $exception);
		}
	}//end testARefusedRestrictionChangeRollsBack()
}//end class
