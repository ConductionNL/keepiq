<?php

/**
 * Unit tests for TeamFolderConfirmationService (admin-auto-confirm-members §2).
 *
 * Runs the REAL membership resolver, grade resolver and share service over
 * mocked mappers, so the refusals are the ones production applies.
 *
 * @category Tests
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
use OCA\Keepiq\Db\BulkGrantShareTargetMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\RecipientSecretCopyService;
use OCA\Keepiq\Service\PartnerShareRevoker;
use OCA\Keepiq\Service\RecipientSecretCopyFactory;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\TeamFolderAuditor;
use OCA\Keepiq\Service\TeamFolderConfirmationService;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\TeamFolderService;
use OCA\Keepiq\Service\TeamFolderShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use PHPUnit\Framework\TestCase;

/**
 * Folder `Ops` (owner iris): hank is a direct `write` member, jack a direct
 * `read` member, group ops-team (kim) a `read` member. Secret db-root sits in
 * the folder; hank and jack hold copies, kim waits.
 */
#[AllowMockObjectsWithoutExpectations]
class TeamFolderConfirmationServiceTest extends TestCase {
	use ShareRowJudgeFixture;

	private bool $switchOn = true;

	/**
	 * The team folder's membership rows; a test may add one.
	 *
	 * @var array<int,TeamFolderMember>
	 */
	private array $members = [];

	/** @var array<string,bool> */
	private array $enabled = [];

	/** @var array<string,Secret> */
	private array $secrets = [];

	/** @var array<string,string> source|target => copy id */
	private array $shareRows = [];

	/** @var array<int,array<string,mixed>> */
	private array $notifications = [];

	/** @var array<int,AuditEvent> */
	private array $auditEvents = [];

	/** @var array<int,Secret> */
	private array $insertedCopies = [];

	private TeamFolderService&MockObject $teamFolders;

	private TeamFolderConfirmationService $service;

	/**
	 * Wire the real collaborators over mocked mappers.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->enabled = ['iris' => true, 'hank' => true, 'jack' => true, 'kim' => true, 'olga' => true];

		$source = new Secret();
		$source->setId('db-root');
		$source->setName('db-root');
		$source->setOwnerType('user');
		$source->setOwnerId('iris');
		$source->setFolderId('folder-ops');
		$source->setTypeId('type-login');
		$source->setKeyUpdatedAt(new DateTime('2026-09-10'));
		$this->secrets['db-root'] = $source;
		$this->secrets['copy-hank'] = $this->copy(id: 'copy-hank', owner: 'hank', updatedAt: '2026-09-15');
		$this->secrets['copy-jack'] = $this->copy(id: 'copy-jack', owner: 'jack', updatedAt: '2026-09-15');
		$this->shareRows = ['db-root|hank' => 'copy-hank', 'db-root|jack' => 'copy-jack'];

		$teamFolder = new TeamFolder();
		$teamFolder->setId('tf-ops');
		$teamFolder->setFolderId('folder-ops');
		$teamFolder->setOwnerId('iris');

		$members = [
			$this->member(type: 'user', id: 'hank', grade: 'write'),
			$this->member(type: 'user', id: 'jack', grade: 'read'),
			$this->member(type: 'group', id: 'ops-team', grade: 'read'),
		];
		$this->members = $members;

		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(fn (): bool => $this->switchOn);

		$mapper = $this->createStub(TeamFolderMapper::class);
		$mapper->method('findById')->willReturnCallback(
			static fn (string $id) => ($id === 'tf-ops' ? $teamFolder : throw new DoesNotExistException(''))
		);
		$mapper->method('findByOwner')->willReturnCallback(
			static fn (string $ownerId): array => ($ownerId === 'iris' ? [$teamFolder] : [])
		);
		$mapper->method('findByFolder')->willReturnCallback(
			static fn (string $folderId) => ($folderId === 'folder-ops' ? $teamFolder : throw new DoesNotExistException(''))
		);

		$memberMapper = $this->createStub(TeamFolderMemberMapper::class);
		$memberMapper->method('findByTeamFolder')->willReturnCallback(fn (): array => $this->members);
		$memberMapper->method('findUserMemberships')->willReturnCallback(
			fn (string $uid): array => array_values(
				array_filter($this->members, static fn ($m) => $m->getMemberType() === 'user' && $m->getMemberId() === $uid)
			)
		);
		$memberMapper->method('findGroupMemberships')->willReturnCallback(
			static fn (string $gid): array => ($gid === 'ops-team' ? [$members[2]] : [])
		);

		$kim = $this->createStub(IUser::class);
		$kim->method('getUID')->willReturn('kim');
		$group = $this->createStub(IGroup::class);
		$group->method('getUsers')->willReturn([$kim]);
		$groupManager = $this->createStub(IGroupManager::class);
		$groupManager->method('get')->willReturn($group);
		$groupManager->method('isInGroup')->willReturnCallback(
			static fn (string $uid, string $gid): bool => $uid === 'kim' && $gid === 'ops-team'
		);
		$groupManager->method('getUserGroupIds')->willReturnCallback(
			static fn (IUser $user): array => ($user->getUID() === 'kim' ? ['ops-team'] : [])
		);

		$userManager = $this->createStub(IUserManager::class);
		$userManager->method('get')->willReturnCallback(function (string $uid) {
			if (isset($this->enabled[$uid]) === false) {
				return null;
			}

			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('isEnabled')->willReturn($this->enabled[$uid]);
			return $user;
		});

		$folder = new Folder();
		$folder->setId('folder-ops');
		$folder->setParentId(null);
		$folderMapper = $this->createStub(FolderMapper::class);
		$folderMapper->method('getSubtreeIds')->willReturn(['folder-ops']);
		$folderMapper->method('findById')->willReturn($folder);

		$secretMapper = $this->createStub(SecretMapper::class);
		$secretMapper->method('findByOwner')->willReturnCallback(
			fn (SecretListFilter $filter): array => ($filter->ownerId === 'iris' ? [$this->secrets['db-root']] : [])
		);
		$secretMapper->method('findById')->willReturnCallback(
			fn (string $id) => ($this->secrets[$id] ?? throw new DoesNotExistException(''))
		);
		$secretMapper->method('insert')->willReturnCallback(function (Secret $copy) {
			$this->insertedCopies[] = $copy;
			return $copy;
		});

		$suite = new EncryptionSuite();
		$suite->setId('suite');
		$suite->setCertificate('-----BEGIN CERTIFICATE-----');
		$suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$shareTargetMapper->method('findBySourceSecretAndTargetUser')->willReturnCallback(
			function (string $sourceSecretId, string $targetUserId) {
				$copyId = ($this->shareRows[$sourceSecretId . '|' . $targetUserId] ?? null);
				if ($copyId === null) {
					throw new DoesNotExistException('');
				}

				$row = new ShareTarget();
				$row->setId($sourceSecretId . '|' . $targetUserId);
				$row->setTargetUserId($targetUserId);
				$row->setSecretId($copyId);
				return $row;
			}
		);
		$shareTargetMapper->method('insert')->willReturnArgument(0);

		$typeService = $this->createStub(SecretTypeService::class);
		$typeService->method('resolveTypeForSecret')->willReturn('type-login');

		$notificationService = $this->createStub(NotificationService::class);
		$notificationService->method('notify')->willReturnCallback(function (...$args): bool {
			$this->notifications[] = $args;
			return true;
		});

		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			if ($event instanceof AuditEvent) {
				$this->auditEvents[] = $event;
			}
		});

		$memberships = new TeamFolderMembershipResolver(
			memberMapper: $memberMapper,
			folderMapper: $folderMapper,
			secretMapper: $secretMapper,
			suiteMapper: $suiteMapper,
			groupManager: $groupManager,
			userManager: $userManager,
		);
		$shares = new TeamFolderShareService(
			shareTargetMapper: $shareTargetMapper,
			bulkGrantMapper: $this->createStub(BulkGrantShareTargetMapper::class),
			copies: new RecipientSecretCopyService(
				secretMapper: $secretMapper,
				copies: new RecipientSecretCopyFactory(secretMapper: $secretMapper, suiteMapper: $suiteMapper, typeService: $typeService),
				partnerShares: $this->createStub(PartnerShareRevoker::class),
			),
			notificationService: $notificationService,
			db: $this->createStub(IDBConnection::class),
			logger: $this->createStub(\Psr\Log\LoggerInterface::class),
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper));
		$this->teamFolders = $this->createMock(TeamFolderService::class);

		$queries = new TeamFolderQueryService(
			mapper: $mapper,
			memberMapper: $memberMapper,
			folderMapper: $folderMapper,
			secretMapper: $secretMapper,
			groupManager: $groupManager,
			memberships: $memberships,
			subAdmin: $this->createStub(\OCP\Group\ISubAdmin::class),
		);
		$this->service = new TeamFolderConfirmationService(
			appConfig: $appConfig,
			mapper: $mapper,
			teamFolders: $this->teamFolders,
			memberships: $memberships,
			shares: $shares,
			copies: new \OCA\Keepiq\Service\ConfirmerCopyResolver(
				queries: $queries,
				rowJudge: new \OCA\Keepiq\Service\ShareRowJudge(
					targets: $shareTargetMapper,
					secrets: $secretMapper,
					scanner: $this->createStub(\OCA\Keepiq\Service\ShareQuarantineScanner::class)
				),
				secretMapper: $secretMapper,
			),
			notificationService: $notificationService,
			audit: new TeamFolderAuditor(eventDispatcher: $dispatcher),
			queries: $queries,
		);
	}//end setUp()

	/**
	 * Build a recipient copy.
	 *
	 * @param string $id The copy id
	 * @param string $owner The copy holder
	 * @param string $updatedAt When the copy was last written
	 *
	 * @return Secret
	 */
	private function copy(string $id, string $owner, string $updatedAt): Secret {
		$copy = new Secret();
		$copy->setId($id);
		$copy->setOwnerType('user');
		$copy->setOwnerId($owner);
		$copy->setUpdatedAt(new DateTime($updatedAt));
		return $copy;
	}//end copy()

	/**
	 * Build a membership row.
	 *
	 * @param string $type user or group
	 * @param string $id The member id
	 * @param string $grade read or write
	 *
	 * @return TeamFolderMember
	 */
	private function member(string $type, string $id, string $grade): TeamFolderMember {
		$member = new TeamFolderMember();
		$member->setId('m-' . $id);
		$member->setTeamFolderId('tf-ops');
		$member->setMemberType($type);
		$member->setMemberId($id);
		$member->setGrade($grade);
		return $member;
	}//end member()

	/**
	 * A browser row for one pair.
	 *
	 * @param string $target The target user
	 * @param string $source The source secret
	 *
	 * @return array<string,string>
	 */
	private function row(string $target, string $source = 'db-root'): array {
		return [
			'sourceSecretId' => $source,
			'targetUserId' => $target,
			'encryptedKey' => 'CIPHERTEXT-FOR-' . $target,
		];
	}//end row()

	/**
	 * Scenario "Write member sees a waiting colleague": hank gets Ops with
	 * kim's pair, kim's certificate and the id of his own copy.
	 *
	 * @return void
	 */
	public function testWriteMemberSeesWaitingColleague(): void {
		$pending = $this->service->pendingConfirmations(userId: 'hank');

		$this->assertCount(1, $pending);
		$this->assertSame('tf-ops', $pending[0]['teamFolderId']);
		$this->assertSame('member', $pending[0]['role']);
		$this->assertSame(
			[['secretId' => 'db-root', 'userId' => 'kim', 'ownCopyId' => 'copy-hank']],
			$pending[0]['missing']
		);
		$this->assertSame(['kim'], array_column($pending[0]['recipients'], 'userId'));
		$this->assertSame('-----BEGIN CERTIFICATE-----', $pending[0]['recipients'][0]['certificate']);
	}//end testWriteMemberSeesWaitingColleague()

	/**
	 * The owner sees the pair too, without an own-copy id.
	 *
	 * @return void
	 */
	public function testOwnerSeesWaitingMember(): void {
		$pending = $this->service->pendingConfirmations(userId: 'iris');

		$this->assertSame('owner', $pending[0]['role']);
		$this->assertSame([['secretId' => 'db-root', 'userId' => 'kim']], $pending[0]['missing']);
	}//end testOwnerSeesWaitingMember()

	/**
	 * Scenario "Read member sees nothing", plus a non-member and the switch off.
	 *
	 * @return void
	 */
	public function testReadMemberNonMemberAndSwitchOffSeeNothing(): void {
		$this->assertSame([], $this->service->pendingConfirmations(userId: 'jack'));
		$this->assertSame([], $this->service->pendingConfirmations(userId: 'lee'));

		$this->switchOn = false;
		$this->assertSame([], $this->service->pendingConfirmations(userId: 'hank'));
		$this->assertSame([], $this->service->pendingConfirmations(userId: 'iris'));
	}//end testReadMemberNonMemberAndSwitchOffSeeNothing()

	/**
	 * A disabled recipient is never offered.
	 *
	 * @return void
	 */
	public function testDisabledRecipientIsNotOffered(): void {
		$this->enabled['kim'] = false;

		$this->assertSame([], $this->service->pendingConfirmations(userId: 'hank'));
	}//end testDisabledRecipientIsNotOffered()

	/**
	 * A stale own copy cannot be handed out: nothing pending for hank.
	 *
	 * @return void
	 */
	public function testStaleCopyIsNotOffered(): void {
		$this->secrets['copy-hank'] = $this->copy(id: 'copy-hank', owner: 'hank', updatedAt: '2026-09-01');

		$this->assertSame([], $this->service->pendingConfirmations(userId: 'hank'));
	}//end testStaleCopyIsNotOffered()

	/**
	 * A source whose key a restore changed has no key change time on a flagged row: it counts
	 * as changed by its last write, so a copy from before the restore is not handed out.
	 *
	 * @return void
	 */
	public function testACopyFromBeforeARestoreOfTheSourceKeyIsNotOffered(): void {
		$this->secrets['db-root']->setKeyUpdatedAt(null);
		$this->secrets['db-root']->setUpdatedAt(new DateTime('2026-09-20'));

		$this->assertSame([], $this->service->pendingConfirmations(userId: 'hank'));

		$this->secrets['copy-hank'] = $this->copy(id: 'copy-hank', owner: 'hank', updatedAt: '2026-09-21');

		$this->assertNotSame([], $this->service->pendingConfirmations(userId: 'hank'));
	}//end testACopyFromBeforeARestoreOfTheSourceKeyIsNotOffered()

	/**
	 * An accepted row stores kim's copy, notifies kim and the owner, and
	 * audits with hank as actor (§2.2, §2.3).
	 *
	 * @return void
	 */
	public function testWriteMemberRowIsAcceptedAndAnnounced(): void {
		$result = $this->service->registerShares(teamFolderId: 'tf-ops', rows: [$this->row(target: 'kim')], userId: 'hank');

		$this->assertSame(1, $result['created']);
		$this->assertCount(1, $this->insertedCopies);
		$this->assertSame('kim', $this->insertedCopies[0]->getOwnerId());
		$this->assertSame('CIPHERTEXT-FOR-kim', $this->insertedCopies[0]->getKey());

		$subjects = array_map(static fn (array $args): string => $args[0], $this->notifications);
		$this->assertSame(['team_folder_shared', 'team_folder_member_confirmed'], $subjects);
		$this->assertSame('iris', $this->notifications[1][1]);
		$this->assertSame('hank', $this->notifications[1][2]['confirmedBy']);
		$this->assertSame(['kim'], $this->notifications[1][2]['memberIds']);

		$this->assertCount(1, $this->auditEvents);
		$this->assertSame(AuditEventTypes::TEAM_FOLDER_MEMBERS_CONFIRMED, $this->auditEvents[0]->getEventType());
		$this->assertSame('hank', $this->auditEvents[0]->getActorId());
	}//end testWriteMemberRowIsAcceptedAndAnnounced()

	/**
	 * Every refusal stores nothing: stale copy, uncovered user, read
	 * grade, a source outside the folder, and the switch off.
	 *
	 * @return void
	 */
	public function testUnsafeRowsAreSkipped(): void {
		// Scenario "Uncovered user is refused": lee is in no membership row.
		$this->enabled['lee'] = true;
		$refused = $this->service->registerShares('tf-ops', [$this->row(target: 'lee')], 'hank');
		$this->assertSame(0, $refused['created']);
		$this->assertSame('lee', $refused['skipped'][0]['targetUserId']);
		$this->assertSame('not_eligible', $refused['skipped'][0]['reason']);

		// A read member cannot hand a copy on.
		$this->assertSame(0, $this->service->registerShares('tf-ops', [$this->row(target: 'kim')], 'jack')['created']);

		// A source outside the folder subtree.
		$this->assertSame(
			0,
			$this->service->registerShares('tf-ops', [$this->row(target: 'kim', source: 'elsewhere')], 'hank')['created']
		);

		// Scenario "Stale copy is refused".
		$this->secrets['copy-hank'] = $this->copy(id: 'copy-hank', owner: 'hank', updatedAt: '2026-09-01');
		$this->assertSame(0, $this->service->registerShares('tf-ops', [$this->row(target: 'kim')], 'hank')['created']);

		$this->assertSame([], $this->insertedCopies);
		$this->assertSame([], $this->notifications);
	}//end testUnsafeRowsAreSkipped()

	/**
	 * With the switch off a non-owner is refused outright, as before.
	 *
	 * @return void
	 */
	public function testSwitchOffRefusesNonOwner(): void {
		$this->switchOn = false;

		$this->expectException(InvalidArgumentException::class);
		$this->service->registerShares(teamFolderId: 'tf-ops', rows: [$this->row(target: 'kim')], userId: 'hank');
	}//end testSwitchOffRefusesNonOwner()

	/**
	 * The owner keeps the plain fan-out path, switch on or off.
	 *
	 * @return void
	 */
	public function testOwnerUsesThePlainFanOut(): void {
		$this->switchOn = false;
		$this->teamFolders->expects($this->once())->method('registerFanOutShares')
			->with('tf-ops', [$this->row(target: 'kim')], 'iris')
			->willReturn(['created' => 1, 'rows' => []]);

		$result = $this->service->registerShares(teamFolderId: 'tf-ops', rows: [$this->row(target: 'kim')], userId: 'iris');

		$this->assertSame(1, $result['created']);
	}//end testOwnerUsesThePlainFanOut()
	/**
	 * A manager registers the fan-out like the owner, switch on or off
	 * (sharing-team-folder-manager-role D2, task 2.3).
	 *
	 * Found by the manager Playwright flow (keepiq#790): the route sent every
	 * non-owner to the automatic-confirmation path, so with the switch off a
	 * manager adding a viewer got "Not authorized to manage this team folder"
	 * and the viewer never received a copy. TeamFolderService already accepts
	 * a manager; the route never reached it.
	 *
	 * @return void
	 */
	public function testAManagerUsesThePlainFanOut(): void {
		$this->members[] = $this->member(type: 'user', id: 'olga', grade: 'manage');
		$this->switchOn = false;
		$this->teamFolders->expects($this->once())->method('registerFanOutShares')
			->with('tf-ops', [$this->row(target: 'kim')], 'olga')
			->willReturn(['created' => 1, 'rows' => []]);

		$result = $this->service->registerShares(teamFolderId: 'tf-ops', rows: [$this->row(target: 'kim')], userId: 'olga');

		$this->assertSame(1, $result['created']);
	}//end testAManagerUsesThePlainFanOut()

	/**
	 * A batch with an unsafe and a safe row stores the safe one and lists
	 * the unsafe one first among the skipped, with its exact shape.
	 *
	 * @return void
	 */
	public function testAMixedBatchStoresTheSafeRowAndNamesTheUnsafeOne(): void {
		$this->enabled['lee'] = true;

		$result = $this->service->registerShares(
			teamFolderId: 'tf-ops',
			rows: [$this->row(target: 'lee'), $this->row(target: 'kim')],
			userId: 'hank'
		);

		$this->assertSame(1, $result['created']);
		$this->assertSame(['kim'], array_map(static fn (Secret $copy): string => $copy->getOwnerId(), $this->insertedCopies));
		$this->assertSame(
			['sourceSecretId' => 'db-root', 'targetUserId' => 'lee', 'reason' => 'not_eligible'],
			$result['skipped'][0]
		);
		$this->assertCount(1, $this->auditEvents);
	}//end testAMixedBatchStoresTheSafeRowAndNamesTheUnsafeOne()

	/**
	 * A batch with no safe row returns the exact empty result, stores and
	 * announces nothing, and names a row without ids by empty strings.
	 *
	 * @return void
	 */
	public function testAnAllUnsafeBatchReturnsTheExactEmptyResult(): void {
		$this->enabled['lee'] = true;

		$result = $this->service->registerShares(
			teamFolderId: 'tf-ops',
			rows: [$this->row(target: 'lee'), ['encryptedKey' => 'X']],
			userId: 'hank'
		);

		$this->assertSame(
			[
				'created' => 0,
				'rows' => [],
				'skipped' => [
					['sourceSecretId' => 'db-root', 'targetUserId' => 'lee', 'reason' => 'not_eligible'],
					['sourceSecretId' => '', 'targetUserId' => '', 'reason' => 'not_eligible'],
				],
			],
			$result
		);
		$this->assertSame([], $this->insertedCopies);
		$this->assertSame([], $this->notifications);
		$this->assertSame([], $this->auditEvents);
	}//end testAnAllUnsafeBatchReturnsTheExactEmptyResult()

	/**
	 * A pending entry carries its fields in order, and offers only the
	 * recipients a missing pair names, never the owner or the confirmer.
	 *
	 * @return void
	 */
	public function testAPendingEntryOffersOnlyTheNeededRecipients(): void {
		foreach (['hank', 'iris'] as $confirmer) {
			$pending = $this->service->pendingConfirmations(userId: $confirmer);

			$this->assertCount(1, $pending);
			$this->assertSame(['teamFolderId', 'role', 'missing', 'recipients'], array_keys($pending[0]));
			$this->assertSame(['kim'], array_column($pending[0]['recipients'], 'userId'));
			$this->assertSame('-----BEGIN CERTIFICATE-----', $pending[0]['recipients'][0]['certificate']);
		}
	}//end testAPendingEntryOffersOnlyTheNeededRecipients()
}//end class
