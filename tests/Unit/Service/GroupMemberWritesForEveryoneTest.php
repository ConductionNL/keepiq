<?php

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\BulkGrantShareTargetMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\GroupShare;
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretVersion;
use OCA\Keepiq\Db\SecretDelegation;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Service\GroupShareService;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\ShareAuditTrail;
use OCA\Keepiq\Service\ShareAuthorizationService;
use OCA\Keepiq\Service\SecretVersionService;
use OCA\Keepiq\Service\ShareRevocationService;
use OCA\Keepiq\Service\ShareSync\ShareSyncGuards;
use OCA\Keepiq\Service\ShareSync\ShareWriteContext;
use OCA\Keepiq\Service\ShareSyncService;
use OCA\Keepiq\Service\TeamFolderService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Alice owns `src`, shared with the `admin` group (Bob's copy `c-bob`) and
 * directly with Dan (`c-dan`). Mallory is in `admin` but holds no copy.
 * Another secret, `other`, is shared with the `staff` group.
 *
 * @spec openspec/specs/sharing-group/spec.md#requirement-a-group-member-saves-for-everyone-it-is-shared-with
 */
#[AllowMockObjectsWithoutExpectations]
class GroupMemberWritesForEveryoneTest extends TestCase {
	use ShareRowJudgeFixture;

	/** The version of `src` a sync is made from */
	private const BASE = '2026-10-01T10:00:00+00:00';

	/** The write context of a row that leads to no source the caller stands on */
	private const OWN_ROW_ONLY = [
		'sourceSecretId' => null,
		'effectiveGrade' => 'none',
		'ownerCertificate' => null,
		'sourceUpdatedAt' => null,
	];

	/** @var array<string,Secret> */
	private array $rows = [];

	/** @var array<int,ShareTarget> */
	private array $targets = [];

	/** @var array<int,GroupShare> */
	private array $groupShares = [];

	/** @var array<string,list<string>> The members of each group */
	private array $groups = ['admin' => ['bob', 'mallory']];

	/** @var array<string,string> The team-folder grade of each user on `src` */
	private array $teamGrades = [];

	/** @var list<string> The users with an active delegation on `src` */
	private array $delegates = [];

	private ShareAuditTrail&MockObject $audit;

	private SecretVersionService&MockObject $versions;

	/** @var array<string,list<string>>|null The members of each group once the sync holds the source lock */
	private ?array $groupsUnderLock = null;

	/** @var array<int,string> The rows the sync wrote, in order */
	private array $written = [];

	/** @var list<string> The users without a vault key */
	private array $keyless = [];

	/** @var (callable(Secret):void)|null What happens to `src` once the sync holds its lock */
	private $srcUnderLock = null;

	/** Whether the sync holds the source lock */
	private bool $locked = false;

	protected function setUp(): void {
		$this->audit = $this->createMock(ShareAuditTrail::class);
		$this->versions = $this->createPartialMock(SecretVersionService::class, ['snapshot']);
		$this->addRow(id: 'src', owner: 'alice');
		$this->rows['src']->setUpdatedAt(new DateTime(self::BASE));
		$this->addRow(id: 'c-bob', owner: 'bob');
		$this->addRow(id: 'c-dan', owner: 'dan');
		$this->targets = [
			$this->target(copyId: 'c-bob', userId: 'bob', groupShareId: 'gs-admin'),
			$this->target(copyId: 'c-dan', userId: 'dan', groupShareId: null),
		];
		$this->groupShares = [
			$this->groupShare(id: 'gs-admin', secretId: 'src', groupId: 'admin'),
			$this->groupShare(id: 'gs-other', secretId: 'other', groupId: 'staff'),
		];
	}

	private function addRow(string $id, string $owner): void {
		$row = new Secret();
		$row->setId($id);
		$row->setName('Router');
		$row->setOwnerType('user');
		$row->setOwnerId($owner);
		$this->rows[$id] = $row;
	}

	private function target(string $copyId, string $userId, ?string $groupShareId): ShareTarget {
		$target = new ShareTarget();
		$target->setId('st-'.$copyId);
		$target->setSourceSecretId('src');
		$target->setSecretId($copyId);
		$target->setTargetUserId($userId);
		$target->setGroupShareId($groupShareId);

		return $target;
	}

	private function groupShare(string $id, string $secretId, string $groupId): GroupShare {
		$groupShare = new GroupShare();
		$groupShare->setId($id);
		$groupShare->setSecretId($secretId);
		$groupShare->setGroupId($groupId);

		return $groupShare;
	}

	private function sync(): ShareSyncService {
		return $this->wire()[0];
	}

	private function context(): ShareWriteContext {
		return $this->wire()[1];
	}

	/**
	 * @return array{0:ShareSyncService,1:ShareWriteContext,2:ShareAuthorizationService}
	 */
	private function wire(): array {
		$secrets = $this->createStub(SecretMapper::class);
		$secrets->method('findById')->willReturnCallback(
			function (string $id): Secret {
				$row = $this->rows[$id] ?? throw new DoesNotExistException('none');
				// Under the lock a read is a new object, as a database read is.
				return $this->locked ? clone $row : $row;
			}
		);
		$secrets->method('findByIds')->willReturnCallback(
			fn (array $ids): array => array_intersect_key($this->rows, array_flip($ids))
		);
		$secrets->method('advanceVersion')->willReturnCallback(
			function (): int {
				$this->locked = true;
				// A leave that commits after the first check, before the lock.
				if ($this->groupsUnderLock !== null) {
					$this->groups = $this->groupsUnderLock;
				}

				if ($this->srcUnderLock !== null) {
					// A change the sync's own source object does not see.
					$this->rows['src'] = clone $this->rows['src'];
					($this->srcUnderLock)($this->rows['src']);
				}

				return 1;
			}
		);
		$secrets->method('update')->willReturnCallback(
			function (Secret $row): Secret {
				$this->written[] = $row->getId();
				$this->rows[$row->getId()] = $row;
				return $row;
			}
		);

		$targets = $this->createStub(ShareTargetMapper::class);
		$targets->method('findBySourceSecret')->willReturnCallback(
			fn (string $sourceId): array => array_values(array_filter(
				$this->targets,
				static fn (ShareTarget $t): bool => $t->getSourceSecretId() === $sourceId
			))
		);
		$targets->method('findByRecipientSecret')->willReturnCallback(
			fn (string $copyId): ShareTarget => $this->targetWhere(
				match: static fn (ShareTarget $t): bool => $t->getSecretId() === $copyId
			)
		);
		$targets->method('findBySourceSecretAndTargetUser')->willReturnCallback(
			fn (string $sourceId, string $userId): ShareTarget => $this->targetWhere(
				match: static fn (ShareTarget $t): bool => $t->getSourceSecretId() === $sourceId && $t->getTargetUserId() === $userId
			)
		);

		$groupShares = $this->createStub(GroupShareMapper::class);
		$groupShares->method('findBySecret')->willReturnCallback(
			fn (string $secretId): array => array_values(array_filter(
				$this->groupShares,
				static fn (GroupShare $share): bool => $share->getSecretId() === $secretId
			))
		);
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(
			fn (string $userId, string $groupId): bool => in_array($userId, $this->groups[$groupId] ?? [], true)
		);
		$teamFolders = $this->createStub(TeamFolderService::class);
		$teamFolders->method('resolveGrade')->willReturnCallback(
			fn (Secret $secret, string $userId): ?string => $this->teamGrades[$userId] ?? null
		);

		$delegations = $this->createStub(SecretDelegationMapper::class);
		$delegations->method('findActiveBySecretAndUser')->willReturnCallback(
			fn (string $secretId, string $userId): SecretDelegation => $secretId === 'src' && in_array($userId, $this->delegates, true)
				? new SecretDelegation()
				: throw new DoesNotExistException('none')
		);
		$suite = new EncryptionSuite();
		$suite->setCertificate('OWNER-CERT');
		$suites = $this->createStub(EncryptionSuiteMapper::class);
		$suites->method('findActiveByOwner')->willReturn($suite);
		$suites->method('countActiveByOwner')->willReturnCallback(
			fn (string $ownerType, string $ownerId): int => in_array($ownerId, $this->keyless, true) ? 0 : 1
		);

		$auth = new ShareAuthorizationService(
			secretMapper: $secrets,
			delegationMapper: $delegations,
			teamFolderService: $teamFolders,
			rowJudge: $this->shareRowJudge(targets: $targets, secrets: $secrets),
			groupShareMapper: $groupShares,
			groupManager: $groups,
		);

		$contexts = new ShareWriteContext(rowJudge: $this->shareRowJudge(targets: $targets), suites: $suites, auth: $auth);
		$sync = new ShareSyncService(
			rowJudge: $this->shareRowJudge(targets: $targets, secrets: $secrets),
			secretMapper: $secrets,
			db: $this->createStub(IDBConnection::class),
			auth: $auth,
			auditTrail: $this->audit,
			versionService: $this->versions,
			guards: new ShareSyncGuards(rowJudge: $this->shareRowJudge(targets: $targets, secrets: $secrets), secrets: $secrets, suites: $suites, auth: $auth),
			contexts: $contexts,
		);

		return [$sync, $contexts, $auth];
	}

	/**
	 * @param callable(ShareTarget):bool $match Which share row to find
	 */
	private function targetWhere(callable $match): ShareTarget {
		$found = array_values(array_filter($this->targets, $match));
		if (count($found) > 1) {
			throw new MultipleObjectsReturnedException('more than one');
		}

		return $found[0] ?? throw new DoesNotExistException('none');
	}

	/**
	 * @return array<int,array<string,string>>
	 */
	private function everyRow(): array {
		return [
			['secretId' => 'src', 'key' => 'NEW'],
			['secretId' => 'c-bob', 'key' => 'NEW'],
			['secretId' => 'c-dan', 'key' => 'NEW'],
		];
	}

	public function testAGroupMemberGetsTheWriteGradeAndTheOwnerCertificate(): void {
		$context = $this->context()->writeContext('c-bob', 'bob');

		$this->assertSame('src', $context['sourceSecretId']);
		$this->assertSame('write', $context['effectiveGrade']);
		$this->assertSame('OWNER-CERT', $context['ownerCertificate']);
	}

	public function testAGroupMemberWritesTheSourceAndEveryCopyAndIsAuditedAsAGroupWrite(): void {
		$this->audit->expects($this->once())->method('recordTeamWriteSync')
			->with('bob', $this->callback(static fn (Secret $s): bool => [$s->getId(), $s->getName()] === ['src', 'Router']), 'group-write sync');

		$this->assertSame(3, $this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob'));
	}

	public function testAGroupMembersSyncKeepsTheSourcesPreviousValueAsAVersion(): void {
		$this->rows['src']->setKey('OLD');
		$this->versions->expects($this->once())->method('snapshot')
			->with(
				$this->callback(static fn (Secret $preUpdate): bool => $preUpdate->getId() === 'src' && $preUpdate->getKey() === 'OLD'),
				'user',
				'bob'
			)
			->willReturn(new SecretVersion());

		$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob');
	}

	public function testAGroupMembersSyncKeepsTheirOwnCopysPreviousValueAsAVersion(): void {
		$this->rows['src']->setKey('OLD');
		$this->rows['c-bob']->setKey('BOB-OLD');
		$this->rows['c-dan']->setKey('DAN-OLD');
		$kept = [];
		$this->versions->method('snapshot')->willReturnCallback(
			function (Secret $preUpdate, string $actorType, string $actorId) use (&$kept): SecretVersion {
				$kept[] = $preUpdate->getId().' '.$preUpdate->getKey().' '.$actorType.':'.$actorId;
				return new SecretVersion();
			}
		);

		$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob');

		// Dan's copy is his own history, as on share-save.
		$this->assertSame(['src OLD user:bob', 'c-bob BOB-OLD user:bob'], $kept);
	}

	public function testAGroupMembersSyncThatChangesNoValueKeepsNoVersion(): void {
		$this->rows['src']->setKey('NEW');
		$this->versions->expects($this->never())->method('snapshot');

		$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob');
	}

	public function testAGroupMembersSyncOverAnEmptySourceKeepsNoVersion(): void {
		// `src` holds no key, login or fields: there is no earlier value to return to.
		$this->versions->expects($this->never())->method('snapshot');

		$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob');
	}

	public function testTheOwnersSyncTakesNoSnapshotOfTheSource(): void {
		// The owner's own update through PUT /secrets/{id} keeps her version.
		$this->rows['src']->setKey('OLD');
		$this->versions->expects($this->never())->method('snapshot');

		$this->sync()->syncUpdate('src', $this->everyRow(), '', 'alice');
	}

	public function testAGroupMembersSyncWithoutABaseIsRefused(): void {
		try {
			$this->sync()->syncUpdate('src', $this->everyRow(), '', 'bob');
			$this->fail('A group member overwrote a value they had not seen');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('expectedUpdatedAt is required', $e->getMessage());
		}

		$this->assertSame([], $this->written);
	}

	public function testAGroupMembersSyncLeavingOutACopyIsRefused(): void {
		// Dan's copy is left on the old value.
		$updates = [['secretId' => 'src', 'key' => 'NEW'], ['secretId' => 'c-bob', 'key' => 'NEW']];

		try {
			$this->sync()->syncUpdate('src', $updates, self::BASE, 'bob');
			$this->fail('A group member changed the source and left a copy behind');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('every copy', $e->getMessage());
		}

		$this->assertSame([], $this->written);
	}

	public function testAGroupMembersSyncNamingARowThatIsNotACopyIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->sync()->syncUpdate('src', [...$this->everyRow(), ['secretId' => 'other', 'key' => 'NEW']], self::BASE, 'bob');
	}

	public function testAGroupMembersSyncSkipsACopyWhoseAccessEnded(): void {
		$this->rows['c-dan']->setAccessExpiresAt(new DateTime('-1 minute'));

		$this->assertSame(2, $this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob'));
		$this->assertSame(['src', 'c-bob'], $this->written);
	}

	public function testAMemberWhoLeftTheGroupBeforeTheSyncsLockIsRefused(): void {
		$this->groupsUnderLock = ['admin' => ['mallory']];
		$this->audit->expects($this->never())->method('recordTeamWriteSync');

		try {
			$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob');
			$this->fail('A member who left the group wrote every copy');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Not authorized to manage shares of this secret', $e->getMessage());
		}

		$this->assertSame([], $this->written);
	}

	public function testAGroupMembersSyncNamingACopyWithoutAValueIsRefused(): void {
		// Dan has a vault key: his copy would keep the old value under a new version.
		$updates = [['secretId' => 'src', 'key' => 'NEW'], ['secretId' => 'c-bob', 'key' => 'NEW'], ['secretId' => 'c-dan']];

		try {
			$this->sync()->syncUpdate('src', $updates, self::BASE, 'bob');
			$this->fail('A copy was named without a value and its holder has a vault key');
		} catch (InvalidArgumentException $e) {
			$this->assertStringContainsString('must get the new value', $e->getMessage());
		}

		$this->assertSame([], $this->written);
	}

	public function testAGroupMembersSyncWithAnEmptyKeyIsRefused(): void {
		// The login makes the row carry a value; the empty key would wipe Dan's password.
		$this->rows['c-dan']->setKey('DAN-OLD');
		$updates = [['secretId' => 'src', 'key' => 'NEW'], ['secretId' => 'c-bob', 'key' => 'NEW'], ['secretId' => 'c-dan', 'key' => '', 'login' => 'L']];

		try {
			$this->sync()->syncUpdate('src', $updates, self::BASE, 'bob');
			$this->fail('A group member wrote an empty key');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('A key may not be empty', $e->getMessage());
		}

		$this->assertSame([], $this->written);
		$this->assertSame('DAN-OLD', $this->rows['c-dan']->getKey());
	}

	public function testAGroupMembersSyncNamingACopyTwiceIsRefused(): void {
		try {
			$this->sync()->syncUpdate('src', [...$this->everyRow(), ['secretId' => 'c-dan', 'key' => 'OTHER']], self::BASE, 'bob');
			$this->fail('A group member named a copy twice');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('An entry is named twice', $e->getMessage());
		}

		$this->assertSame([], $this->written);
	}

	public function testTheOwnersSyncNamingACopyTwiceIsRefused(): void {
		try {
			$this->sync()->syncUpdate('src', [['secretId' => 'c-dan', 'key' => 'NEW'], ['secretId' => 'c-dan', 'key' => 'OTHER']], '', 'alice');
			$this->fail('The owner named a copy twice');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('An entry is named twice', $e->getMessage());
		}

		$this->assertSame([], $this->written);
	}

	public function testADelegatesSyncNamingACopyTwiceIsRefused(): void {
		$this->delegates[] = 'carol';

		try {
			$this->sync()->syncUpdate('src', [['secretId' => 'c-dan', 'key' => 'NEW'], ['secretId' => 'c-dan', 'key' => 'OTHER']], '', 'carol');
			$this->fail('A delegate named a copy twice');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('An entry is named twice', $e->getMessage());
		}

		$this->assertSame([], $this->written);
	}

	public function testAGroupMembersSyncLeavesTheCopyOfAHolderWithoutAVaultKeyUntouched(): void {
		$this->keyless = ['dan'];
		$updates = [['secretId' => 'src', 'key' => 'NEW'], ['secretId' => 'c-bob', 'key' => 'NEW'], ['secretId' => 'c-dan']];

		$this->assertSame(2, $this->sync()->syncUpdate('src', $updates, self::BASE, 'bob'));
		$this->assertSame(['src', 'c-bob'], $this->written);
		$this->assertNull($this->rows['c-dan']->getUpdatedAt());
	}

	public function testAGroupMembersSyncOfOnlyTheTotpAndPasskeysCarriesAValue(): void {
		$this->rows['c-dan']->setTotp('DAN-OLD-TOTP');
		$this->rows['c-dan']->setPasskeys('DAN-OLD-PASSKEYS');
		$updates = [
			['secretId' => 'src', 'totp' => 'T', 'passkeys' => null],
			['secretId' => 'c-bob', 'totp' => 'T-BOB', 'passkeys' => null],
			['secretId' => 'c-dan', 'totp' => 'T-DAN', 'passkeys' => null],
		];

		$this->assertSame(3, $this->sync()->syncUpdate('src', $updates, self::BASE, 'bob'));
		$this->assertSame('T-DAN', $this->rows['c-dan']->getTotp());
		$this->assertNull($this->rows['c-dan']->getPasskeys());
		$this->assertSame('T-BOB', $this->rows['c-bob']->getTotp());
	}

	/**
	 * A sync that leaves out a TOTP seed the source no longer holds clears it on
	 * every copy it writes, instead of the copy keeping the removed seed.
	 *
	 * @return void
	 */
	public function testASyncThatLeavesOutARemovedTotpClearsItOnTheCopies(): void {
		$this->rows['c-bob']->setTotp('BOB-REMOVED-TOTP');
		$this->rows['c-dan']->setTotp('DAN-REMOVED-TOTP');
		$updates = [['secretId' => 'src', 'key' => 'NEW'], ['secretId' => 'c-bob', 'key' => 'NEW'], ['secretId' => 'c-dan', 'key' => 'NEW']];

		$this->assertSame(3, $this->sync()->syncUpdate('src', $updates, self::BASE, 'bob'));
		$this->assertNull($this->rows['c-bob']->getTotp());
		$this->assertNull($this->rows['c-dan']->getTotp());
	}

	/**
	 * A group member cannot give the source a new TOTP seed while a copy gets
	 * only another field, or give a copy a value the source does not hold.
	 *
	 * @return void
	 */
	public function testAGroupMembersSyncWhoseCopiesDoNotFollowTheSourceIsRefused(): void {
		$shapes = [
			'copy left out' => [['secretId' => 'src', 'totp' => 'T'], ['secretId' => 'c-bob', 'login' => 'L'], ['secretId' => 'c-dan', 'totp' => 'T-DAN']],
			'copy only' => [['secretId' => 'src', 'login' => 'L'], ['secretId' => 'c-bob', 'passkeys' => 'P'], ['secretId' => 'c-dan', 'login' => 'L']],
		];
		foreach ($shapes as $name => $updates) {
			try {
				$this->sync()->syncUpdate('src', $updates, self::BASE, 'bob');
				$this->fail($name.' was written');
			} catch (InvalidArgumentException $refused) {
				$this->assertStringContainsString('the source holds', $refused->getMessage());
			}
		}

		$this->assertSame([], $this->written);
	}

	/**
	 * @return array<string,array{0:(callable(Secret):mixed)|null,1:class-string<Throwable>|null}>
	 */
	public static function sources(): array {
		return [
			'writable' => [null, null],
			'read-only' => [static fn (Secret $src) => $src->setReadOnly(true), ForbiddenException::class],
			'use-only' => [static fn (Secret $src) => $src->setUseOnly(true), InvalidArgumentException::class],
		];
	}

	/**
	 * The same sync of only the TOTP seed and passkeys is written from a writable source and refused from a
	 * locked one, so the refusal does not hinge on a legacy field.
	 *
	 * @param (callable(Secret):mixed)|null $lock How the source is locked, null when it is not
	 * @param class-string<Throwable>|null $refusal The refusal, null when the sync is written
	 */
	#[DataProvider('sources')]
	public function testATotpAndPasskeysOnlySyncIsRefusedFromAReadOnlyOrUseOnlySource(?callable $lock, ?string $refusal): void {
		$this->srcUnderLock = $lock;
		$updates = [
			['secretId' => 'src', 'totp' => 'T', 'passkeys' => 'P'],
			['secretId' => 'c-bob', 'totp' => 'T-BOB', 'passkeys' => 'P-BOB'],
			['secretId' => 'c-dan', 'totp' => 'T-DAN', 'passkeys' => 'P-DAN'],
		];

		if ($refusal === null) {
			$this->assertSame(3, $this->sync()->syncUpdate('src', $updates, self::BASE, 'bob'));
			$this->assertSame(['src', 'c-bob', 'c-dan'], $this->written);
			$this->assertSame(['T', 'P'], [$this->rows['src']->getTotp(), $this->rows['src']->getPasskeys()]);
			$this->assertSame(['T-DAN', 'P-DAN'], [$this->rows['c-dan']->getTotp(), $this->rows['c-dan']->getPasskeys()]);
			return;
		}

		try {
			$this->sync()->syncUpdate('src', $updates, self::BASE, 'bob');
			$this->fail('A locked source had its TOTP seed or passkeys changed');
		} catch (Throwable $e) {
			$this->assertInstanceOf($refusal, $e);
		}

		$this->assertSame([], $this->written);
		$this->assertNull($this->rows['src']->getTotp());
	}

	public function testASourceMadeReadOnlyBeforeTheSyncsLockRefusesAGroupMember(): void {
		$this->srcUnderLock = static fn (Secret $src) => $src->setReadOnly(true);

		try {
			$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob');
			$this->fail('A group member wrote a source that became read-only');
		} catch (ForbiddenException) {
		}

		$this->assertSame([], $this->written);
	}

	public function testASourceMadeUseOnlyBeforeTheSyncsLockRefusesAGroupMember(): void {
		$this->srcUnderLock = static fn (Secret $src) => $src->setUseOnly(true);

		try {
			$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob');
			$this->fail('A group member wrote a source that became use-only');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('A use-only copy cannot be changed', $e->getMessage());
		}

		$this->assertSame([], $this->written);
	}

	public function testTheOwnersSyncKeepsWorkingWithoutABase(): void {
		$this->assertSame(1, $this->sync()->syncUpdate('src', [['secretId' => 'src', 'key' => 'NEW']], '', 'alice'));
	}

	public function testAMemberWhoLeftTheGroupKeepsTheirCopyButNoWriteGrade(): void {
		// The leave cleanup failed: Bob's copy and its share row are still there.
		$this->groups['admin'] = ['mallory'];

		$context = $this->context()->writeContext('c-bob', 'bob');
		$this->assertSame('none', $context['effectiveGrade']);
		$this->assertNull($context['ownerCertificate']);

		$this->expectExceptionObject(new InvalidArgumentException('Not authorized to manage shares of this secret'));
		$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob');
	}

	public function testADirectRecipientKeepsEditingOnlyTheirOwnCopy(): void {
		$context = $this->context()->writeContext('c-dan', 'dan');
		$this->assertSame('none', $context['effectiveGrade']);
		$this->assertNull($context['ownerCertificate']);

		$this->expectExceptionObject(new InvalidArgumentException('Not authorized to manage shares of this secret'));
		$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'dan');
	}

	public function testAMemberWhoseCopyCameThroughADirectShareGetsTheWriteGrade(): void {
		$this->groups['admin'][] = 'dan';
		$this->audit->expects($this->once())->method('recordTeamWriteSync')
			->with('dan', $this->callback(static fn (Secret $s): bool => [$s->getId(), $s->getName()] === ['src', 'Router']), 'group-write sync');

		$this->assertSame('write', $this->context()->writeContext('c-dan', 'dan')['effectiveGrade']);
		$this->assertSame(3, $this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'dan'));
	}

	public function testACopyHolderWhoJoinsASharedGroupLaterSavesForEveryone(): void {
		// Dan's copy came through a direct share; later a group admin adds him to admin.
		$this->assertSame('none', $this->context()->writeContext('c-dan', 'dan')['effectiveGrade']);

		// Alice is told he can now change her secret, with nothing to approve.
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->once())->method('notify')
			->with(
				'group_member_gained_write',
				'alice',
				$this->callback(static fn (array $params): bool => $params['newMemberId'] === 'dan' && $params['groupId'] === 'admin'),
				'secret',
				'src'
			);
		$groupShares = $this->groupShareService(notifications: $notifications);
		$this->groups['admin'][] = 'dan';
		$this->assertSame(1, $groupShares->handleNewGroupMember('dan', 'admin'));

		$context = $this->context()->writeContext('c-dan', 'dan');
		$this->assertSame('write', $context['effectiveGrade']);
		$this->assertSame('OWNER-CERT', $context['ownerCertificate']);
	}

	public function testANewMemberWithoutACopyIsStillAskedToApprove(): void {
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->once())->method('notify')
			->with('group_member_added', 'alice', $this->anything(), 'secret', 'src');
		$this->groups['admin'][] = 'erin';

		$this->assertSame(1, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('erin', 'admin'));
	}

	public function testACopyHolderWhoJoinsAUseOnlyGroupShareTellsTheOwnerNothing(): void {
		// Joining gives Dan no write, and an approval would create nothing.
		$this->groupShares[0]->setUseOnly(true);
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->never())->method('notify');
		$this->groups['admin'][] = 'dan';

		$this->assertSame(0, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
		$this->assertSame('none', $this->context()->writeContext('c-dan', 'dan')['effectiveGrade']);
	}

	public function testAUseOnlyCopyHolderWhoJoinsASharedGroupTellsTheOwnerNothing(): void {
		$this->rows['c-dan']->setUseOnly(true);
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->never())->method('notify');
		$this->groups['admin'][] = 'dan';

		$this->assertSame(0, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
		$this->assertSame('none', $this->context()->writeContext('c-dan', 'dan')['effectiveGrade']);
	}

	public function testACopyHolderWhoAlreadySavesThroughAnotherGroupTellsTheOwner(): void {
		// The ops membership may have arrived in the same directory sync as this one.
		$this->groupShares[] = $this->groupShare(id: 'gs-ops', secretId: 'src', groupId: 'ops');
		$this->groups['ops'] = ['dan'];
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->once())->method('notify')
			->with(
				'group_member_gained_write',
				'alice',
				$this->callback(static fn (array $params): bool => $params['newMemberId'] === 'dan' && $params['groupId'] === 'admin'),
				'secret',
				'src'
			);
		$this->groups['admin'][] = 'dan';

		$this->assertSame(1, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
		$this->assertSame('write', $this->context()->writeContext('c-dan', 'dan')['effectiveGrade']);
	}

	public function testACopyHolderAddedToTwoSharedGroupsInOneSyncTellsTheOwnerForEach(): void {
		// A directory sync adds every membership before it announces the first.
		$this->groupShares[] = $this->groupShare(id: 'gs-ops', secretId: 'src', groupId: 'ops');
		$this->groups['ops'] = ['dan'];
		$this->groups['admin'][] = 'dan';
		$told = [];
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->exactly(2))->method('notify')->willReturnCallback(
			function (string $subject, string $recipientId, array $params) use (&$told): bool {
				$told[] = $subject.' '.$recipientId.' '.$params['groupId'];
				return true;
			}
		);
		$groupShares = $this->groupShareService(notifications: $notifications);

		$this->assertSame(1, $groupShares->handleNewGroupMember('dan', 'admin'));
		$this->assertSame(1, $groupShares->handleNewGroupMember('dan', 'ops'));
		$this->assertSame(['group_member_gained_write alice admin', 'group_member_gained_write alice ops'], $told);
	}

	public function testACopyHolderWhoSavesThroughAnotherGroupAndJoinsAUseOnlyGroupShareTellsTheOwnerNothing(): void {
		$this->groupShares[0]->setUseOnly(true);
		$this->groupShares[] = $this->groupShare(id: 'gs-ops', secretId: 'src', groupId: 'ops');
		$this->groups['ops'] = ['dan'];
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->never())->method('notify');
		$this->groups['admin'][] = 'dan';

		$this->assertSame(0, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
	}

	public function testACopyHolderInAGroupWhoseShareExpiredWhoJoinsASharedGroupTellsTheOwner(): void {
		$ops = $this->groupShare(id: 'gs-ops', secretId: 'src', groupId: 'ops');
		$ops->setExpiresAt(new DateTime('-1 minute'));
		$this->groupShares[] = $ops;
		$this->groups['ops'] = ['dan'];
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->once())->method('notify')
			->with('group_member_gained_write', 'alice', $this->anything(), 'secret', 'src');
		$this->groups['admin'][] = 'dan';

		$this->assertSame(1, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
	}

	public function testACopyHolderWhoJoinsAGroupWithAFullAndAUseOnlyShareTellsTheOwnerOnce(): void {
		$useOnly = $this->groupShare(id: 'gs-admin-use', secretId: 'src', groupId: 'admin');
		$useOnly->setUseOnly(true);
		$this->groupShares[] = $useOnly;
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->once())->method('notify')
			->with(
				'group_member_gained_write',
				'alice',
				$this->callback(static fn (array $params): bool => $params['groupShareId'] === 'gs-admin'),
				'secret',
				'src'
			);
		$this->groups['admin'][] = 'dan';

		$this->assertSame(1, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
	}

	public function testACopyHolderWhoJoinsAGroupWithTwoFullSharesOfTheSourceTellsTheOwner(): void {
		$this->groupShares[] = $this->groupShare(id: 'gs-admin-2', secretId: 'src', groupId: 'admin');
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->atLeastOnce())->method('notify')
			->with('group_member_gained_write', 'alice', $this->anything(), 'secret', 'src');
		$this->groups['admin'][] = 'dan';

		$this->assertGreaterThan(0, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
	}

	public function testATeamFolderWriterWithACopyWhoJoinsASharedGroupTellsTheOwnerNothing(): void {
		$this->teamGrades['dan'] = 'write';
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->never())->method('notify');
		$this->groups['admin'][] = 'dan';

		$this->assertSame(0, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
	}

	public function testADelegateWithACopyWhoJoinsASharedGroupTellsTheOwnerNothing(): void {
		$this->delegates[] = 'dan';
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->never())->method('notify');
		$this->groups['admin'][] = 'dan';

		$this->assertSame(0, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
	}

	public function testATeamFolderReaderWithACopyWhoJoinsASharedGroupTellsTheOwner(): void {
		$this->teamGrades['dan'] = 'read';
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->once())->method('notify')
			->with('group_member_gained_write', 'alice', $this->anything(), 'secret', 'src');
		$this->groups['admin'][] = 'dan';

		$this->assertSame(1, $this->groupShareService(notifications: $notifications)->handleNewGroupMember('dan', 'admin'));
	}

	private function groupShareService(NotificationService $notifications): GroupShareService {
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->method('findById')->willReturnCallback(
			fn (string $id): Secret => $this->rows[$id] ?? throw new DoesNotExistException('none')
		);
		$targets = $this->createMock(ShareTargetMapper::class);
		$targets->method('findBySourceSecretAndTargetUser')->willReturnCallback(
			fn (string $sourceId, string $userId): ShareTarget => $this->targetWhere(
				match: static fn (ShareTarget $t): bool => $t->getSourceSecretId() === $sourceId && $t->getTargetUserId() === $userId
			)
		);
		$targets->method('insert')->willReturnCallback(
			function (ShareTarget $target): ShareTarget {
				$this->targets[] = $target;
				return $target;
			}
		);
		$groupShares = $this->createMock(GroupShareMapper::class);
		$groupShares->method('findById')->willReturnCallback(
			fn (string $id): GroupShare => array_values(array_filter(
				$this->groupShares,
				static fn (GroupShare $share): bool => $share->getId() === $id
			))[0] ?? throw new DoesNotExistException('none')
		);
		$groupShares->method('findByGroup')->willReturnCallback(
			fn (string $groupId): array => array_values(array_filter(
				$this->groupShares,
				static fn (GroupShare $share): bool => $share->getGroupId() === $groupId
			))
		);

		[, $contexts, $auth] = $this->wire();

		return new GroupShareService(
			mapper: $groupShares,
			shareTargetMapper: $targets,
			bulkGrantMapper: $this->createStub(BulkGrantShareTargetMapper::class),
			secretMapper: $secrets,
			suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
			delegationMapper: $this->createStub(SecretDelegationMapper::class),
			groupManager: $this->createStub(IGroupManager::class),
			notificationService: $notifications,
			logger: $this->createStub(LoggerInterface::class),
			shareManager: $this->createStub(IShareManager::class),
			revocationService: $this->createStub(ShareRevocationService::class),
			auth: $auth,
			contexts: $contexts,
			rowJudge: $this->shareRowJudge(targets: $targets, secrets: $secrets),
			quarantineScan: $this->clearedQuarantineScan(),
		);
	}

	public function testAMemberWhoseCopyCameThroughATeamFolderGetsTheWriteGrade(): void {
		// Dan's copy came with his `read` membership of a team folder; he is in `admin` too.
		$this->targets[1]->setTeamFolderId('tf-1');
		$this->teamGrades['dan'] = 'read';
		$this->groups['admin'][] = 'dan';
		$this->audit->expects($this->once())->method('recordTeamWriteSync')
			->with('dan', $this->callback(static fn (Secret $s): bool => [$s->getId(), $s->getName()] === ['src', 'Router']), 'group-write sync');

		$this->assertSame('write', $this->context()->writeContext('c-dan', 'dan')['effectiveGrade']);
		$this->assertSame(3, $this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'dan'));
	}

	public function testAMemberWhoLeftOneGroupButIsStillInAnotherGetsTheWriteGrade(): void {
		// Bob's copy is tied to the admin share; the ops share reaches him too.
		$this->groupShares[] = $this->groupShare(id: 'gs-ops', secretId: 'src', groupId: 'ops');
		$this->groups = ['admin' => ['mallory'], 'ops' => ['bob']];

		$this->assertSame('write', $this->context()->writeContext('c-bob', 'bob')['effectiveGrade']);
	}

	public function testADirectCopyCarryingAnotherSecretsGroupShareIdGivesNone(): void {
		$this->targets[1]->setGroupShareId('gs-other');
		$this->groups['staff'] = ['dan'];

		$this->assertSame('none', $this->context()->writeContext('c-dan', 'dan')['effectiveGrade']);

		$this->expectExceptionObject(new InvalidArgumentException('Not authorized to manage shares of this secret'));
		$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'dan');
	}

	public function testARevokedGroupShareGivesNone(): void {
		// The revoke removed the group share; Bob's copy is still there.
		$this->groupShares = [];

		$this->assertSame('none', $this->context()->writeContext('c-bob', 'bob')['effectiveGrade']);

		$this->expectExceptionObject(new InvalidArgumentException('Not authorized to manage shares of this secret'));
		$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'bob');
	}

	public function testAnExpiredGroupShareGivesNone(): void {
		$this->groupShares[0]->setExpiresAt(new DateTime('-1 minute'));

		$this->assertSame('none', $this->context()->writeContext('c-bob', 'bob')['effectiveGrade']);
	}

	public function testAFullDirectSharePlusAUseOnlyGroupShareGivesNone(): void {
		// Dan's direct share is full, so his copy is not use-only.
		$this->groupShares[0]->setUseOnly(true);
		$this->groups['admin'][] = 'dan';

		$this->assertSame('none', $this->context()->writeContext('c-dan', 'dan')['effectiveGrade']);

		$this->expectExceptionObject(new InvalidArgumentException('Not authorized to manage shares of this secret'));
		$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'dan');
	}

	public function testAMemberOfAUseOnlyAndAFullGroupShareGetsTheWriteGrade(): void {
		$this->groupShares[0]->setUseOnly(true);
		$this->groupShares[] = $this->groupShare(id: 'gs-ops', secretId: 'src', groupId: 'ops');
		$this->groups['ops'] = ['bob'];

		$this->assertSame('write', $this->context()->writeContext('c-bob', 'bob')['effectiveGrade']);
	}

	public function testATeamReadMemberWithAUseOnlyGroupShareGetsRead(): void {
		// Bob's team `read` membership lifts the use-only flag of his copy.
		$this->groupShares[0]->setUseOnly(true);
		$this->teamGrades['bob'] = 'read';

		$this->assertSame('read', $this->context()->writeContext('c-bob', 'bob')['effectiveGrade']);
	}

	/**
	 * A team folder member with only the read grade cannot push a value
	 * update to the copies: the sync is refused and nothing is written
	 * (folder-permission-grades, "Read-grade member cannot write").
	 *
	 * @return void
	 */
	public function testATeamReadMemberCannotSyncAValueUpdate(): void {
		$this->teamGrades['tina'] = 'read';

		try {
			$this->sync()->syncUpdate('src', $this->everyRow(), self::BASE, 'tina');
			$this->fail('A read-grade member pushed a value update to the copies');
		} catch (InvalidArgumentException $refused) {
			$this->assertSame('Not authorized to manage shares of this secret', $refused->getMessage());
		}

		$this->assertSame([], $this->written);
	}

	public function testATeamReadMemberStillGetsRead(): void {
		$this->teamGrades['tina'] = 'read';

		$context = $this->context()->writeContext('src', 'tina');
		$this->assertSame('read', $context['effectiveGrade']);
		$this->assertNull($context['ownerCertificate']);
	}

	public function testATeamReadMemberInTheGroupWithACopyGetsWrite(): void {
		$this->teamGrades['bob'] = 'read';

		$context = $this->context()->writeContext('c-bob', 'bob');
		$this->assertSame('write', $context['effectiveGrade']);
		$this->assertSame('OWNER-CERT', $context['ownerCertificate']);
	}

	public function testAUseOnlyGroupCopyGivesNoWriteGrade(): void {
		$this->rows['c-bob']->setUseOnly(true);

		$this->assertSame('none', $this->context()->writeContext('c-bob', 'bob')['effectiveGrade']);
	}

	public function testAGroupCopyWhoseAccessEndedIsAnsweredAsAnUnknownSecret(): void {
		$this->rows['c-bob']->setAccessExpiresAt(new DateTime('-1 minute'));

		$this->expectExceptionObject(new InvalidArgumentException('Secret not found'));
		$this->context()->writeContext('c-bob', 'bob');
	}

	public function testACopyWithTwoShareRowsIsAnsweredAsAnUnknownSecret(): void {
		$this->targets[] = $this->target(copyId: 'c-bob', userId: 'bob', groupShareId: null);

		// Even the owner, who reaches the source, gets the answer of an unknown id.
		$this->expectExceptionObject(new InvalidArgumentException('Secret not found'));
		$this->context()->writeContext('c-bob', 'alice');
	}

	public function testTheHolderOfACopyWithTwoShareRowsGetsNoneForTheirOwnRow(): void {
		$this->targets[] = $this->target(copyId: 'c-bob', userId: 'bob', groupShareId: null);

		$this->assertSame(self::OWN_ROW_ONLY, $this->context()->writeContext('c-bob', 'bob'));
	}

	public function testAHolderWithTwoShareRowsForTheSourceGetsNoneForTheirOwnRow(): void {
		// A second share to Bob, raced past the first, made him a second copy.
		$this->addRow(id: 'c-bob-2', owner: 'bob');
		$this->targets[] = $this->target(copyId: 'c-bob-2', userId: 'bob', groupShareId: null);

		$this->assertSame(self::OWN_ROW_ONLY, $this->context()->writeContext('c-bob', 'bob'));
	}

	public function testAnOwnRowBehindAShareRowKeyedToSomeoneElseGetsNoneAndNoSource(): void {
		// Erin's own secret was named as Frank's copy of Alice's secret.
		$this->addRow(id: 'e-own', owner: 'erin');
		$this->targets[] = $this->target(copyId: 'e-own', userId: 'frank', groupShareId: null);

		$this->assertSame(self::OWN_ROW_ONLY, $this->context()->writeContext('e-own', 'erin'));
	}

	public function testASharedSourceBehindAShareRowKeyedToSomeoneElseIsAnsweredAsAnUnknownSecret(): void {
		// Alice's `src` was named as Frank's copy of Erin's secret; saving it alone would skip Bob's and Dan's copies.
		$this->addRow(id: 'e-src', owner: 'erin');
		$planted = $this->target(copyId: 'src', userId: 'frank', groupShareId: null);
		$planted->setSourceSecretId('e-src');
		$this->targets[] = $planted;

		$this->expectExceptionObject(new InvalidArgumentException('Secret not found'));
		$this->context()->writeContext('src', 'alice');
	}

	public function testSomeoneElsesRowBehindAShareRowKeyedToAnotherUserIsAnsweredAsAnUnknownSecret(): void {
		$this->addRow(id: 'e-own', owner: 'erin');
		$this->targets[] = $this->target(copyId: 'e-own', userId: 'frank', groupShareId: null);

		$this->expectExceptionObject(new InvalidArgumentException('Secret not found'));
		$this->context()->writeContext('e-own', 'mallory');
	}

	public function testACallerWithoutAccessIsAnsweredAsAnUnknownSecret(): void {
		$this->expectExceptionObject(new InvalidArgumentException('Secret not found'));
		$this->context()->writeContext('src', 'eve');
	}

	public function testKnowingAGroupCopysIdGivesNoAnswer(): void {
		// Mallory is in the group but holds no copy; Bob's copy id is all she has.
		$this->expectExceptionObject(new InvalidArgumentException('Secret not found'));
		$this->context()->writeContext('c-bob', 'mallory');
	}

	public function testTheOwnerStillGetsTheOwnerGradeThroughAnyCopy(): void {
		$context = $this->context()->writeContext('c-bob', 'alice');

		$this->assertSame('owner', $context['effectiveGrade']);
		$this->assertSame('OWNER-CERT', $context['ownerCertificate']);
	}
}
