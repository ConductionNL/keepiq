<?php

/**
 * Unit tests for TeamFolderService (team-folder-sharing §6.1).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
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
use OCA\Keepiq\Db\BulkGrantShareTargetMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegation;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Audit\AuditMetadataPolicy;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Service\GradeChange;
use OCA\Keepiq\Service\MemberRef;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\PartnerShareRevoker;
use OCA\Keepiq\Service\RecipientSecretCopyFactory;
use OCA\Keepiq\Service\RecipientSecretCopyService;
use OCA\Keepiq\Service\SecretOwnerTransferService;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\ShareQuarantineScanner;
use OCA\Keepiq\Service\ShareRowJudge;
use OCA\Keepiq\Service\TeamFolderAuditor;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCA\Keepiq\Service\TeamFolderOffboardingService;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\TeamFolderService;
use OCA\Keepiq\Service\TeamFolderShareService;
use OCA\Keepiq\Service\TeamSecretTransferService;
use OCA\Keepiq\Tests\Support\AdminAreaFixture;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for TeamFolderService.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The service under test
 *   threads through many mappers; the test mirrors its constructor.
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)   One test per behaviour.
 */
#[AllowMockObjectsWithoutExpectations]
class TeamFolderServiceTest extends TestCase {
	use AdminAreaFixture;
	use ShareRowJudgeFixture;

	private TeamFolderService $service;

	private TeamFolderMapper&MockObject $mapper;

	private TeamFolderMemberMapper&MockObject $memberMapper;

	private FolderMapper&MockObject $folderMapper;

	private SecretMapper&MockObject $secretMapper;

	private FederatedShareMapper&Stub $federatedShareMapper;

	private LinkShareMapper&Stub $linkShareMapper;

	private ShareTargetMapper&MockObject $shareTargetMapper;

	private BulkGrantShareTargetMapper&Stub $bulkGrantMapper;

	private EncryptionSuiteMapper&MockObject $suiteMapper;

	private SecretDelegationMapper&Stub $delegationMapper;

	private SecretTypeService&Stub $typeService;

	private IGroupManager&MockObject $groupManager;

	private \OCP\Group\ISubAdmin&MockObject $subAdmin;

	private IUserManager&MockObject $userManager;

	private NotificationService&MockObject $notificationService;

	/**
	 * The pending share quarantine scan.
	 *
	 * @var ShareQuarantineScanner&Stub
	 */
	private ShareQuarantineScanner&Stub $scanner;

	/**
	 * The database connection the service's transactions run on.
	 *
	 * @var IDBConnection&Stub
	 */
	private IDBConnection&MockObject $db;

	/**
	 * The team-folder share service's logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $tfLogger;

	/**
	 * Audit events dispatched by the offboarding auditor.
	 *
	 * @var array<int,AuditEvent>
	 */
	private array $auditEvents = [];

	/**
	 * Build the service with fresh mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(TeamFolderMapper::class);
		$this->memberMapper = $this->createMock(TeamFolderMemberMapper::class);
		$this->folderMapper = $this->createMock(FolderMapper::class);
		$this->secretMapper = $this->createMock(SecretMapper::class);
		$this->federatedShareMapper = $this->createStub(FederatedShareMapper::class);
		$this->linkShareMapper = $this->createStub(LinkShareMapper::class);
		$this->shareTargetMapper = $this->createMock(ShareTargetMapper::class);
		$this->bulkGrantMapper = $this->createStub(
			BulkGrantShareTargetMapper::class
		);
		$this->suiteMapper = $this->createMock(EncryptionSuiteMapper::class);
		$this->delegationMapper = $this->createStub(SecretDelegationMapper::class);
		$this->typeService = $this->createStub(SecretTypeService::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->subAdmin = $this->createMock(\OCP\Group\ISubAdmin::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->notificationService = $this->createMock(NotificationService::class);
		$this->scanner = $this->createStub(ShareQuarantineScanner::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->tfLogger = $this->createMock(LoggerInterface::class);

		$memberships = new TeamFolderMembershipResolver(
			memberMapper: $this->memberMapper,
			folderMapper: $this->folderMapper,
			secretMapper: $this->secretMapper,
			suiteMapper: $this->suiteMapper,
			groupManager: $this->groupManager,
			userManager: $this->userManager,
		);

		$shares = new TeamFolderShareService(
			shareTargetMapper: $this->shareTargetMapper,
			bulkGrantMapper: $this->bulkGrantMapper,
			copies: new RecipientSecretCopyService(
				secretMapper: $this->secretMapper,
				copies: new RecipientSecretCopyFactory(secretMapper: $this->secretMapper, suiteMapper: $this->suiteMapper, typeService: $this->typeService),
				partnerShares: $this->createStub(PartnerShareRevoker::class),
			),
			notificationService: $this->notificationService,
			db: $this->createStub(IDBConnection::class),
			logger: $this->tfLogger,
			rowJudge: $this->shareRowJudge(targets: $this->shareTargetMapper, scanner: $this->scanner));

		$this->service = new TeamFolderService(
			mapper: $this->mapper,
			memberMapper: $this->memberMapper,
			queries: new TeamFolderQueryService(
				mapper: $this->mapper,
				memberMapper: $this->memberMapper,
				folderMapper: $this->folderMapper,
				secretMapper: $this->secretMapper,
				groupManager: $this->groupManager,
				memberships: $memberships,
				subAdmin: $this->subAdmin,
			),
			memberships: $memberships,
			shares: $shares,
			offboarding: new TeamFolderOffboardingService(
				shares: $shares,
				transfers: new TeamSecretTransferService(
					mapper: $this->mapper,
					memberships: $memberships,
					rowJudge: $this->shareRowJudge(targets: $this->shareTargetMapper, secrets: $this->secretMapper),
					delegationMapper: $this->delegationMapper,
					ownerTransfer: new SecretOwnerTransferService(
						db: $this->createStub(IDBConnection::class),
						secretMapper: $this->secretMapper,
						federatedShares: $this->federatedShareMapper,
						linkShares: $this->linkShareMapper,
					),
				),
				areas: $this->areaAuthorizer(groupManager: $this->groupManager),
				logger: $this->createStub(LoggerInterface::class),
				audit: new TeamFolderAuditor(eventDispatcher: $this->auditDispatcher()),
				memberMapper: $this->memberMapper,
				memberships: $memberships,
			),
			audit: new TeamFolderAuditor(eventDispatcher: null),
			notificationService: $this->notificationService,
			db: $this->db,
			rowJudge: $this->shareRowJudge(targets: $this->shareTargetMapper, secrets: $this->secretMapper, scanner: $this->scanner),
		);
	}//end setUp()

	/**
	 * Build a Folder entity.
	 *
	 * @param string $id The folder id
	 * @param string $ownerId The owner
	 * @param string|null $parentId The parent folder id
	 *
	 * @return Folder
	 */
	private function auditDispatcher(): IEventDispatcher {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (object $event): void {
				if ($event instanceof AuditEvent) {
					$this->auditEvents[] = $event;
				}
			}
		);

		return $dispatcher;
	}//end auditDispatcher()

	private function buildFolder(string $id, string $ownerId = 'alice', ?string $parentId = null): Folder {
		$folder = new Folder();
		$folder->setId($id);
		$folder->setName('Folder ' . $id);
		$folder->setOwnerType('user');
		$folder->setOwnerId($ownerId);
		$folder->setParentId($parentId);
		return $folder;
	}//end buildFolder()

	/**
	 * Build a TeamFolder entity.
	 *
	 * @param string $id The team-folder id
	 * @param string $folderId The attached folder id
	 * @param string $ownerId The owner
	 *
	 * @return TeamFolder
	 */
	private function buildTeamFolder(string $id = 'tf-1', string $folderId = 'folder-1', string $ownerId = 'alice'): TeamFolder {
		$teamFolder = new TeamFolder();
		$teamFolder->setId($id);
		$teamFolder->setFolderId($folderId);
		$teamFolder->setOwnerId($ownerId);
		$teamFolder->setCreatedAt(new DateTime());
		return $teamFolder;
	}//end buildTeamFolder()

	/**
	 * Build a membership row.
	 *
	 * @param string $type The member type
	 * @param string $id The member id
	 * @param string $tfId The team-folder id
	 *
	 * @return TeamFolderMember
	 */
	private function buildMember(string $type, string $id, string $tfId = 'tf-1'): TeamFolderMember {
		$member = new TeamFolderMember();
		$member->setId('m-' . $type . '-' . $id);
		$member->setTeamFolderId($tfId);
		$member->setMemberType($type);
		$member->setMemberId($id);
		return $member;
	}//end buildMember()

	/**
	 * Build an IGroup mock returning the given user ids.
	 *
	 * @param string[] $userIds The member user ids
	 * @param string $groupId The group's id (getGID)
	 *
	 * @return IGroup
	 */
	private function buildGroup(array $userIds, string $groupId = ''): IGroup {
		$users = [];
		foreach ($userIds as $userId) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($userId);
			$users[] = $user;
		}

		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn($users);
		$group->method('getGID')->willReturn($groupId);
		return $group;
	}//end buildGroup()

	/**
	 * shareFolder rejects a caller who does not own the folder.
	 *
	 * @return void
	 */
	public function testShareFolderRejectsNonOwner(): void {
		$this->folderMapper->method('findById')->willReturn($this->buildFolder(id: 'folder-1', ownerId: 'alice'));

		$this->expectException(InvalidArgumentException::class);
		$this->service->shareFolder(folderId: 'folder-1', userId: 'mallory');
	}//end testShareFolderRejectsNonOwner()

	/**
	 * shareFolder is idempotent: an already-shared folder returns the
	 * existing TeamFolder without inserting a duplicate.
	 *
	 * @return void
	 */
	public function testShareFolderIdempotent(): void {
		$this->folderMapper->method('findById')->willReturn($this->buildFolder(id: 'folder-1'));
		$existing = $this->buildTeamFolder();
		$this->mapper->method('findByFolder')->willReturn($existing);
		$this->mapper->expects($this->never())->method('insert');

		$result = $this->service->shareFolder(folderId: 'folder-1', userId: 'alice');
		$this->assertSame($existing, $result);
	}//end testShareFolderIdempotent()

	/**
	 * addMember expands a group and skips members without an active
	 * EncryptionSuite silently (they appear in no recipient list).
	 *
	 * @return void
	 */
	public function testAddMemberSkipsSuitelessGroupMembers(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->groupManager->method('get')->willReturn($this->buildGroup(userIds: ['bob', 'carol']));
		$this->memberMapper->method('findByTeamFolder')->willReturn([]);
		$this->memberMapper->method('findMembership')
			->willThrowException(new DoesNotExistException(''));
		$this->memberMapper->method('insert')->willReturnArgument(0);
		$this->folderMapper->method('getSubtreeIds')->willReturn(['folder-1']);
		$this->secretMapper->method('findByOwner')->willReturn([]);

		// bob has a suite; carol does not.
		$suite = new EncryptionSuite();
		$suite->setId('suite-bob');
		$suite->setCertificate('-----BEGIN CERTIFICATE-----BOB');
		$this->suiteMapper->method('findActiveByOwner')
			->willReturnCallback(
				static function (string $ownerType, string $ownerId) use ($suite) {
					if ($ownerId === 'bob') {
						return $suite;
					}

					throw new DoesNotExistException('');
				}
			);

		$payload = $this->service->addMember(
			teamFolderId: 'tf-1',
			member: new MemberRef(type: 'group', id: 'devops'),
			userId: 'alice'
		);

		$this->assertCount(1, $payload['recipients']);
		$this->assertSame('bob', $payload['recipients'][0]['userId']);
	}//end testAddMemberSkipsSuitelessGroupMembers()

	/**
	 * addMember answers with the users the folder did not cover before as
	 * recipients: a group member who is already covered, and the owner, get no new key.
	 *
	 * @return void
	 */
	public function testAddMemberSendsKeysOnlyToNewlyCoveredUsers(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->groupManager->method('get')->willReturn($this->buildGroup(userIds: ['alice', 'bob', 'carol']));
		$covered = new TeamFolderMember();
		$covered->setId('mem-bob');
		$covered->setTeamFolderId('tf-1');
		$covered->setMemberType('user');
		$covered->setMemberId('bob');
		$this->memberMapper->method('findByTeamFolder')->willReturn([$covered]);
		$this->memberMapper->method('findMembership')->willThrowException(new DoesNotExistException(''));
		$this->memberMapper->method('insert')->willReturnArgument(0);
		$this->folderMapper->method('getSubtreeIds')->willReturn(['folder-1']);
		$this->secretMapper->method('findByOwner')->willReturn([]);
		$this->suiteMapper->method('findActiveByOwner')->willReturnCallback(
			static function (string $ownerType, string $ownerId): EncryptionSuite {
				$suite = new EncryptionSuite();
				$suite->setId('suite-' . $ownerId);
				$suite->setCertificate('-----BEGIN CERTIFICATE-----' . $ownerId);
				return $suite;
			}
		);

		$payload = $this->service->addMember(
			teamFolderId: 'tf-1',
			member: new MemberRef(type: 'group', id: 'devops'),
			userId: 'alice'
		);

		$this->assertSame(['carol'], array_column($payload['recipients'], 'userId'));
	}//end testAddMemberSendsKeysOnlyToNewlyCoveredUsers()

	/**
	 * addMember refuses the folder owner and a group that does not exist,
	 * and stores nothing.
	 *
	 * @return void
	 */
	public function testAddMemberRefusesTheOwnerAndAnUnknownGroup(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->groupManager->method('get')->willReturn(null);
		$this->memberMapper->expects($this->never())->method('insert');

		foreach ([new MemberRef(type: 'user', id: 'alice'), new MemberRef(type: 'group', id: 'ghosts')] as $member) {
			try {
				$this->service->addMember(teamFolderId: 'tf-1', member: $member, userId: 'alice');
				$this->fail('Adding ' . $member->id . ' was not refused');
			} catch (InvalidArgumentException $refused) {
				$this->assertNotSame('', $refused->getMessage());
			}
		}
	}//end testAddMemberRefusesTheOwnerAndAnUnknownGroup()

	/**
	 * resolveRecipients unions memberships along the folder ancestor
	 * chain (nested subfolders inherit, union-only).
	 *
	 * @return void
	 */
	public function testResolveRecipientsUnionsAncestorChain(): void {
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$secret->setFolderId('child');
		$this->secretMapper->method('findById')->willReturn($secret);

		$child = $this->buildFolder(id: 'child', parentId: 'parent');
		$parent = $this->buildFolder(id: 'parent');
		$this->folderMapper->method('findById')->willReturnCallback(
			static fn (string $id) => $id === 'child' ? $child : $parent
		);

		$childTf = $this->buildTeamFolder(id: 'tf-child', folderId: 'child');
		$parentTf = $this->buildTeamFolder(id: 'tf-parent', folderId: 'parent');
		$this->mapper->method('findByFolder')->willReturnCallback(
			static function (string $folderId) use ($childTf, $parentTf) {
				if ($folderId === 'child') {
					return $childTf;
				}

				if ($folderId === 'parent') {
					return $parentTf;
				}

				throw new DoesNotExistException('');
			}
		);

		$this->memberMapper->method('findByTeamFolder')->willReturnCallback(
			fn (string $teamFolderId) => $teamFolderId === 'tf-child' ? [$this->buildMember(type: 'user', id: 'bob', tfId: 'tf-child')] : [$this->buildMember(type: 'user', id: 'carol', tfId: 'tf-parent')]
		);

		$recipients = $this->service->resolveRecipients(secretId: 'sec-1');
		sort($recipients);
		$this->assertSame(['bob', 'carol'], $recipients);
	}//end testResolveRecipientsUnionsAncestorChain()

	/**
	 * The secret's owner is never one of its recipients, even as a member.
	 *
	 * @return void
	 */
	public function testResolveRecipientsLeavesOutTheOwner(): void {
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$secret->setFolderId('child');
		$this->secretMapper->method('findById')->willReturn($secret);
		$child = $this->buildFolder(id: 'child');
		$this->folderMapper->method('findById')->willReturn($child);
		$childTf = $this->buildTeamFolder(id: 'tf-child', folderId: 'child');
		$this->mapper->method('findByFolder')->willReturnCallback(
			static fn (string $folderId) => $folderId === 'child' ? $childTf : throw new DoesNotExistException('')
		);
		$this->memberMapper->method('findByTeamFolder')->willReturn(
			[$this->buildMember(type: 'user', id: 'alice', tfId: 'tf-child'), $this->buildMember(type: 'user', id: 'bob', tfId: 'tf-child')]
		);

		$this->assertSame(['bob'], $this->service->resolveRecipients(secretId: 'sec-1'));
	}//end testResolveRecipientsLeavesOutTheOwner()

	/**
	 * registerFanOutShares creates the recipient copy + ShareTarget with
	 * team_folder_id provenance, and a retried row is a no-op (idempotent
	 * upsert — never a double share).
	 *
	 * @return void
	 */
	public function testRegisterFanOutSharesIdempotent(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->folderMapper->method('getSubtreeIds')->willReturn(['folder-1']);

		$source = new Secret();
		$source->setId('sec-1');
		$source->setName('Wiki admin');
		$source->setOwnerType('user');
		$source->setOwnerId('alice');
		$source->setTypeId('type-login');
		$source->setTotp('SOURCE-TOTP');
		$source->setPasskeys('SOURCE-PASSKEYS');
		$this->secretMapper->method('findByOwner')->willReturn([$source]);
		$this->secretMapper->method('findById')->willReturn($source);

		$suite = new EncryptionSuite();
		$suite->setId('suite-bob');
		$suite->setCertificate('CERT');
		$this->suiteMapper->method('findActiveByOwner')->willReturn($suite);
		$this->typeService->method('resolveTypeForSecret')->willReturn('type-login');

		// First call: no existing pair → creates. Second call: pair exists.
		$firstRun = true;
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')
			->willReturnCallback(
				static function () use (&$firstRun) {
					if ($firstRun === true) {
						$firstRun = false;
						throw new DoesNotExistException('');
					}

					return new ShareTarget();
				}
			);

		$insertedTargets = [];
		$this->shareTargetMapper->method('insert')->willReturnCallback(
			static function (ShareTarget $row) use (&$insertedTargets) {
				$insertedTargets[] = $row;
				return $row;
			}
		);
		$insertedCopies = [];
		$this->secretMapper->method('insert')->willReturnCallback(
			static function (Secret $row) use (&$insertedCopies) {
				$insertedCopies[] = $row;
				return $row;
			}
		);

		$row = [
			'sourceSecretId' => 'sec-1',
			'targetUserId' => 'bob',
			'encryptedKey' => 'CIPHERTEXT_PLACEHOLDER',
			'encryptedTotp' => 'TOTP_PLACEHOLDER',
			'encryptedPasskeys' => 'PASSKEYS_PLACEHOLDER',
		];

		$result = $this->service->registerFanOutShares(teamFolderId: 'tf-1', shares: [$row], userId: 'alice');
		$this->assertSame(1, $result['created']);
		// The created descriptors carry the copy id so the client can
		// re-wrap attachment file keys for the new recipient.
		$this->assertCount(1, $result['rows']);
		$this->assertSame('bob', $result['rows'][0]['targetUserId']);
		$this->assertSame($insertedCopies[0]->getId(), $result['rows'][0]['recipientSecretId']);
		$this->assertCount(1, $insertedTargets);
		$this->assertSame('tf-1', $insertedTargets[0]->getTeamFolderId());
		$this->assertCount(1, $insertedCopies);
		$this->assertSame('bob', $insertedCopies[0]->getOwnerId());
		$this->assertSame(['TOTP_PLACEHOLDER', 'PASSKEYS_PLACEHOLDER'], [$insertedCopies[0]->getTotp(), $insertedCopies[0]->getPasskeys()]);

		// Retry: the pair now exists → no new rows, count 0.
		$resultRetry = $this->service->registerFanOutShares(teamFolderId: 'tf-1', shares: [$row], userId: 'alice');
		$this->assertSame(0, $resultRetry['created']);
		$this->assertSame([], $resultRetry['rows']);
		$this->assertSame([['sourceSecretId' => 'sec-1', 'targetUserId' => 'bob', 'reason' => 'exists']], $resultRetry['skipped']);
		$this->assertCount(1, $insertedTargets);
	}//end testRegisterFanOutSharesIdempotent()

	/**
	 * A fan-out row that leaves out the TOTP seed or passkeys the source holds,
	 * or carries ones it does not, mints no copy, so the pair stays missing.
	 *
	 * @return void
	 */
	public function testAFanOutRowThatDoesNotMirrorTheSourcesTotpOrPasskeysIsSkipped(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->folderMapper->method('getSubtreeIds')->willReturn(['folder-1']);

		$source = new Secret();
		$source->setId('sec-1');
		$source->setOwnerType('user');
		$source->setOwnerId('alice');
		$source->setTotp('SOURCE-TOTP');
		$this->secretMapper->method('findByOwner')->willReturn([$source]);
		$this->secretMapper->method('findById')->willReturn($source);
		$this->suiteMapper->method('findActiveByOwner')->willReturn(new EncryptionSuite());
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')->willThrowException(new DoesNotExistException(''));
		$this->secretMapper->expects($this->never())->method('insert');
		$this->shareTargetMapper->expects($this->never())->method('insert');

		$rows = [
			['sourceSecretId' => 'sec-1', 'targetUserId' => 'bob', 'encryptedKey' => 'K'],
			['sourceSecretId' => 'sec-1', 'targetUserId' => 'carol', 'encryptedKey' => 'K', 'encryptedTotp' => 'T', 'encryptedPasskeys' => 'P'],
		];
		$rows[] = ['sourceSecretId' => 'sec-1', 'targetUserId' => 'dan'];
		$result = $this->service->registerFanOutShares(teamFolderId: 'tf-1', shares: $rows, userId: 'alice');

		$this->assertSame(0, $result['created']);
		$this->assertSame([], $result['rows']);
		// Each skipped row comes back with its reason, so the client can stop retrying it.
		$this->assertSame(
			[
				['sourceSecretId' => 'sec-1', 'targetUserId' => 'bob', 'reason' => 'copy_fields_mismatch'],
				['sourceSecretId' => 'sec-1', 'targetUserId' => 'carol', 'reason' => 'copy_fields_mismatch'],
				['sourceSecretId' => 'sec-1', 'targetUserId' => 'dan', 'reason' => 'incomplete'],
			],
			$result['skipped']
		);
	}//end testAFanOutRowThatDoesNotMirrorTheSourcesTotpOrPasskeysIsSkipped()

	/**
	 * removeMember revokes only the derived copies of users no longer
	 * covered by any remaining membership.
	 *
	 * @return void
	 */
	public function testRemoveMemberRevokesOnlyUncoveredUsers(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());

		$groupMembership = $this->buildMember(type: 'group', id: 'devops');
		$this->memberMapper->method('findById')->willReturn($groupMembership);
		// After deletion, bob is STILL covered by a direct user membership;
		// carol is not.
		$this->memberMapper->method('findByTeamFolder')
			->willReturn([$this->buildMember(type: 'user', id: 'bob')]);
		$this->groupManager->method('get')->willReturn($this->buildGroup(userIds: ['bob', 'carol']));

		$carolShare = new ShareTarget();
		$carolShare->setId('st-carol');
		$carolShare->setSecretId('copy-carol');
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')
			->willReturnCallback(
				static fn (string $teamFolderId, string $targetUserId) => $targetUserId === 'carol' ? [$carolShare] : []
			);
		$this->secretMapper->method('findById')->willThrowException(new DoesNotExistException(''));

		$deleted = [];
		$this->shareTargetMapper->method('delete')->willReturnCallback(
			static function (ShareTarget $row) use (&$deleted) {
				$deleted[] = $row->getId();
				return $row;
			}
		);

		$revoked = $this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'm-group-devops', userId: 'alice');
		$this->assertSame(1, $revoked);
		$this->assertSame(['st-carol'], $deleted);
	}//end testRemoveMemberRevokesOnlyUncoveredUsers()

	/**
	 * While the share quarantine scan is pending, an owner removing a member
	 * whose share row it cannot judge is refused before anything changes.
	 *
	 * @return void
	 */
	public function testRemovingAMemberWaitsForARowTheScanCannotJudge(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->memberMapper->method('findById')->willReturn($this->buildMember(type: 'user', id: 'carol'));
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')->willReturn([$this->carolsRow()]);
		$this->scanner->method('heldBack')->willReturn(ShareQuarantineScanner::HELD_UNJUDGED);
		$this->memberMapper->expects($this->never())->method('delete');
		$this->shareTargetMapper->expects($this->never())->method('delete');

		$this->expectException(ShareScanPendingException::class);
		$this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'm-user-carol', userId: 'alice');
	}//end testRemovingAMemberWaitsForARowTheScanCannotJudge()

	/**
	 * A membership whose end date passed cannot wait for the scan: the
	 * membership goes, the row the scan cannot judge is removed, and its copy
	 * is kept.
	 *
	 * @return void
	 */
	public function testAnEndedMembershipDropsARowTheScanCannotJudgeAndKeepsItsCopy(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->memberMapper->method('findById')->willReturn($this->buildMember(type: 'user', id: 'carol'));
		$this->memberMapper->method('findByTeamFolder')->willReturn([]);
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')->willReturn([$this->carolsRow()]);
		$this->scanner->method('heldBack')->willReturn(ShareQuarantineScanner::HELD_UNJUDGED);
		$this->memberMapper->expects($this->once())->method('delete');
		$this->secretMapper->expects($this->never())->method('delete');
		$deleted = [];
		$this->shareTargetMapper->method('delete')->willReturnCallback(
			static function (ShareTarget $row) use (&$deleted) {
				$deleted[] = $row->getId();
				return $row;
			}
		);

		$this->assertSame(1, $this->service->expireMember(teamFolderId: 'tf-1', membershipId: 'm-user-carol', ownerId: 'alice'));
		$this->assertSame(['st-carol'], $deleted);
	}//end testAnEndedMembershipDropsARowTheScanCannotJudgeAndKeepsItsCopy()

	/**
	 * A row the scan clears in the check before the removal, but cannot
	 * judge when it is revoked, refuses the removal as a whole: the membership
	 * delete is rolled back and no row is revoked.
	 *
	 * @return void
	 */
	public function testARemovalRefusedAfterItsCheckChangesNothing(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->memberMapper->method('findById')->willReturn($this->buildMember(type: 'user', id: 'carol'));
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')->willReturn([$this->carolsRow()]);
		$this->scanner->method('heldBack')->willReturnOnConsecutiveCalls(null, ShareQuarantineScanner::HELD_UNJUDGED);
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');
		$this->shareTargetMapper->expects($this->never())->method('delete');

		$this->expectException(ShareScanPendingException::class);
		$this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'm-user-carol', userId: 'alice');
	}//end testARemovalRefusedAfterItsCheckChangesNothing()

	/**
	 * Only the users who lose access are checked before a removal: a row of
	 * a user another membership still covers cannot hold it back.
	 *
	 * @return void
	 */
	public function testAUserStillCoveredCannotHoldARemovalBack(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$groupMembership = $this->buildMember(type: 'group', id: 'devops');
		$this->memberMapper->method('findById')->willReturn($groupMembership);
		$this->memberMapper->method('findByTeamFolder')->willReturn([$groupMembership, $this->buildMember(type: 'user', id: 'bob')]);
		$this->groupManager->method('get')->willReturn($this->buildGroup(userIds: ['bob', 'carol']));
		$bobsRow = new ShareTarget();
		$bobsRow->setId('st-bob');
		$bobsRow->setTargetUserId('bob');
		$bobsRow->setSecretId('copy-bob');
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')->willReturnCallback(
			static fn (string $teamFolderId, string $targetUserId): array => ($targetUserId === 'bob' ? [$bobsRow] : [])
		);
		$this->scanner->method('heldBack')->willReturn(ShareQuarantineScanner::HELD_UNJUDGED);

		$this->assertSame(0, $this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'm-group-devops', userId: 'alice'));
	}//end testAUserStillCoveredCannotHoldARemovalBack()

	/**
	 * Carol's row in tf-1, naming her copy.
	 *
	 * @return ShareTarget
	 */
	private function carolsRow(): ShareTarget {
		$row = new ShareTarget();
		$row->setId('st-carol');
		$row->setTargetUserId('carol');
		$row->setSecretId('copy-carol');

		return $row;
	}//end carolsRow()

	/**
	 * handleGroupMemberJoin notifies the folder owner (approval required
	 * before any share is created).
	 *
	 * @return void
	 */
	public function testGroupJoinNotifiesOwnerWithoutSharing(): void {
		$this->memberMapper->method('findGroupMemberships')
			->willReturn([$this->buildMember(type: 'group', id: 'devops')]);
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->shareTargetMapper->expects($this->never())->method('insert');
		$this->notificationService->expects($this->once())->method('notify')
			->with(
				subject: 'team_folder_join_request',
				recipientId: 'alice',
				params: $this->anything(),
				objectType: 'team_folder',
				objectId: 'tf-1',
			);

		$count = $this->service->handleGroupMemberJoin(userId: 'dave', groupId: 'devops');
		$this->assertSame(1, $count);
	}//end testGroupJoinNotifiesOwnerWithoutSharing()

	/**
	 * handleGroupMemberLeave auto-revokes derived shares, but keeps them
	 * when another membership still covers the user.
	 *
	 * @return void
	 */
	public function testGroupLeaveRevokesUnlessStillCovered(): void {
		$this->memberMapper->method('findGroupMemberships')
			->willReturn([$this->buildMember(type: 'group', id: 'devops')]);

		// Remaining membership does NOT cover dave.
		$this->memberMapper->method('findByTeamFolder')
			->willReturn([$this->buildMember(type: 'user', id: 'bob')]);

		$daveShare = new ShareTarget();
		$daveShare->setId('st-dave');
		$daveShare->setSecretId('copy-dave');
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')->willReturn([$daveShare]);
		$this->secretMapper->method('findById')->willThrowException(new DoesNotExistException(''));

		$revoked = $this->service->handleGroupMemberLeave(userId: 'dave', groupId: 'devops');
		$this->assertSame(1, $revoked);
	}//end testGroupLeaveRevokesUnlessStillCovered()

	/**
	 * A group leave cannot wait for the share quarantine scan: a row it
	 * cannot judge is removed, its copy kept, and the removal logged.
	 *
	 * @return void
	 */
	public function testAGroupLeaveDropsARowTheScanCannotJudgeAndKeepsItsCopy(): void {
		$this->memberMapper->method('findGroupMemberships')->willReturn([$this->buildMember(type: 'group', id: 'devops')]);
		$this->memberMapper->method('findByTeamFolder')->willReturn([$this->buildMember(type: 'user', id: 'bob')]);
		$daveShare = new ShareTarget();
		$daveShare->setId('st-dave');
		$daveShare->setTargetUserId('dave');
		$daveShare->setSecretId('copy-dave');
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')->willReturn([$daveShare]);
		$this->scanner->method('heldBack')->willReturn(ShareQuarantineScanner::HELD_UNJUDGED);
		$this->shareTargetMapper->expects($this->once())->method('delete')->with($daveShare);
		$this->secretMapper->expects($this->never())->method('delete');
		$this->tfLogger->expects($this->once())->method('warning');

		$this->assertSame(1, $this->service->handleGroupMemberLeave(userId: 'dave', groupId: 'devops'));
	}//end testAGroupLeaveDropsARowTheScanCannotJudgeAndKeepsItsCopy()

	/**
	 * A manager leaving the folder themselves cannot be refused either: a
	 * row the scan cannot judge is removed, its copy kept, and the removal
	 * logged.
	 *
	 * @return void
	 */
	public function testLeavingTheFolderDropsARowTheScanCannotJudgeAndKeepsItsCopy(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->folderMapper->method('findById')->willReturn($this->buildFolder('folder-1'));
		$olga = new TeamFolderMember();
		$olga->setId('mem-olga');
		$olga->setTeamFolderId('tf-1');
		$olga->setMemberType('user');
		$olga->setMemberId('olga');
		$olga->setGrade('manage');
		$left = false;
		$this->memberMapper->method('findById')->willReturn($olga);
		$this->memberMapper->method('findByTeamFolder')->willReturnCallback(
			static function () use (&$left, $olga): array {
				return ($left === true ? [] : [$olga]);
			}
		);
		$this->memberMapper->method('delete')->willReturnCallback(
			static function (TeamFolderMember $row) use (&$left): TeamFolderMember {
				$left = true;
				return $row;
			}
		);
		$olgasRow = new ShareTarget();
		$olgasRow->setId('st-olga');
		$olgasRow->setTargetUserId('olga');
		$olgasRow->setSecretId('copy-olga');
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')->willReturn([$olgasRow]);
		$this->scanner->method('heldBack')->willReturn(ShareQuarantineScanner::HELD_UNJUDGED);
		$this->shareTargetMapper->expects($this->once())->method('delete')->with($olgasRow);
		$this->secretMapper->expects($this->never())->method('delete');
		$this->tfLogger->expects($this->once())->method('warning');

		$this->assertSame(1, $this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'mem-olga', userId: 'olga'));
	}//end testLeavingTheFolderDropsARowTheScanCannotJudgeAndKeepsItsCopy()

	/**
	 * handleGroupMemberLeave keeps shares when a direct membership still
	 * covers the departing user.
	 *
	 * @return void
	 */
	public function testGroupLeaveKeepsCoveredUser(): void {
		$this->memberMapper->method('findGroupMemberships')
			->willReturn([$this->buildMember(type: 'group', id: 'devops')]);
		// dave is ALSO a direct member.
		$this->memberMapper->method('findByTeamFolder')
			->willReturn([$this->buildMember(type: 'user', id: 'dave')]);
		$this->shareTargetMapper->expects($this->never())->method('delete');

		$revoked = $this->service->handleGroupMemberLeave(userId: 'dave', groupId: 'devops');
		$this->assertSame(0, $revoked);
	}//end testGroupLeaveKeepsCoveredUser()

	/**
	 * offboard requires admin authorization.
	 *
	 * @return void
	 */
	public function testOffboardRejectsNonAdmin(): void {
		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->groupManager->method('isInGroup')->willReturn(false);

		$this->expectException(InvalidArgumentException::class);
		$this->service->offboard(leavingUserId: 'dave', successorUserId: 'bob', adminId: 'mallory');
	}//end testOffboardRejectsNonAdmin()

	/**
	 * offboard revokes the leaver's team-derived shares and transfers
	 * owned team secrets via a permanent delegation + owner reassignment;
	 * secrets without a successor copy are skipped.
	 *
	 * @return void
	 */
	public function testOffboardRevokesAndTransfers(): void {
		$this->groupManager->method('isAdmin')->willReturn(true);

		// Leaver holds one team-derived share + one direct share.
		$teamShare = new ShareTarget();
		$teamShare->setId('st-team');
		$teamShare->setSecretId('copy-1');
		$teamShare->setTeamFolderId('tf-x');
		$directShare = new ShareTarget();
		$directShare->setId('st-direct');
		$directShare->setSecretId('copy-2');
		$this->shareTargetMapper->method('findByTargetUser')->willReturn([$teamShare, $directShare]);

		$deletedShareIds = [];
		$this->shareTargetMapper->method('delete')->willReturnCallback(
			static function (ShareTarget $row) use (&$deletedShareIds) {
				$deletedShareIds[] = $row->getId();
				return $row;
			}
		);

		// Leaver owns one team folder containing two secrets.
		$this->mapper->method('findByOwner')->willReturn(
			[$this->buildTeamFolder(id: 'tf-dave', folderId: 'folder-dave', ownerId: 'dave')]
		);
		$this->folderMapper->method('getSubtreeIds')->willReturn(['folder-dave']);
		$secretA = new Secret();
		$secretA->setId('sec-a');
		$secretA->setName('A');
		$secretA->setOwnerId('dave');
		$secretB = new Secret();
		$secretB->setId('sec-b');
		$secretB->setName('B');
		$this->secretMapper->method('findByOwner')->willReturn([$secretA, $secretB]);
		$bobsCopy = new Secret();
		$bobsCopy->setId('bob-copy-a');
		$bobsCopy->setOwnerType('user');
		$bobsCopy->setOwnerId('bob');
		$this->secretMapper->method('findById')->willReturnCallback(
			static function (string $id) use ($secretA, $bobsCopy): Secret {
				if ($id === 'sec-a') {
					return $secretA;
				}

				if ($id === 'bob-copy-a') {
					return $bobsCopy;
				}

				throw new DoesNotExistException('');
			}
		);

		// Successor holds a copy of sec-a only.
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')
			->willReturnCallback(
				static function (string $sourceSecretId, string $targetUserId) {
					if ($sourceSecretId === 'sec-a') {
						$row = new ShareTarget();
						$row->setTargetUserId($targetUserId);
						$row->setSecretId('bob-copy-a');
						return $row;
					}

					throw new DoesNotExistException('');
				}
			);

		$insertedDelegations = [];
		$this->delegationMapper->method('insert')->willReturnCallback(
			static function (SecretDelegation $row) use (&$insertedDelegations) {
				$insertedDelegations[] = $row;
				return $row;
			}
		);
		$reassigned = [];
		$this->secretMapper->method('reassignOwner')->willReturnCallback(
			static function (string $secretId, string $newOwnerId) use (&$reassigned): void {
				$reassigned[] = [$secretId, $newOwnerId];
			}
		);
		$partnerSharesReassigned = [];
		$this->federatedShareMapper->method('reassignOwner')->willReturnCallback(
			static function (string $sourceSecretId, string $ownerId) use (&$partnerSharesReassigned): int {
				$partnerSharesReassigned[] = [$sourceSecretId, $ownerId];
				return 1;
			}
		);
		$linkSharesReassigned = [];
		$this->linkShareMapper->method('reassignCreator')->willReturnCallback(
			static function (string $secretId, string $fromUserId, string $toUserId) use (&$linkSharesReassigned): int {
				$linkSharesReassigned[] = [$secretId, $fromUserId, $toUserId];
				return 1;
			}
		);

		// Dave is a direct member of two team folders (#747).
		$memberA = new TeamFolderMember();
		$memberA->setId('m-a');
		$memberB = new TeamFolderMember();
		$memberB->setId('m-b');
		$this->memberMapper->method('findUserMemberships')
			->willReturnMap([['dave', [$memberA, $memberB]]]);
		$deletedMemberIds = [];
		$this->memberMapper->method('delete')->willReturnCallback(
			static function (TeamFolderMember $row) use (&$deletedMemberIds) {
				$deletedMemberIds[] = $row->getId();
				return $row;
			}
		);

		$summary = $this->service->offboard(leavingUserId: 'dave', successorUserId: 'bob', adminId: 'admin');

		// The leaver is no longer a member, so "Share now" cannot re-share to them.
		$this->assertSame(['m-a', 'm-b'], $deletedMemberIds);
		$this->assertSame(2, $summary['membershipsRemoved']);
		$this->assertSame([], $summary['stillCoveredByGroups']);
		$this->assertSame(1, $summary['revoked']);
		$this->assertSame(['st-team'], $deletedShareIds);
		$this->assertSame(1, $summary['transferred']);
		$this->assertSame(['sec-b'], $summary['skipped']);
		$this->assertCount(1, $insertedDelegations);
		$this->assertTrue($insertedDelegations[0]->getIsPermanent());
		$this->assertSame('bob', $insertedDelegations[0]->getDelegatedTo());
		$this->assertSame([['sec-a', 'bob']], $reassigned);
		$this->assertSame([['sec-a', 'bob']], $partnerSharesReassigned);
		$this->assertSame([['sec-a', 'dave', 'bob']], $linkSharesReassigned);
		// The audit records how many of the leaver's links the successor now holds.
		$this->assertSame(1, $this->auditEvents[0]->getMetadata()['linkSharesTransferredCount']);
	}//end testOffboardRevokesAndTransfers()

	/**
	 * admin-auto-confirm-members §3.3: the reconcile names who confirmed a
	 * member when that was not the owner, so the dialog can show it.
	 *
	 * @return void
	 */
	public function testReconcileNamesTheConfirmers(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder(id: 'tf-ops'));
		$this->memberMapper->method('findByTeamFolder')->willReturn([]);
		$this->folderMapper->method('getSubtreeIds')->willReturn(['folder-1']);
		$this->secretMapper->method('findByOwner')->willReturn([]);

		$byOwner = new ShareTarget();
		$byOwner->setTargetUserId('bob');
		$byOwner->setCreatedBy('alice');
		$byHank = new ShareTarget();
		$byHank->setTargetUserId('kim');
		$byHank->setCreatedBy('hank');
		$this->bulkGrantMapper->method('findByTeamFolder')->willReturnMap([['tf-ops', [$byOwner, $byHank]]]);

		$result = $this->service->reconcile(teamFolderId: 'tf-ops', userId: 'alice');

		$this->assertEquals((object)['kim' => 'hank'], $result['confirmedBy']);
	}//end testReconcileNamesTheConfirmers()

	/**
	 * admin-member-overview-and-offboarding §1.1 and §1.2: offboarding deletes
	 * only the leaver's direct user rows, keeps the group row that covers them,
	 * reports that group, and runs the deletion AFTER the transfer.
	 *
	 * @return void
	 */
	public function testOffboardRemovesDirectRowsAndReportsCoveringGroups(): void {
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->shareTargetMapper->method('findByTargetUser')->willReturn([]);
		$this->mapper->method('findByOwner')->willReturn([]);

		$order = [];
		$direct = $this->buildMember(type: 'user', id: 'carol', tfId: 'tf-ops');
		$group = $this->buildMember(type: 'group', id: 'finance-team', tfId: 'tf-finance');
		$this->memberMapper->method('findUserMemberships')->with('carol')->willReturnCallback(
			static function () use (&$order, $direct): array {
				$order[] = 'findUserMemberships';
				return [$direct];
			}
		);
		$this->memberMapper->method('findGroupMemberships')->willReturnMap([['finance-team', [$group]]]);
		$carol = $this->createStub(IUser::class);
		$carol->method('getUID')->willReturn('carol');
		$this->userManager->method('get')->willReturn($carol);
		$this->groupManager->method('getUserGroupIds')->willReturn(['finance-team']);

		$deleted = [];
		$this->memberMapper->method('delete')->willReturnCallback(
			static function (TeamFolderMember $row) use (&$deleted) {
				$deleted[] = $row->getId();
				return $row;
			}
		);
		$this->mapper->expects($this->atLeastOnce())->method('findByOwner')->willReturnCallback(
			static function () use (&$order): array {
				$order[] = 'transfer';
				return [];
			}
		);

		$summary = $this->service->offboard(leavingUserId: 'carol', successorUserId: 'dave', adminId: 'admin');

		// Only the direct row goes; the group row covers colleagues and stays.
		$this->assertSame(['m-user-carol'], $deleted);
		$this->assertSame(1, $summary['membershipsRemoved']);
		$this->assertSame(
			[['teamFolderId' => 'tf-finance', 'groupId' => 'finance-team']],
			$summary['stillCoveredByGroups']
		);
		// The transfer runs before the rows are deleted (design D1).
		$this->assertSame('transfer', $order[0]);
	}//end testOffboardRemovesDirectRowsAndReportsCoveringGroups()

	/**
	 * A leaver who is a direct member of two team folders loses both rows,
	 * and the summary counts both.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-direct-membership-rows-are-removed
	 */
	public function testOffboardRemovesEveryDirectRowAndCountsThem(): void {
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->shareTargetMapper->method('findByTargetUser')->willReturn([]);
		$this->mapper->method('findByOwner')->willReturn([]);

		$finance = $this->buildMember(type: 'user', id: 'carol', tfId: 'tf-finance');
		$finance->setId('m-carol-finance');
		$ops = $this->buildMember(type: 'user', id: 'carol', tfId: 'tf-ops');
		$ops->setId('m-carol-ops');
		$this->memberMapper->method('findUserMemberships')->with('carol')->willReturn([$finance, $ops]);
		$carol = $this->createMock(type: IUser::class);
		$carol->method('getUID')->willReturn('carol');
		$this->userManager->method('get')->willReturn($carol);
		$this->groupManager->method('getUserGroupIds')->willReturn([]);

		$deleted = [];
		$this->memberMapper->method('delete')->willReturnCallback(
			static function (TeamFolderMember $row) use (&$deleted) {
				$deleted[] = $row->getId();
				return $row;
			}
		);

		$summary = $this->service->offboard(leavingUserId: 'carol', successorUserId: 'dave', adminId: 'admin');

		$this->assertSame(['m-carol-finance', 'm-carol-ops'], $deleted);
		$this->assertSame(2, $summary['membershipsRemoved']);
		$this->assertSame([], $summary['stillCoveredByGroups']);
	}//end testOffboardRemovesEveryDirectRowAndCountsThem()

	/**
	 * admin-member-overview-and-offboarding §1.3: the TEAM_FOLDER_OFFBOARDED
	 * event keeps the removed row count and the covering group ids through
	 * the audit whitelist, and carries no key material.
	 *
	 * @return void
	 */
	public function testOffboardAuditCarriesRemovedCountAndCoveringGroups(): void {
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->shareTargetMapper->method('findByTargetUser')->willReturn([]);
		$this->mapper->method('findByOwner')->willReturn([]);
		$this->memberMapper->method('findUserMemberships')->willReturn(
			[$this->buildMember(type: 'user', id: 'carol', tfId: 'tf-ops')]
		);
		$this->memberMapper->method('findGroupMemberships')->willReturn(
			[$this->buildMember(type: 'group', id: 'finance-team', tfId: 'tf-finance')]
		);
		$this->memberMapper->method('delete')->willReturnArgument(0);
		$this->userManager->method('get')->willReturn($this->createStub(IUser::class));
		$this->groupManager->method('getUserGroupIds')->willReturn(['finance-team']);

		$this->service->offboard(leavingUserId: 'carol', successorUserId: 'dave', adminId: 'admin');

		$this->assertCount(1, $this->auditEvents);
		$event = $this->auditEvents[0];
		$this->assertSame(AuditEventTypes::TEAM_FOLDER_OFFBOARDED, $event->getEventType());
		$metadata = $event->getMetadata();
		$this->assertSame(1, $metadata['membershipsRemovedCount']);
		$this->assertSame(['finance-team'], $metadata['coveringGroupIds']);

		// Every key the auditor sends survives the whitelist: none is dropped.
		$whitelist = AuditMetadataPolicy::WHITELIST[AuditEventTypes::TEAM_FOLDER_OFFBOARDED];
		$this->assertSame([], array_values(array_diff(array_keys($metadata), $whitelist)));
	}//end testOffboardAuditCarriesRemovedCountAndCoveringGroups()

	/**
	 * admin-member-overview-and-offboarding §1.4: a disabled account that a
	 * group row still covers, and that still has an active suite, is not a
	 * recipient and appears in no missing pair of the reconcile.
	 *
	 * @return void
	 */
	public function testReconcileSkipsDisabledAccount(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder(id: 'tf-finance'));
		$this->memberMapper->method('findByTeamFolder')->willReturn(
			[$this->buildMember(type: 'group', id: 'finance-team', tfId: 'tf-finance')]
		);
		$this->groupManager->method('get')->willReturn($this->buildGroup(userIds: ['bob', 'carol']));
		$this->folderMapper->method('getSubtreeIds')->willReturn(['folder-1']);
		$secret = new Secret();
		$secret->setId('sec-1');
		$secret->setName('Bank');
		$this->secretMapper->method('findByOwner')->willReturn([$secret]);
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')
			->willThrowException(new DoesNotExistException(''));

		$bob = $this->createStub(IUser::class);
		$bob->method('isEnabled')->willReturn(true);
		$carol = $this->createStub(IUser::class);
		$carol->method('isEnabled')->willReturn(false);
		$this->userManager->method('get')->willReturnCallback(
			static fn (string $uid) => ($uid === 'carol' ? $carol : $bob)
		);

		// Both still hold an active suite: offboarding does not revoke it.
		$suite = new EncryptionSuite();
		$suite->setCertificate('-----BEGIN CERTIFICATE-----');
		$this->suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$result = $this->service->reconcile(teamFolderId: 'tf-finance', userId: 'alice');

		$this->assertSame(['bob'], array_column($result['recipients'], 'userId'));
		$this->assertSame(['bob'], array_values(array_unique(array_column($result['missing'], 'userId'))));
	}//end testReconcileSkipsDisabledAccount()

	/**
	 * folder-permission-grades §5.1: setMemberGrade is owner-only,
	 * rejects invalid grades, and touches no secret rows (ciphertext).
	 *
	 * @return void
	 */
	public function testSetMemberGradeOwnerOnlyNoCiphertext(): void {
		$teamFolder = new \OCA\Keepiq\Db\TeamFolder();
		$teamFolder->setId('tf-1');
		$teamFolder->setFolderId('folder-1');
		$teamFolder->setOwnerId('alice');
		$this->mapper->method('findById')->willReturn($teamFolder);

		$member = new \OCA\Keepiq\Db\TeamFolderMember();
		$member->setId('mem-1');
		$member->setTeamFolderId('tf-1');
		$member->setMemberType('user');
		$member->setMemberId('bob');
		$this->memberMapper->method('findById')->willReturn($member);
		$this->memberMapper->method('update')->willReturnCallback(static fn ($row) => $row);
		// No ciphertext is touched: the secret mapper is never written.
		$this->secretMapper->expects($this->never())->method('update');

		// Non-owner rejected.
		try {
			$this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-1', change: new GradeChange(grade: 'write'), ownerId: 'mallory');
			$this->fail('Non-owner grade change must be rejected');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString('Not authorized', $exception->getMessage());
		}

		// Invalid grade rejected.
		try {
			$this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-1', change: new GradeChange(grade: 'admin'), ownerId: 'alice');
			$this->fail('Invalid grade must be rejected');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString('grade must be', $exception->getMessage());
		}

		$updated = $this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-1', change: new GradeChange(grade: 'write'), ownerId: 'alice');
		$this->assertSame('write', $updated->effectiveGrade());
	}//end testSetMemberGradeOwnerOnlyNoCiphertext()

	/**
	 * folder-permission-grades §5.1: resolveGrade returns the MAX grade
	 * along the folder ancestor chain and expands group memberships;
	 * the default (legacy) grade reads as `read`.
	 *
	 * @return void
	 */
	public function testResolveGradeMaxAlongAncestorsAndGroups(): void {
		$secret = new \OCA\Keepiq\Db\Secret();
		$secret->setId('sec-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');
		$secret->setFolderId('child');

		// child (team folder tf-child: bob read) -> parent (tf-parent: group g1 write).
		$childFolder = new \OCA\Keepiq\Db\Folder();
		$childFolder->setId('child');
		$childFolder->setParentId('parent');
		$parentFolder = new \OCA\Keepiq\Db\Folder();
		$parentFolder->setId('parent');
		$parentFolder->setParentId(null);
		$this->folderMapper->method('findById')->willReturnCallback(
			static fn (string $id) => $id === 'child' ? $childFolder : $parentFolder
		);

		$tfChild = new \OCA\Keepiq\Db\TeamFolder();
		$tfChild->setId('tf-child');
		$tfChild->setFolderId('child');
		$tfChild->setOwnerId('alice');
		$tfParent = new \OCA\Keepiq\Db\TeamFolder();
		$tfParent->setId('tf-parent');
		$tfParent->setFolderId('parent');
		$tfParent->setOwnerId('alice');
		$this->mapper->method('findByFolder')->willReturnCallback(
			static fn (string $folderId) => $folderId === 'child' ? $tfChild : $tfParent
		);

		$readMember = new \OCA\Keepiq\Db\TeamFolderMember();
		$readMember->setId('m-read');
		$readMember->setTeamFolderId('tf-child');
		$readMember->setMemberType('user');
		$readMember->setMemberId('bob');
		// Legacy row: grade never set — reads as `read`.
		$groupWrite = new \OCA\Keepiq\Db\TeamFolderMember();
		$groupWrite->setId('m-write');
		$groupWrite->setTeamFolderId('tf-parent');
		$groupWrite->setMemberType('group');
		$groupWrite->setMemberId('g1');
		$groupWrite->setGrade('write');
		$this->memberMapper->method('findByTeamFolder')->willReturnCallback(
			static fn (string $teamFolderId) => $teamFolderId === 'tf-child' ? [$readMember] : [$groupWrite]
		);
		$this->groupManager->method('isInGroup')->willReturnCallback(
			static fn (string $userId, string $groupId): bool => $userId === 'bob' && $groupId === 'g1'
		);

		// bob: read on the child, write via g1 on the parent -> MAX = write.
		$this->assertSame('write', $this->service->resolveGrade(secret: $secret, userId: 'bob'));
		// carol: no memberships anywhere -> null.
		$this->assertNull($this->service->resolveGrade(secret: $secret, userId: 'carol'));
	}//end testResolveGradeMaxAlongAncestorsAndGroups()

	/**
	 * Use-only is offered with the read grade only (sharing-use-only-and-
	 * expiring-shares task 2.2): refused with write, accepted with read,
	 * and promoting a use-only member to write lifts it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-sharing-use-only-and-expiring-shares/tasks.md#task-2.2
	 */
	public function testUseOnlyIsRefusedWithTheWriteGrade(): void {
		$teamFolder = new \OCA\Keepiq\Db\TeamFolder();
		$teamFolder->setId('tf-1');
		$teamFolder->setFolderId('folder-1');
		$teamFolder->setOwnerId('alice');
		$this->mapper->method('findById')->willReturn($teamFolder);

		$member = new \OCA\Keepiq\Db\TeamFolderMember();
		$member->setId('mem-1');
		$member->setTeamFolderId('tf-1');
		$member->setMemberType('user');
		$member->setMemberId('bob');
		$this->memberMapper->method('findById')->willReturn($member);
		$this->memberMapper->method('update')->willReturnCallback(static fn ($row) => $row);

		$end = new \DateTime('2099-01-01T00:00:00Z');
		try {
			$this->service->setMemberGrade(
				teamFolderId: 'tf-1',
				memberId: 'mem-1',
				change: new GradeChange(grade: 'write', restriction: new \OCA\Keepiq\Service\ShareRestriction(useOnly: true, expiresAt: $end)),
				ownerId: 'alice',
			);
			$this->fail('use-only with write must be refused');
		} catch (InvalidArgumentException $exception) {
			$this->assertStringContainsString('read grade only', $exception->getMessage());
		}

		$read = $this->service->setMemberGrade(
			teamFolderId: 'tf-1',
			memberId: 'mem-1',
			change: new GradeChange(grade: 'read', restriction: new \OCA\Keepiq\Service\ShareRestriction(useOnly: true, expiresAt: $end)),
			ownerId: 'alice',
		);
		$this->assertTrue($read->getUseOnly());
		$this->assertEquals($end, $read->getExpiresAt());

		$promoted = $this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-1', change: new GradeChange(grade: 'write'), ownerId: 'alice');
		$this->assertFalse($promoted->getUseOnly(), 'an editor sees the value, so use-only is lifted');
		$this->assertEquals($end, $promoted->getExpiresAt(), 'the end date stays');
	}//end testUseOnlyIsRefusedWithTheWriteGrade()

	/**
	 * A non-owner cannot set either option on a membership.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-sharing-use-only-and-expiring-shares/tasks.md#task-2.2
	 */
	public function testANonOwnerCannotRestrictAMembership(): void {
		$teamFolder = new \OCA\Keepiq\Db\TeamFolder();
		$teamFolder->setId('tf-1');
		$teamFolder->setFolderId('folder-1');
		$teamFolder->setOwnerId('alice');
		$this->mapper->method('findById')->willReturn($teamFolder);
		$this->memberMapper->expects($this->never())->method('update');

		$this->expectException(InvalidArgumentException::class);
		$this->service->setMemberGrade(
			teamFolderId: 'tf-1',
			memberId: 'mem-1',
			change: new GradeChange(grade: 'read', restriction: new \OCA\Keepiq\Service\ShareRestriction(useOnly: false, expiresAt: null)),
			ownerId: 'bob',
		);
	}//end testANonOwnerCannotRestrictAMembership()

	/**
	 * A team folder `tf-1` on `folder-1` owned by alice, with Olga as
	 * manager, Ed as editor, Vic as viewer and Mia as a second manager, plus
	 * any extra memberships given.
	 *
	 * @param array<string,TeamFolderMember> $extra Further memberships, keyed by member id
	 *
	 * @return array<string,TeamFolderMember>
	 */
	private function managedFolder(array $extra = []): array {
		$teamFolder = $this->buildTeamFolder();
		$this->mapper->method('findById')->willReturn($teamFolder);
		$this->mapper->method('findByFolder')->willReturn($teamFolder);
		$this->folderMapper->method('findById')->willReturn($this->buildFolder('folder-1'));

		$members = [];
		foreach (['olga' => 'manage', 'ed' => 'write', 'vic' => 'read', 'mia' => 'manage'] as $uid => $grade) {
			$member = new TeamFolderMember();
			$member->setId('mem-' . $uid);
			$member->setTeamFolderId('tf-1');
			$member->setMemberType('user');
			$member->setMemberId($uid);
			$member->setGrade($grade);
			$members[$uid] = $member;
		}

		$members += $extra;
		$this->memberMapper->method('findByTeamFolder')->willReturn(array_values($members));
		$this->memberMapper->method('findById')->willReturnCallback(
			static fn (string $id) => $members[substr($id, 4)] ?? throw new DoesNotExistException('')
		);
		$this->memberMapper->method('update')->willReturnCallback(static fn ($row) => $row);
		return $members;
	}//end managedFolder()

	/**
	 * The grade model: manage is a grade, ranked above write above read.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-sharing-team-folder-manager-role/tasks.md#task-1.1
	 */
	public function testManageRanksAboveWriteAboveRead(): void {
		$member = new TeamFolderMember();
		$member->setGrade('manage');
		$this->assertSame('manage', $member->effectiveGrade());
		$member->setGrade('admin');
		$this->assertSame('read', $member->effectiveGrade());
		$this->assertSame(['read', 'write', 'manage'], TeamFolderMember::GRADES);
		$this->assertSame(['write', 'manage'], TeamFolderMember::WRITE_GRADES);

		$this->managedFolder();
		$secret = new Secret();
		$secret->setFolderId('folder-1');
		$this->assertSame('manage', $this->service->resolveGrade(secret: $secret, userId: 'olga'));
		$this->assertSame('write', $this->service->resolveGrade(secret: $secret, userId: 'ed'));
	}//end testManageRanksAboveWriteAboveRead()

	/**
	 * A manager changes viewers and editors; an editor or viewer cannot;
	 * only the owner makes or changes a manager.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-sharing-team-folder-manager-role/tasks.md#task-2.2
	 */
	public function testAManagerChangesGradesBelowManagerOnly(): void {
		$members = $this->managedFolder();

		$promoted = $this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-vic', change: new GradeChange(grade: 'write'), ownerId: 'olga');
		$this->assertSame('write', $promoted->effectiveGrade());
		$members['vic']->setGrade('read');

		foreach ([['olga', 'mem-vic', 'manage'], ['olga', 'mem-mia', 'read'], ['ed', 'mem-vic', 'write'], ['vic', 'mem-ed', 'read']] as [$caller, $target, $grade]) {
			try {
				$this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: $target, change: new GradeChange(grade: $grade), ownerId: $caller);
				$this->fail($caller . ' must not set ' . $target . ' to ' . $grade);
			} catch (InvalidArgumentException $refusal) {
				// Refused, as it should be. A manager reaching for what only the
				// owner governs is refused as such (owner_only), so the browser
				// can show it as a refusal and not as a bad request (#790).
				if ($caller === 'olga') {
					$this->assertInstanceOf(\OCA\Keepiq\Exception\OwnerOnlyException::class, $refusal, $target . ' ' . $grade);
				}
			}
		}

		$this->assertSame('read', $members['vic']->effectiveGrade());
		$this->assertSame('manage', $members['mia']->effectiveGrade());

		$made = $this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-vic', change: new GradeChange(grade: 'manage'), ownerId: 'alice');
		$this->assertSame('manage', $made->effectiveGrade());
	}//end testAManagerChangesGradesBelowManagerOnly()

	/**
	 * A viewer or an editor who tries to change another member's grade is
	 * refused as forbidden (manager_only), not as a bad request, and the
	 * grade stays as it was.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#scenario-non-owner-cannot-change-a-grade
	 */
	public function testAViewerOrEditorChangingAGradeIsRefusedAsForbidden(): void {
		$members = $this->managedFolder();

		foreach ([['ed', 'mem-vic', 'write'], ['vic', 'mem-ed', 'read'], ['vic', 'mem-vic', 'write']] as [$caller, $target, $grade]) {
			try {
				$this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: $target, change: new GradeChange(grade: $grade), ownerId: $caller);
				$this->fail($caller . ' must not set ' . $target . ' to ' . $grade);
			} catch (InvalidArgumentException $refusal) {
				$this->assertInstanceOf(\OCA\Keepiq\Exception\ManagerOnlyException::class, $refusal, $caller . ' -> ' . $target);
				$this->assertSame('manager_only', \OCA\Keepiq\Exception\ManagerOnlyException::CODE);
			}
		}

		$this->assertSame('read', $members['vic']->effectiveGrade());
		$this->assertSame('write', $members['ed']->effectiveGrade());
	}//end testAViewerOrEditorChangingAGradeIsRefusedAsForbidden()

	/**
	 * A manager removes a viewer and may leave, but cannot remove another
	 * manager or stop sharing the folder.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-sharing-team-folder-manager-role/tasks.md#task-2.2
	 */
	public function testAManagerRemovesViewersAndMayLeave(): void {
		$this->managedFolder();
		$deleted = [];
		$this->memberMapper->method('delete')->willReturnCallback(
			static function ($row) use (&$deleted) {
				$deleted[] = $row->getMemberId();
				return $row;
			}
		);
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')->willReturn([]);

		$this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'mem-vic', userId: 'olga');
		$this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'mem-olga', userId: 'olga');
		$this->assertSame(['vic', 'olga'], $deleted);

		try {
			$this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'mem-mia', userId: 'olga');
			$this->fail('a manager must not remove another manager');
		} catch (InvalidArgumentException) {
			// Refused.
		}

		try {
			$this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'mem-vic', userId: 'ed');
			$this->fail('an editor must not remove members');
		} catch (InvalidArgumentException) {
			// Refused.
		}

		try {
			$this->service->unshareFolder(teamFolderId: 'tf-1', userId: 'olga');
			$this->fail('a manager must not stop sharing the folder');
		} catch (InvalidArgumentException) {
			// Refused.
		}

		$this->assertSame(['vic', 'olga'], $deleted);
	}//end testAManagerRemovesViewersAndMayLeave()

	/**
	 * folder-permission-grades 'A manager leaves': removing her own membership
	 * deletes the membership and revokes her derived copies, as for any member.
	 *
	 * @return void
	 */
	public function testAManagerLeavingRevokesHerDerivedCopies(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->folderMapper->method('findById')->willReturn($this->buildFolder('folder-1'));
		$olga = new TeamFolderMember();
		$olga->setId('mem-olga');
		$olga->setTeamFolderId('tf-1');
		$olga->setMemberType('user');
		$olga->setMemberId('olga');
		$olga->setGrade('manage');
		$this->memberMapper->method('findById')->willReturn($olga);

		$left = false;
		$this->memberMapper->method('findByTeamFolder')->willReturnCallback(
			static function () use (&$left, $olga): array {
				return $left === true ? [] : [$olga];
			}
		);
		$this->memberMapper->method('delete')->willReturnCallback(
			static function ($row) use (&$left) {
				$left = true;
				return $row;
			}
		);

		$copy = new ShareTarget();
		$copy->setId('st-olga');
		$copy->setSecretId('olga-copy-1');
		$this->bulkGrantMapper->method('findByTeamFolderAndTargetUser')->willReturnCallback(
			static fn (string $teamFolderId, string $targetUserId) => $targetUserId === 'olga' ? [$copy] : []
		);
		$this->secretMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$deleted = [];
		$this->shareTargetMapper->method('delete')->willReturnCallback(
			static function (ShareTarget $row) use (&$deleted) {
				$deleted[] = $row->getId();
				return $row;
			}
		);

		$revoked = $this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'mem-olga', userId: 'olga');

		$this->assertTrue($left, 'her membership is removed');
		$this->assertSame(1, $revoked);
		$this->assertSame(['st-olga'], $deleted);
	}//end testAManagerLeavingRevokesHerDerivedCopies()

	/**
	 * A manager's reconcile names the manager's own copy of each folder
	 * secret, or none when the manager holds no copy; an editor gets no
	 * reconcile at all.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-sharing-team-folder-manager-role/tasks.md#task-2.3
	 */
	public function testAManagerReconcilesFromItsOwnCopies(): void {
		$this->managerHoldsACopyOfTheFirstSecret();

		$secrets = $this->serviceWithShareTargets()->reconcile(teamFolderId: 'tf-1', userId: 'olga')['secrets'];
		$this->assertSame('olga-copy-1', $secrets[0]['copyId']);
		$this->assertNull($secrets[1]['copyId'], 'a secret the manager holds no copy of is reported, not faked');

		$this->expectException(InvalidArgumentException::class);
		$this->service->reconcile(teamFolderId: 'tf-1', userId: 'ed');
	}//end testAManagerReconcilesFromItsOwnCopies()

	/**
	 * folder-permission-grades 'A missing copy is reported, not faked': the
	 * manager's reconcile names no copy for a secret they hold none of, and
	 * the owner's reconcile lists that pair as missing.
	 *
	 * @return void
	 */
	public function testAMissingManagerCopyIsReportedToTheOwnerAsMissing(): void {
		$this->managerHoldsACopyOfTheFirstSecret();
		$this->suiteMapper->method('findActiveByOwner')->willReturn(new EncryptionSuite());

		$owner = $this->serviceWithShareTargets()->reconcile(teamFolderId: 'tf-1', userId: 'alice');
		$pairs = array_map(
			static fn (array $pair): string => $pair['userId'] . '/' . ($pair['sourceSecretId'] ?? $pair['secretId'] ?? ''),
			$owner['missing']
		);

		$this->assertContains('olga/sec-2', $pairs);
		$this->assertNotContains('olga/sec-1', $pairs);
	}//end testAMissingManagerCopyIsReportedToTheOwnerAsMissing()

	/**
	 * While the quarantine scan is pending, a manager's share row that the
	 * scan quarantines on the spot, or cannot judge, names no copy: the
	 * manager's browser never decrypts that secret for the other members.
	 *
	 * @param string $verdict The scan's verdict on the row
	 *
	 * @return void
	 */
	#[DataProvider('heldBackVerdicts')]
	public function testAManagersHeldBackRowNamesNoCopy(string $verdict): void {
		$this->managerHoldsACopyOfTheFirstSecret();
		$scanner = $this->createStub(ShareQuarantineScanner::class);
		$scanner->method('heldBack')->willReturn($verdict);

		$secrets = $this->serviceWithShareTargets(scanner: $scanner)->reconcile(teamFolderId: 'tf-1', userId: 'olga')['secrets'];
		$this->assertNull($secrets[0]['copyId']);
	}//end testAManagersHeldBackRowNamesNoCopy()

	/**
	 * The pending scan's verdicts that hold a row back.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function heldBackVerdicts(): array {
		return [
			'quarantined on the spot' => [ShareQuarantineScanner::HELD_QUARANTINED],
			'cannot be judged' => [ShareQuarantineScanner::HELD_UNJUDGED],
		];
	}//end heldBackVerdicts()

	/**
	 * A managed folder of two secrets, of which the manager olga holds her
	 * own copy of the first.
	 *
	 * @return void
	 */
	private function managerHoldsACopyOfTheFirstSecret(): void {
		$this->managedFolder();
		$this->folderMapper->method('getSubtreeIds')->willReturn(['folder-1']);
		$one = new Secret();
		$one->setId('sec-1');
		$one->setName('Wiki');
		$two = new Secret();
		$two->setId('sec-2');
		$two->setName('Mail');
		$this->secretMapper->method('findByOwner')->willReturn([$one, $two]);
		$copy = new Secret();
		$copy->setId('olga-copy-1');
		$copy->setOwnerType('user');
		$copy->setOwnerId('olga');
		$this->secretMapper->method('findById')->willReturnCallback(
			static function (string $id) use ($copy): Secret {
				if ($id === 'olga-copy-1') {
					return $copy;
				}

				throw new DoesNotExistException('');
			}
		);
		$this->shareTargetMapper->method('findBySourceSecretAndTargetUser')->willReturnCallback(
			static function (string $sourceSecretId, string $targetUserId) {
				if ($sourceSecretId === 'sec-1' && $targetUserId === 'olga') {
					$row = new ShareTarget();
					$row->setId('row-1');
					$row->setTargetUserId('olga');
					$row->setSecretId('olga-copy-1');
					return $row;
				}

				throw new DoesNotExistException('');
			}
		);
		$this->userManager->method('userExists')->willReturn(true);
	}//end managerHoldsACopyOfTheFirstSecret()

	/**
	 * managedFolder() with Olga's own membership ending tomorrow, Mia's in a
	 * month, a use-only group membership `ops` (Olga and Vic) ending in a
	 * week, and a read membership `crew` (Mia and Bob) ending in a week.
	 * Memberships are found by type and id. Groups that are not members yet:
	 * `night-shift` (Olga, Bob), `leads` (Mia, Bob), `rota` (Bob; Olga is
	 * its subadmin), `audit` (Bob; Mia is its subadmin) and `support` (Bob,
	 * Vic; no manager in it or over it).
	 *
	 * @return array<string,TeamFolderMember>
	 */
	private function managedFolderWithRestrictions(): array {
		$ops = new TeamFolderMember();
		$ops->setId('mem-ops');
		$ops->setTeamFolderId('tf-1');
		$ops->setMemberType('group');
		$ops->setMemberId('ops');
		$ops->setGrade('read');
		$ops->setUseOnly(true);
		$ops->setExpiresAt(new DateTime('+1 week'));

		$crew = new TeamFolderMember();
		$crew->setId('mem-crew');
		$crew->setTeamFolderId('tf-1');
		$crew->setMemberType('group');
		$crew->setMemberId('crew');
		$crew->setGrade('read');
		$crew->setExpiresAt(new DateTime('+1 week'));

		$members = $this->managedFolder(extra: ['ops' => $ops, 'crew' => $crew]);
		$members['olga']->setExpiresAt(new DateTime('+1 day'));
		$members['mia']->setExpiresAt(new DateTime('+1 month'));

		$this->memberMapper->method('findMembership')->willReturnCallback(
			static function (string $teamFolderId, string $memberType, string $memberId) use ($members): TeamFolderMember {
				foreach ($members as $member) {
					if ($member->getMemberType() === $memberType && $member->getMemberId() === $memberId) {
						return $member;
					}
				}

				throw new DoesNotExistException('');
			}
		);
		$groups = [
			'ops' => ['olga', 'vic'],
			'night-shift' => ['olga', 'bob'],
			'leads' => ['mia', 'bob'],
			'crew' => ['mia', 'bob'],
			'rota' => ['bob'],
			'audit' => ['bob'],
			'support' => ['bob', 'vic'],
		];
		$subAdmins = ['rota' => ['olga'], 'audit' => ['mia']];
		$this->groupManager->method('get')->willReturnCallback(
			fn (string $groupId) => isset($groups[$groupId]) === true
				? $this->buildGroup(userIds: $groups[$groupId], groupId: $groupId)
				: null
		);
		$this->groupManager->method('isInGroup')->willReturnCallback(
			static fn (string $userId, string $groupId): bool => in_array($userId, $groups[$groupId] ?? [], true)
		);
		$this->subAdmin->method('getGroupsSubAdmins')->willReturnCallback(
			fn (IGroup $group): array => array_map(
				function (string $uid): IUser {
					$user = $this->createMock(IUser::class);
					$user->method('getUID')->willReturn($uid);
					return $user;
				},
				$subAdmins[$group->getGID()] ?? []
			)
		);
		$this->userManager->method('get')->willReturn($this->createStub(IUser::class));

		return $members;
	}//end managedFolderWithRestrictions()

	/**
	 * A manager whose membership ends tomorrow cannot re-add themselves
	 * without an end date (GHSA-xmrr-247r-hh35): the owner governs a member's
	 * own access, and the end date stays.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerCannotLiftTheirOwnEndDate(): void {
		$members = $this->managedFolderWithRestrictions();
		$ends = $members['olga']->getExpiresAt();
		$this->memberMapper->expects($this->never())->method('update');

		$this->expectException(\OCA\Keepiq\Exception\OwnerOnlyException::class);
		try {
			$this->service->addMember(
				teamFolderId: 'tf-1',
				member: new MemberRef(type: 'user', id: 'olga'),
				userId: 'olga',
				restriction: new \OCA\Keepiq\Service\ShareRestriction(useOnly: false, expiresAt: null),
			);
		} finally {
			$this->assertEquals($ends, $members['olga']->getExpiresAt());
		}
	}//end testAManagerCannotLiftTheirOwnEndDate()

	/**
	 * A manager cannot add a membership that covers themselves either, so a
	 * fresh row without an end date cannot outlive the one the owner set.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerCannotAddAMembershipThatCoversThemselves(): void {
		$this->managedFolderWithRestrictions();
		$this->memberMapper->expects($this->never())->method('insert');

		foreach (['user' => 'olga', 'group' => 'night-shift'] as $type => $id) {
			try {
				$this->service->addMember(teamFolderId: 'tf-1', member: new MemberRef(type: $type, id: $id), userId: 'olga');
				$this->fail('olga must not add the ' . $type . ' ' . $id . ' that covers her');
			} catch (\OCA\Keepiq\Exception\OwnerOnlyException) {
				$this->addToAssertionCount(1);
			}
		}
	}//end testAManagerCannotAddAMembershipThatCoversThemselves()

	/**
	 * A manager cannot change another manager's restriction through
	 * addMember, for example to end a co-manager's access.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerCannotRestrictAnotherManagerThroughAddMember(): void {
		$members = $this->managedFolderWithRestrictions();
		$ends = $members['mia']->getExpiresAt();
		$this->memberMapper->expects($this->never())->method('update');

		try {
			$this->service->addMember(
				teamFolderId: 'tf-1',
				member: new MemberRef(type: 'user', id: 'mia'),
				userId: 'olga',
				restriction: new \OCA\Keepiq\Service\ShareRestriction(useOnly: false, expiresAt: new DateTime('+1 hour')),
			);
			$this->fail('olga must not restrict mia');
		} catch (\OCA\Keepiq\Exception\OwnerOnlyException) {
			$this->assertEquals($ends, $members['mia']->getExpiresAt());
		}
	}//end testAManagerCannotRestrictAnotherManagerThroughAddMember()

	/**
	 * A manager cannot lift the use-only flag or end date of a group
	 * membership that covers them, through either path; the owner can.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerCannotChangeAGroupMembershipThatCoversThem(): void {
		$members = $this->managedFolderWithRestrictions();
		$ends = $members['ops']->getExpiresAt();
		$lifted = new \OCA\Keepiq\Service\ShareRestriction(useOnly: false, expiresAt: null);

		foreach ([
			'setMemberGrade' => fn () => $this->service->setMemberGrade(
				teamFolderId: 'tf-1',
				memberId: 'mem-ops',
				change: new GradeChange(grade: 'read', restriction: $lifted),
				ownerId: 'olga'
			),
			'addMember' => fn () => $this->service->addMember(
				teamFolderId: 'tf-1',
				member: new MemberRef(type: 'group', id: 'ops'),
				userId: 'olga',
				restriction: $lifted
			),
		] as $path => $change) {
			try {
				$change();
				$this->fail('olga must not lift the ops restriction through ' . $path);
			} catch (\OCA\Keepiq\Exception\OwnerOnlyException) {
				$this->assertTrue($members['ops']->getUseOnly(), $path);
				$this->assertEquals($ends, $members['ops']->getExpiresAt(), $path);
			}
		}

		$owner = $this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-ops', change: new GradeChange(grade: 'read', restriction: $lifted), ownerId: 'alice');
		$this->assertFalse($owner->getUseOnly());
		$this->assertNull($owner->getExpiresAt());
	}//end testAManagerCannotChangeAGroupMembershipThatCoversThem()

	/**
	 * A manager still restricts a viewer, through addMember as through
	 * setMemberGrade.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-managers-keep-the-membership-current
	 */
	public function testAManagerStillRestrictsAViewer(): void {
		$members = $this->managedFolderWithRestrictions();
		$this->folderMapper->method('getSubtreeIds')->willReturn([]);
		$end = new DateTime('+3 days');

		$this->service->addMember(
			teamFolderId: 'tf-1',
			member: new MemberRef(type: 'user', id: 'vic'),
			userId: 'olga',
			restriction: new \OCA\Keepiq\Service\ShareRestriction(useOnly: true, expiresAt: $end),
		);

		$this->assertTrue($members['vic']->getUseOnly());
		$this->assertEquals($end, $members['vic']->getExpiresAt());
	}//end testAManagerStillRestrictsAViewer()

	/**
	 * A manager cannot lift a co-manager's end date through a group the
	 * co-manager is in and the caller is not (review of GHSA-xmrr-247r-hh35):
	 * grants are unioned, so neither a new group nor a lifted existing one
	 * may cover another manager. The owner still can.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerCannotLiftACoManagersEndDateThroughAGroup(): void {
		$members = $this->managedFolderWithRestrictions();
		$ends = $members['crew']->getExpiresAt();
		$lifted = new \OCA\Keepiq\Service\ShareRestriction(useOnly: false, expiresAt: null);
		$this->memberMapper->expects($this->never())->method('insert');

		foreach ([
			'setMemberGrade on crew' => fn () => $this->service->setMemberGrade(
				teamFolderId: 'tf-1',
				memberId: 'mem-crew',
				change: new GradeChange(grade: 'read', restriction: $lifted),
				ownerId: 'olga'
			),
			'addMember of crew' => fn () => $this->service->addMember(
				teamFolderId: 'tf-1',
				member: new MemberRef(type: 'group', id: 'crew'),
				userId: 'olga',
				restriction: $lifted
			),
			'addMember of leads' => fn () => $this->service->addMember(
				teamFolderId: 'tf-1',
				member: new MemberRef(type: 'group', id: 'leads'),
				userId: 'olga'
			),
		] as $path => $change) {
			try {
				$change();
				$this->fail('olga must not cover mia through ' . $path);
			} catch (\OCA\Keepiq\Exception\OwnerOnlyException) {
				$this->assertEquals($ends, $members['crew']->getExpiresAt(), $path);
			}
		}

		$owner = $this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-crew', change: new GradeChange(grade: 'read', restriction: $lifted), ownerId: 'alice');
		$this->assertNull($owner->getExpiresAt());
	}//end testAManagerCannotLiftACoManagersEndDateThroughAGroup()

	/**
	 * A manager cannot add a group that they, or a co-manager, are a subadmin
	 * of: a subadmin can join the group afterwards and be covered by a
	 * membership the owner never set.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerCannotAddAGroupAManagerMayJoin(): void {
		$this->managedFolderWithRestrictions();
		$this->memberMapper->expects($this->never())->method('insert');

		foreach (['rota' => 'olga is its subadmin', 'audit' => 'mia is its subadmin'] as $groupId => $why) {
			try {
				$this->service->addMember(teamFolderId: 'tf-1', member: new MemberRef(type: 'group', id: $groupId), userId: 'olga');
				$this->fail('olga must not add ' . $groupId . ': ' . $why);
			} catch (\OCA\Keepiq\Exception\OwnerOnlyException) {
				$this->addToAssertionCount(1);
			}
		}
	}//end testAManagerCannotAddAGroupAManagerMayJoin()

	/**
	 * A manager still adds a group no manager is in or over.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-managers-keep-the-membership-current
	 */
	public function testAManagerStillAddsAGroupWithoutAManager(): void {
		$this->managedFolderWithRestrictions();
		$this->folderMapper->method('getSubtreeIds')->willReturn([]);
		$this->memberMapper->expects($this->once())->method('insert')->willReturnCallback(static fn ($row) => $row);

		$payload = $this->service->addMember(teamFolderId: 'tf-1', member: new MemberRef(type: 'group', id: 'support'), userId: 'olga');

		$this->assertSame('support', $payload['member']->getMemberId());
	}//end testAManagerStillAddsAGroupWithoutAManager()

	/**
	 * A manager whose end date has passed no longer manages, also before
	 * ExpireSharesJob removes the row.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerPastTheirEndDateNoLongerManages(): void {
		$members = $this->managedFolderWithRestrictions();
		$members['olga']->setExpiresAt(new DateTime('-1 minute'));
		$this->memberMapper->expects($this->never())->method('update');

		$this->expectException(\OCA\Keepiq\Exception\ManagerOnlyException::class);
		$this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-vic', change: new GradeChange(grade: 'write'), ownerId: 'olga');
	}//end testAManagerPastTheirEndDateNoLongerManages()

	/**
	 * A restriction changed by adding a member again is audited with the
	 * grade, use-only flag and end date after the change.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-grade-changes-and-non-owner-writes-are-audited
	 */
	public function testARestrictionChangedByAReAddIsAudited(): void {
		$members = $this->managedFolderWithRestrictions();
		$this->folderMapper->method('getSubtreeIds')->willReturn([]);
		$events = [];
		$dispatcher = $this->createStub(\OCP\EventDispatcher\IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function ($event) use (&$events): void {
				$events[] = $event;
			}
		);
		$end = new DateTime('+3 days');

		$this->serviceWithShareTargets(audit: new TeamFolderAuditor(eventDispatcher: $dispatcher))->addMember(
			teamFolderId: 'tf-1',
			member: new MemberRef(type: 'user', id: 'vic'),
			userId: 'olga',
			restriction: new \OCA\Keepiq\Service\ShareRestriction(useOnly: true, expiresAt: $end),
		);

		$this->assertCount(1, $events);
		$this->assertSame('olga', $events[0]->getActorId());
		$metadata = $events[0]->getMetadata();
		$this->assertSame('vic', $metadata['memberId']);
		$this->assertSame('read', $metadata['grade']);
		$this->assertTrue($metadata['useOnly']);
		$this->assertSame($end->format('c'), $metadata['expiresAt']);
		$this->assertTrue($members['vic']->getUseOnly());
	}//end testARestrictionChangedByAReAddIsAudited()

	/**
	 * A manager's folder listing names the rows only the owner may change:
	 * the managers' own rows and the groups that cover a manager. The owner's
	 * listing names none.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagersListingNamesTheOwnerOnlyRows(): void {
		$members = $this->managedFolderWithRestrictions();
		$this->memberMapper->method('findUserMemberships')->willReturn([$members['olga']]);
		$this->mapper->method('findByOwner')->willReturnCallback(
			fn (string $ownerId) => $ownerId === 'alice' ? [$this->buildTeamFolder()] : []
		);

		$listing = $this->service->listForUser(userId: 'olga');
		$this->assertSame(['mem-olga', 'mem-mia', 'mem-ops', 'mem-crew'], $listing['memberOf'][0]['ownerOnlyMemberIds']);

		$owner = $this->service->listForUser(userId: 'alice');
		$this->assertArrayNotHasKey('ownerOnlyMemberIds', $owner['owned'][0]);
	}//end testAManagersListingNamesTheOwnerOnlyRows()

	/**
	 * Three nested team folders owned by alice: tf-0 on folder-0 with Pat as
	 * manager; tf-1 on folder-1 (under folder-0) with Olga as manager, the
	 * group `admins` (Gina and alice) as manager, Eve as a manager whose end
	 * date passed yesterday and Vic as viewer; tf-2 on folder-2 (under
	 * folder-1) with Mia as manager ending tomorrow. Groups that are not
	 * members: `pats` (Pat, Bob), `ginas` (Gina, Bob), `evers` (Eve, Bob),
	 * `mias` (Mia, Bob), `board` (alice, Bob) and `support` (Bob, Vic).
	 *
	 * @return array<string,TeamFolderMember> Every membership, keyed by member id
	 */
	private function nestedFolders(): array {
		$parents = ['folder-0' => null, 'folder-1' => 'folder-0', 'folder-2' => 'folder-1'];
		$subtrees = [
			'folder-0' => ['folder-0', 'folder-1', 'folder-2'],
			'folder-1' => ['folder-1', 'folder-2'],
			'folder-2' => ['folder-2'],
		];
		$teamFolders = [];
		foreach (['tf-0' => 'folder-0', 'tf-1' => 'folder-1', 'tf-2' => 'folder-2'] as $id => $folderId) {
			$teamFolders[$id] = $this->buildTeamFolder(id: $id, folderId: $folderId);
		}

		$rows = [
			'pat' => ['tf-0', 'user', 'manage', null],
			'olga' => ['tf-1', 'user', 'manage', null],
			'admins' => ['tf-1', 'group', 'manage', null],
			'eve' => ['tf-1', 'user', 'manage', new DateTime('-1 day')],
			'vic' => ['tf-1', 'user', 'read', null],
			'mia' => ['tf-2', 'user', 'manage', new DateTime('+1 day')],
		];
		$members = [];
		foreach ($rows as $memberId => [$teamFolderId, $type, $grade, $expiresAt]) {
			$member = new TeamFolderMember();
			$member->setId('mem-' . $memberId);
			$member->setTeamFolderId($teamFolderId);
			$member->setMemberType($type);
			$member->setMemberId($memberId);
			$member->setGrade($grade);
			$member->setExpiresAt($expiresAt);
			$members[$memberId] = $member;
		}

		$groups = [
			'admins' => ['gina', 'alice'],
			'pats' => ['pat', 'bob'],
			'ginas' => ['gina', 'bob'],
			'evers' => ['eve', 'bob'],
			'mias' => ['mia', 'bob'],
			'board' => ['alice', 'bob'],
			'support' => ['bob', 'vic'],
		];

		$this->mapper->method('findById')->willReturnCallback(
			static fn (string $id) => $teamFolders[$id] ?? throw new DoesNotExistException('')
		);
		$this->mapper->method('findByFolder')->willReturnCallback(
			static function (string $folderId) use ($teamFolders): TeamFolder {
				foreach ($teamFolders as $teamFolder) {
					if ($teamFolder->getFolderId() === $folderId) {
						return $teamFolder;
					}
				}

				throw new DoesNotExistException('');
			}
		);
		$this->folderMapper->method('findById')->willReturnCallback(
			fn (string $id) => array_key_exists($id, $parents) === true
				? $this->buildFolder(id: $id, parentId: $parents[$id])
				: throw new DoesNotExistException('')
		);
		$this->folderMapper->method('getSubtreeIds')->willReturnCallback(
			static fn (string $folderId): array => $subtrees[$folderId] ?? [$folderId]
		);
		$this->memberMapper->method('findByTeamFolder')->willReturnCallback(
			static fn (string $teamFolderId): array => array_values(
				array_filter($members, static fn (TeamFolderMember $m): bool => $m->getTeamFolderId() === $teamFolderId)
			)
		);
		$this->memberMapper->method('findById')->willReturnCallback(
			static fn (string $id) => $members[substr($id, 4)] ?? throw new DoesNotExistException('')
		);
		$this->memberMapper->method('findMembership')->willReturnCallback(
			static function (string $teamFolderId, string $memberType, string $memberId) use ($members): TeamFolderMember {
				foreach ($members as $member) {
					if ($member->getTeamFolderId() === $teamFolderId
						&& $member->getMemberType() === $memberType
						&& $member->getMemberId() === $memberId
					) {
						return $member;
					}
				}

				throw new DoesNotExistException('');
			}
		);
		$this->memberMapper->method('insert')->willReturnCallback(static fn ($row) => $row);
		$this->groupManager->method('get')->willReturnCallback(
			fn (string $groupId) => isset($groups[$groupId]) === true
				? $this->buildGroup(userIds: $groups[$groupId], groupId: $groupId)
				: null
		);
		$this->groupManager->method('isInGroup')->willReturnCallback(
			static fn (string $userId, string $groupId): bool => in_array($userId, $groups[$groupId] ?? [], true)
		);
		$this->userManager->method('get')->willReturn($this->createStub(IUser::class));

		return $members;
	}//end nestedFolders()

	/**
	 * Olga adds a member to tf-1 and is refused as owner-only.
	 *
	 * @param string $memberType The member type
	 * @param string $memberId The user or group id
	 * @param string $why What the case shows
	 *
	 * @return void
	 */
	private function assertOlgaMayNotAdd(string $memberType, string $memberId, string $why): void {
		try {
			$this->service->addMember(teamFolderId: 'tf-1', member: new MemberRef(type: $memberType, id: $memberId), userId: 'olga');
			$this->fail('olga must not add the ' . $memberType . ' ' . $memberId . ': ' . $why);
		} catch (\OCA\Keepiq\Exception\OwnerOnlyException) {
			$this->addToAssertionCount(1);
		}
	}//end assertOlgaMayNotAdd()

	/**
	 * A manager of a parent team folder cannot cover a manager of a team
	 * folder nested under it: a row on the parent covers the nested folder too
	 * (review round 2 of GHSA-xmrr-247r-hh35).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerOfTheParentCannotCoverAManagerOfANestedTeamFolder(): void {
		$this->nestedFolders();

		$this->assertOlgaMayNotAdd(memberType: 'user', memberId: 'mia', why: 'she manages the nested tf-2');
		$this->assertOlgaMayNotAdd(memberType: 'group', memberId: 'mias', why: 'it covers the nested manager');
	}//end testAManagerOfTheParentCannotCoverAManagerOfANestedTeamFolder()

	/**
	 * A manager through an ancestor team folder counts as a manager.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerOfAnAncestorTeamFolderCounts(): void {
		$this->nestedFolders();

		$this->assertOlgaMayNotAdd(memberType: 'user', memberId: 'pat', why: 'he manages the ancestor tf-0');
		$this->assertOlgaMayNotAdd(memberType: 'group', memberId: 'pats', why: 'it covers the ancestor manager');
	}//end testAManagerOfAnAncestorTeamFolderCounts()

	/**
	 * A member of a `manage` group row counts as a manager, whether the new
	 * row is that user's own or a group they are in. A different case of the
	 * same user id is the same user.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAMemberOfAManageGroupCounts(): void {
		$this->nestedFolders();

		$this->assertOlgaMayNotAdd(memberType: 'user', memberId: 'gina', why: 'she manages through admins');
		$this->assertOlgaMayNotAdd(memberType: 'group', memberId: 'ginas', why: 'it covers a manager through admins');
		$this->assertOlgaMayNotAdd(memberType: 'user', memberId: 'MIA', why: 'user ids ignore case');
	}//end testAMemberOfAManageGroupCounts()

	/**
	 * A manager whose end date has passed is still the owner's to cover again:
	 * the owner set that end date.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerPastTheirEndDateIsStillTheOwnersToCover(): void {
		$this->nestedFolders();

		$this->assertOlgaMayNotAdd(memberType: 'user', memberId: 'eve', why: 'her end date is the owner\'s');
		$this->assertOlgaMayNotAdd(memberType: 'group', memberId: 'evers', why: 'it covers an ended manager');
	}//end testAManagerPastTheirEndDateIsStillTheOwnersToCover()

	/**
	 * The owner is not a manager: a manager still adds a group the owner is
	 * in, also when the owner is in a `manage` group, and a group with no
	 * manager in it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-managers-keep-the-membership-current
	 */
	public function testAManagerStillAddsAGroupTheOwnerIsIn(): void {
		$this->nestedFolders();

		foreach (['board', 'support'] as $groupId) {
			$payload = $this->service->addMember(teamFolderId: 'tf-1', member: new MemberRef(type: 'group', id: $groupId), userId: 'olga');
			$this->assertSame($groupId, $payload['member']->getMemberId());
		}
	}//end testAManagerStillAddsAGroupTheOwnerIsIn()

	/**
	 * A manager does not approve their own join, in any case of their id; the
	 * owner does.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-only-the-owner-governs-managers-and-the-folder-itself
	 */
	public function testAManagerDoesNotApproveTheirOwnJoin(): void {
		$this->managedFolderWithRestrictions();
		$this->folderMapper->method('getSubtreeIds')->willReturn([]);

		foreach (['olga', 'Olga'] as $newMemberId) {
			try {
				$this->service->approveJoin(teamFolderId: 'tf-1', newMemberId: $newMemberId, userId: 'olga');
				$this->fail('olga must not approve her own join as ' . $newMemberId);
			} catch (\OCA\Keepiq\Exception\OwnerOnlyException) {
				$this->addToAssertionCount(1);
			}
		}

		$payload = $this->service->approveJoin(teamFolderId: 'tf-1', newMemberId: 'olga', userId: 'alice');
		$this->assertArrayHasKey('recipients', $payload);
	}//end testAManagerDoesNotApproveTheirOwnJoin()

	/**
	 * A user no membership of the folder covers cannot be approved.
	 *
	 * @return void
	 */
	public function testApprovingAnUncoveredUserIsRefused(): void {
		$this->managedFolderWithRestrictions();
		$this->folderMapper->method('getSubtreeIds')->willReturn([]);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('User is not covered by this team folder\'s membership');

		$this->service->approveJoin(teamFolderId: 'tf-1', newMemberId: 'stranger', userId: 'alice');
	}//end testApprovingAnUncoveredUserIsRefused()

	/**
	 * The owner lists the folder's memberships.
	 *
	 * @return void
	 */
	public function testTheOwnerListsTheMembers(): void {
		$members = $this->managedFolderWithRestrictions();

		$ids = array_map(static fn (TeamFolderMember $m): string => $m->getMemberId(), $this->service->listMembers(teamFolderId: 'tf-1', userId: 'alice'));

		$this->assertContains('ops', $ids);
		$this->assertContains('crew', $ids);
		$this->assertSame([], $this->service->listMembers(teamFolderId: 'tf-1', userId: 'stranger'));
		$this->assertNotEmpty($members);
	}//end testTheOwnerListsTheMembers()

	/**
	 * Member added by a manager is audited with the manager as actor.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-04-sharing-team-folder-manager-role/tasks.md#task-4.1
	 */
	public function testAManagersActionsCarryTheManagerAsActor(): void {
		$this->managedFolder();
		$events = [];
		$dispatcher = $this->createStub(\OCP\EventDispatcher\IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			static function ($event) use (&$events): void {
				$events[] = $event;
			}
		);
		$this->memberMapper->method('findMembership')->willThrowException(new DoesNotExistException(''));
		$this->memberMapper->method('insert')->willReturnCallback(static fn ($row) => $row);
		$this->userManager->method('get')->willReturn($this->createStub(IUser::class));
		$this->folderMapper->method('getSubtreeIds')->willReturn([]);

		$service = $this->serviceWithShareTargets(audit: new TeamFolderAuditor(eventDispatcher: $dispatcher));
		$service->addMember(teamFolderId: 'tf-1', member: new MemberRef(type: 'user', id: 'bob'), userId: 'olga');
		$service->setMemberGrade(teamFolderId: 'tf-1', memberId: 'mem-vic', change: new GradeChange(grade: 'write'), ownerId: 'olga');

		$this->assertNotEmpty($events);
		foreach ($events as $event) {
			$this->assertSame('olga', $event->getActorId());
		}
	}//end testAManagersActionsCarryTheManagerAsActor()

	/**
	 * The service as setUp() builds it, with the share-target mapper and an
	 * optional auditor wired in.
	 *
	 * @param TeamFolderAuditor|null $audit The auditor
	 * @param ShareQuarantineScanner|null $scanner The pending quarantine scan
	 *
	 * @return TeamFolderService
	 */
	private function serviceWithShareTargets(?TeamFolderAuditor $audit = null, ?ShareQuarantineScanner $scanner = null): TeamFolderService {
		$memberships = new TeamFolderMembershipResolver(
			memberMapper: $this->memberMapper,
			folderMapper: $this->folderMapper,
			secretMapper: $this->secretMapper,
			suiteMapper: $this->suiteMapper,
			groupManager: $this->groupManager,
			userManager: $this->userManager,
		);
		$shares = new TeamFolderShareService(
			shareTargetMapper: $this->shareTargetMapper,
			bulkGrantMapper: $this->bulkGrantMapper,
			copies: new RecipientSecretCopyService(
				secretMapper: $this->secretMapper,
				copies: new RecipientSecretCopyFactory(secretMapper: $this->secretMapper, suiteMapper: $this->suiteMapper, typeService: $this->typeService),
				partnerShares: $this->createStub(PartnerShareRevoker::class),
			),
			notificationService: $this->notificationService,
			db: $this->createStub(IDBConnection::class),
			logger: $this->tfLogger,
			rowJudge: $this->shareRowJudge(targets: $this->shareTargetMapper));

		return new TeamFolderService(
			mapper: $this->mapper,
			memberMapper: $this->memberMapper,
			queries: new TeamFolderQueryService(
				mapper: $this->mapper,
				memberMapper: $this->memberMapper,
				folderMapper: $this->folderMapper,
				secretMapper: $this->secretMapper,
				groupManager: $this->groupManager,
				memberships: $memberships,
				subAdmin: $this->subAdmin,
			),
			memberships: $memberships,
			shares: $shares,
			offboarding: $this->createStub(TeamFolderOffboardingService::class),
			audit: ($audit ?? new TeamFolderAuditor(eventDispatcher: null)),
			notificationService: $this->notificationService,
			db: $this->createStub(IDBConnection::class),
			rowJudge: new ShareRowJudge(targets: $this->shareTargetMapper, secrets: $this->secretMapper, scanner: ($scanner ?? $this->createStub(ShareQuarantineScanner::class))),
		);
	}//end serviceWithShareTargets()
	/**
	 * shareFolder attaches a new TeamFolder to a folder that is not shared yet,
	 * owned by the caller and pointing at that folder.
	 *
	 * @spec openspec/specs/team-folder-sharing/spec.md#scenario-owner-shares-a-folder
	 *
	 * @return void
	 */
	public function testShareFolderCreatesATeamFolderForAnUnsharedFolder(): void {
		$this->folderMapper->method('findById')->willReturn($this->buildFolder(id: 'folder-1'));
		$this->mapper->method('findByFolder')->willThrowException(new DoesNotExistException(''));
		$inserted = [];
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(
			static function (TeamFolder $entity) use (&$inserted): TeamFolder {
				$inserted[] = $entity;
				return $entity;
			}
		);

		$result = $this->service->shareFolder(folderId: 'folder-1', userId: 'alice');

		$this->assertSame($inserted[0], $result);
		$this->assertSame('folder-1', $result->getFolderId());
		$this->assertSame('alice', $result->getOwnerId());
		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/', $result->getId());
		$this->assertInstanceOf(DateTime::class, $result->getCreatedAt());
		$this->assertInstanceOf(DateTime::class, $result->getUpdatedAt());
		// Per-recipient copies only: the team-folder record carries no shared
		// symmetric folder key, nor anything else to decrypt with.
		$this->assertSame(
			['createdAt', 'folderId', 'id', 'ownerId', 'updatedAt'],
			self::sortedKeys(array_keys($result->getFieldTypes()))
		);
	}//end testShareFolderCreatesATeamFolderForAnUnsharedFolder()

	/**
	 * Field names in a stable order.
	 *
	 * @param list<string> $keys The names
	 *
	 * @return list<string>
	 */
	private static function sortedKeys(array $keys): array {
		sort($keys);
		return $keys;
	}//end sortedKeys()

	/**
	 * shareFolder refuses a folder that does not exist.
	 *
	 * @return void
	 */
	public function testShareFolderRejectsAMissingFolder(): void {
		$this->folderMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Folder not found');
		$this->service->shareFolder(folderId: 'folder-1', userId: 'alice');
	}//end testShareFolderRejectsAMissingFolder()

	/**
	 * unshareFolder revokes the folder's derived rows, removes its memberships
	 * and the TeamFolder in one committed transaction, and returns the count.
	 *
	 * @return void
	 */
	public function testUnshareFolderRevokesRowsAndRemovesTheTeamFolder(): void {
		$teamFolder = $this->buildTeamFolder();
		$this->mapper->method('findById')->willReturn($teamFolder);
		$this->bulkGrantMapper->method('findByTeamFolder')->willReturn([$this->carolsRow()]);
		$this->secretMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$deleted = [];
		$this->shareTargetMapper->method('delete')->willReturnCallback(
			static function (ShareTarget $row) use (&$deleted) {
				$deleted[] = $row->getId();
				return $row;
			}
		);
		$this->memberMapper->expects($this->once())->method('deleteByTeamFolder')->with('tf-1');
		$this->mapper->expects($this->once())->method('delete')->with($this->identicalTo($teamFolder));
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');

		$this->assertSame(1, $this->service->unshareFolder(teamFolderId: 'tf-1', userId: 'alice'));
		$this->assertSame(['st-carol'], $deleted);
	}//end testUnshareFolderRevokesRowsAndRemovesTheTeamFolder()

	/**
	 * A failure inside the unshare cascade rolls the transaction back and is
	 * rethrown; the TeamFolder row stays.
	 *
	 * @return void
	 */
	public function testUnshareFolderRollsBackWhenTheCascadeFails(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->bulkGrantMapper->method('findByTeamFolder')->willReturn([]);
		$this->memberMapper->method('deleteByTeamFolder')->willThrowException(new \RuntimeException('db gone'));
		$this->mapper->expects($this->never())->method('delete');
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('db gone');
		$this->service->unshareFolder(teamFolderId: 'tf-1', userId: 'alice');
	}//end testUnshareFolderRollsBackWhenTheCascadeFails()

	/**
	 * unshareFolder refuses a caller who does not own the team folder, before
	 * any transaction starts.
	 *
	 * @return void
	 */
	public function testUnshareFolderRejectsANonOwner(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder(ownerId: 'alice'));
		$this->db->expects($this->never())->method('beginTransaction');
		$this->mapper->expects($this->never())->method('delete');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Not authorized to manage this team folder');
		$this->service->unshareFolder(teamFolderId: 'tf-1', userId: 'mallory');
	}//end testUnshareFolderRejectsANonOwner()

	/**
	 * unshareFolder refuses a team folder that does not exist.
	 *
	 * @return void
	 */
	public function testUnshareFolderRejectsAMissingTeamFolder(): void {
		$this->mapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->db->expects($this->never())->method('beginTransaction');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Team folder not found');
		$this->service->unshareFolder(teamFolderId: 'tf-1', userId: 'alice');
	}//end testUnshareFolderRejectsAMissingTeamFolder()

	/**
	 * Removing a membership id that does not exist is refused.
	 *
	 * @return void
	 */
	public function testRemoveMemberRejectsAMissingMembership(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->memberMapper->method('findById')->willThrowException(new DoesNotExistException(''));
		$this->memberMapper->expects($this->never())->method('delete');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Membership not found');
		$this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'm-x', userId: 'alice');
	}//end testRemoveMemberRejectsAMissingMembership()

	/**
	 * A membership of another team folder cannot be removed through this one.
	 *
	 * @return void
	 */
	public function testRemoveMemberRejectsAMembershipOfAnotherTeamFolder(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->memberMapper->method('findById')->willReturn($this->buildMember(type: 'user', id: 'carol', tfId: 'tf-other'));
		$this->memberMapper->expects($this->never())->method('delete');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Membership does not belong to this team folder');
		$this->service->removeMember(teamFolderId: 'tf-1', membershipId: 'm-user-carol', userId: 'alice');
	}//end testRemoveMemberRejectsAMembershipOfAnotherTeamFolder()

	/**
	 * setMemberGrade refuses a membership id that does not exist, and one that
	 * belongs to another team folder, with the same message.
	 *
	 * @return void
	 */
	public function testSetMemberGradeRejectsAnUnknownOrForeignMembership(): void {
		$this->mapper->method('findById')->willReturn($this->buildTeamFolder());
		$this->memberMapper->method('findById')->willReturnOnConsecutiveCalls(
			$this->throwException(new DoesNotExistException('')),
			$this->buildMember(type: 'user', id: 'carol', tfId: 'tf-other')
		);
		$this->memberMapper->expects($this->never())->method('update');

		$messages = [];
		foreach (['m-missing', 'm-user-carol'] as $memberId) {
			try {
				$this->service->setMemberGrade(teamFolderId: 'tf-1', memberId: $memberId, change: new GradeChange(grade: 'read'), ownerId: 'alice');
			} catch (InvalidArgumentException $exception) {
				$messages[] = $exception->getMessage();
			}
		}

		$this->assertSame(['Membership not found', 'Membership not found'], $messages);
	}//end testSetMemberGradeRejectsAnUnknownOrForeignMembership()

	/**
	 * A group join skips a membership whose team folder is gone and one whose
	 * owner is the joining user, and notifies the owner of every other one.
	 *
	 * @return void
	 */
	public function testGroupJoinSkipsAVanishedFolderAndTheOwnersOwnJoin(): void {
		$this->memberMapper->method('findGroupMemberships')->willReturn([
			$this->buildMember(type: 'group', id: 'devops', tfId: 'tf-gone'),
			$this->buildMember(type: 'group', id: 'devops', tfId: 'tf-own'),
			$this->buildMember(type: 'group', id: 'devops', tfId: 'tf-1'),
		]);
		$this->mapper->method('findById')->willReturnCallback(
			function (string $id): TeamFolder {
				if ($id === 'tf-gone') {
					throw new DoesNotExistException('');
				}

				return $this->buildTeamFolder(id: $id, ownerId: $id === 'tf-own' ? 'bob' : 'alice');
			}
		);
		$this->notificationService->expects($this->once())->method('notify')->with(
			'team_folder_join_request',
			'alice',
			['newMemberId' => 'bob', 'groupId' => 'devops', 'teamFolderId' => 'tf-1'],
			'team_folder',
			'tf-1'
		);

		$this->assertSame(1, $this->service->handleGroupMemberJoin(userId: 'bob', groupId: 'devops'));
	}//end testGroupJoinSkipsAVanishedFolderAndTheOwnersOwnJoin()
	/**
	 * Offboarding a user onto themself is refused before anything moves.
	 *
	 * @return void
	 */
	public function testOffboardRefusesTheLeaverAsTheirOwnSuccessor(): void {
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->memberMapper->expects($this->never())->method('findUserMemberships');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Successor must differ from the leaving user');
		$this->service->offboard(leavingUserId: 'dave', successorUserId: 'dave', adminId: 'admin');
	}//end testOffboardRefusesTheLeaverAsTheirOwnSuccessor()
}//end class
