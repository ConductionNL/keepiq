<?php

/**
 * Unit tests for TeamFolderContributionService (admin-vault-policies §4.2),
 * with the REAL grade resolver, membership resolver and share service over
 * mocked mappers.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\BulkGrantShareTargetMapper;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\NotificationService;
use OCA\Keepiq\Service\RecipientSecretCopyService;
use OCA\Keepiq\Service\PartnerShareRevoker;
use OCA\Keepiq\Service\RecipientSecretCopyFactory;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\TeamFolderContributionService;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\TeamFolderShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Team folder Ops (owner iris): hank write, jack read; lee is no member.
 */
#[AllowMockObjectsWithoutExpectations]
class TeamFolderContributionServiceTest extends TestCase {
	use ShareRowJudgeFixture;

	/** @var array<int,Secret> */
	private array $inserted = [];

	/** @var array<int,AuditEvent> */
	private array $events = [];

	private TeamFolderContributionService $service;

	/**
	 * Wire the real collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$teamFolder = new TeamFolder();
		$teamFolder->setId('tf-ops');
		$teamFolder->setFolderId('folder-ops');
		$teamFolder->setOwnerId('iris');
		$mapper = $this->createStub(TeamFolderMapper::class);
		$mapper->method('findById')->willReturn($teamFolder);
		$mapper->method('findByFolder')->willReturnCallback(
			static fn (string $id) => ($id === 'folder-ops' ? $teamFolder : throw new DoesNotExistException(''))
		);

		$members = [];
		foreach (['hank' => 'write', 'jack' => 'read'] as $uid => $grade) {
			$member = new TeamFolderMember();
			$member->setTeamFolderId('tf-ops');
			$member->setMemberType('user');
			$member->setMemberId($uid);
			$member->setGrade($grade);
			$members[] = $member;
		}
		$memberMapper = $this->createStub(TeamFolderMemberMapper::class);
		$memberMapper->method('findByTeamFolder')->willReturn($members);
		$memberMapper->method('findUserMemberships')->willReturnCallback(
			static fn (string $uid): array => array_values(array_filter($members, static fn ($m) => $m->getMemberId() === $uid))
		);
		$memberMapper->method('findGroupMemberships')->willReturn([]);

		$folder = new Folder();
		$folder->setId('folder-ops');
		$folder->setName('Ops');
		$folder->setParentId(null);
		$folderMapper = $this->createStub(FolderMapper::class);
		$folderMapper->method('findById')->willReturn($folder);
		$folderMapper->method('getSubtreeIds')->willReturn(['folder-ops', 'folder-ops-sub']);

		$secretMapper = $this->createStub(SecretMapper::class);
		$secretMapper->method('insert')->willReturnCallback(function (Secret $secret) {
			$this->inserted[] = $secret;
			return $secret;
		});
		$secretMapper->method('findById')->willReturnCallback(
			fn (string $id) => (array_values(array_filter($this->inserted, static fn ($s) => $s->getId() === $id))[0]
				?? throw new DoesNotExistException(''))
		);

		$suite = new EncryptionSuite();
		$suite->setId('suite');
		$suite->setCertificate('CERT');
		$suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$userManager = $this->createStub(IUserManager::class);
		$userManager->method('get')->willReturnCallback(function (string $uid) {
			$user = $this->createMock(IUser::class);
			$user->method('isEnabled')->willReturn(true);
			return $user;
		});
		$groupManager = $this->createStub(IGroupManager::class);
		$groupManager->method('getUserGroupIds')->willReturn([]);

		$shareTargetMapper = $this->createStub(ShareTargetMapper::class);
		$shareTargetMapper->method('findBySourceSecretAndTargetUser')->willThrowException(new DoesNotExistException(''));
		$shareTargetMapper->method('insert')->willReturnArgument(0);

		$typeService = $this->createStub(SecretTypeService::class);
		$typeService->method('resolveTypeForSecret')->willReturn('type-login');

		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			if ($event instanceof AuditEvent) {
				$this->events[] = $event;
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

		$this->service = new TeamFolderContributionService(
			teamFolderMapper: $mapper,
			folderMapper: $folderMapper,
			queries: new TeamFolderQueryService(
				mapper: $mapper,
				memberMapper: $memberMapper,
				folderMapper: $folderMapper,
				secretMapper: $secretMapper,
				groupManager: $groupManager,
				memberships: $memberships,
				subAdmin: $this->createStub(\OCP\Group\ISubAdmin::class),
			),
			memberships: $memberships,
			shares: new TeamFolderShareService(
				shareTargetMapper: $shareTargetMapper,
				bulkGrantMapper: $this->createStub(BulkGrantShareTargetMapper::class),
				copies: new RecipientSecretCopyService(
					secretMapper: $secretMapper,
					copies: new RecipientSecretCopyFactory(secretMapper: $secretMapper, suiteMapper: $suiteMapper, typeService: $typeService),
					partnerShares: $this->createStub(PartnerShareRevoker::class),
				),
				notificationService: $this->createStub(NotificationService::class),
				db: $this->createStub(IDBConnection::class),
				logger: $this->createStub(\Psr\Log\LoggerInterface::class),
				rowJudge: $this->shareRowJudge(targets: $shareTargetMapper)),
			secretMapper: $secretMapper,
			suiteMapper: $suiteMapper,
			typeService: $typeService,
			eventDispatcher: $dispatcher,
		);
	}//end setUp()

	/**
	 * The request a member's browser sends.
	 *
	 * @param array<int,string> $copyFor Members the browser encrypted for
	 *
	 * @return array<string,mixed>
	 */
	private function request(array $copyFor = ['hank', 'jack']): array {
		return [
			'name' => 'db-root',
			'key' => 'RSA-FOR-IRIS',
			'copies' => array_map(
				static fn (string $uid): array => ['targetUserId' => $uid, 'encryptedKey' => 'RSA-FOR-' . $uid],
				$copyFor
			),
		];
	}//end request()

	/**
	 * Scenario "Member saves a work login into the team folder".
	 *
	 * @return void
	 */
	public function testWriteMemberContributes(): void {
		$result = $this->service->contribute(teamFolderId: 'tf-ops', data: $this->request(), userId: 'hank');

		$owner = $this->inserted[0];
		$this->assertSame('iris', $owner->getOwnerId());
		$this->assertSame('folder-ops', $owner->getFolderId());
		$this->assertSame('RSA-FOR-IRIS', $owner->getKey());
		$this->assertSame(2, $result['copies']);
		$this->assertSame([], $result['skipped']);
		$copies = array_slice($this->inserted, 1);
		$this->assertSame(['hank', 'jack'], array_map(static fn ($c) => $c->getOwnerId(), $copies));
		$this->assertSame(['RSA-FOR-hank', 'RSA-FOR-jack'], array_map(static fn ($c) => $c->getKey(), $copies));

		$this->assertCount(1, $this->events);
		$this->assertSame(AuditEventTypes::SECRET_CREATED, $this->events[0]->getEventType());
		$this->assertSame('hank', $this->events[0]->getActorId());
	}//end testWriteMemberContributes()

	/**
	 * The owner row carries every field the member sent, empty optional ones
	 * as null, the owner's suite and the resolved type; the audit event names
	 * the type and the folder.
	 *
	 * @return void
	 */
	public function testTheOwnerRowAndItsAuditEvent(): void {
		$data = $this->request();
		$data['name']             = '  db-root  ';
		$data['url']              = 'https://db';
		$data['login']            = '';
		$data['additionalFields'] = 'RSA-EXTRA';
		$data['folderId']         = 'folder-ops';
		$this->service->contribute(teamFolderId: 'tf-ops', data: $data, userId: 'hank');

		$owner = $this->inserted[0];
		$this->assertSame(
			[
				'name'             => 'db-root',
				'url'              => 'https://db',
				'typeId'           => 'type-login',
				'folderId'         => 'folder-ops',
				'key'              => 'RSA-FOR-IRIS',
				'login'            => null,
				'additionalFields' => 'RSA-EXTRA',
				'totp'             => null,
				'passkeys'         => null,
				'suite'            => 'suite',
				'ownerType'        => 'user',
				'ownerId'          => 'iris',
			],
			[
				'name'             => $owner->getName(),
				'url'              => $owner->getUrl(),
				'typeId'           => $owner->getTypeId(),
				'folderId'         => $owner->getFolderId(),
				'key'              => $owner->getKey(),
				'login'            => $owner->getLogin(),
				'additionalFields' => $owner->getAdditionalFields(),
				'totp'             => $owner->getTotp(),
				'passkeys'         => $owner->getPasskeys(),
				'suite'            => $owner->getEncryptionSuiteId(),
				'ownerType'        => $owner->getOwnerType(),
				'ownerId'          => $owner->getOwnerId(),
			]
		);
		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string)$owner->getId());
		$this->assertNotNull($owner->getCreatedAt());
		$this->assertEquals($owner->getCreatedAt(), $owner->getUpdatedAt());
		$this->assertEquals($owner->getCreatedAt(), $owner->getKeyUpdatedAt());
		$this->assertSame('secret', $this->events[0]->getObjectType());
		$this->assertSame($owner->getId(), $this->events[0]->getObjectId());
		$this->assertSame('db-root', $this->events[0]->getObjectName());
		$this->assertSame(['typeId' => 'type-login', 'folderId' => 'folder-ops'], $this->events[0]->getMetadata());
	}//end testTheOwnerRowAndItsAuditEvent()

	/**
	 * A contribution without a name or a key stores nothing.
	 *
	 * @return void
	 */
	public function testANamelessOrKeylessContributionStoresNothing(): void {
		foreach (['name' => '   ', 'key' => ''] as $field => $value) {
			$data         = $this->request();
			$data[$field] = $value;
			try {
				$this->service->contribute(teamFolderId: 'tf-ops', data: $data, userId: 'hank');
				$this->fail('A contribution without a '.$field.' was stored');
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('A secret requires a name and a key', $e->getMessage());
			}
		}

		$this->assertSame([], $this->inserted);
		$this->assertSame([], $this->events);
	}//end testANamelessOrKeylessContributionStoresNothing()

	/**
	 * The owner row a contribution stores: every column it sets and the value it takes.
	 *
	 * @return void
	 */
	public function testTheOwnerRowCarriesEveryContributedField(): void {
		$data = $this->request();
		$data['name'] = '  db-root  ';
		$data['url'] = '';
		$data['login'] = 'LOGIN';
		$data['additionalFields'] = 'FIELDS';
		$this->service->contribute(teamFolderId: 'tf-ops', data: $data, userId: 'hank');

		$owner = $this->inserted[0];
		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $owner->getId());
		$this->assertSame('db-root', $owner->getName());
		$this->assertNull($owner->getUrl());
		$this->assertSame('type-login', $owner->getTypeId());
		$this->assertSame('LOGIN', $owner->getLogin());
		$this->assertSame('FIELDS', $owner->getAdditionalFields());
		$this->assertNull($owner->getTotp());
		$this->assertNull($owner->getPasskeys());
		$this->assertSame('suite', $owner->getEncryptionSuiteId());
		$this->assertSame('user', $owner->getOwnerType());
		$this->assertSame($owner->getCreatedAt(), $owner->getUpdatedAt());
		$this->assertSame($owner->getCreatedAt(), $owner->getKeyUpdatedAt());
		$fields = array_keys($owner->getUpdatedFields());
		sort($fields);
		$this->assertSame(
			['additionalFields', 'createdAt', 'encryptionSuiteId', 'folderId', 'id', 'key', 'keyUpdatedAt', 'login', 'name', 'ownerId', 'ownerType', 'typeId', 'updatedAt'],
			$fields
		);
	}//end testTheOwnerRowCarriesEveryContributedField()

	/**
	 * The TOTP seed and passkeys land on the owner row and on each member's
	 * copy; an older client that leaves them out stores none.
	 *
	 * @return void
	 */
	public function testTheTotpAndPasskeysReachTheOwnerRowAndEveryCopy(): void {
		$data = $this->request();
		$data['totp'] = 'TOTP-FOR-IRIS';
		$data['passkeys'] = 'PASSKEYS-FOR-IRIS';
		$data['copies'][0] += ['encryptedTotp' => 'TOTP-FOR-hank', 'encryptedPasskeys' => 'PASSKEYS-FOR-hank'];
		$data['copies'][1] += ['encryptedTotp' => 'TOTP-FOR-jack', 'encryptedPasskeys' => 'PASSKEYS-FOR-jack'];

		$this->service->contribute(teamFolderId: 'tf-ops', data: $data, userId: 'hank');

		$this->assertSame(
			[
				['TOTP-FOR-IRIS', 'PASSKEYS-FOR-IRIS'],
				['TOTP-FOR-hank', 'PASSKEYS-FOR-hank'],
				['TOTP-FOR-jack', 'PASSKEYS-FOR-jack'],
			],
			array_map(static fn ($s): array => [$s->getTotp(), $s->getPasskeys()], $this->inserted)
		);

		$this->inserted = [];
		$this->service->contribute(teamFolderId: 'tf-ops', data: $this->request(), userId: 'hank');
		$this->assertSame(
			[[null, null], [null, null], [null, null]],
			array_map(static fn ($s): array => [$s->getTotp(), $s->getPasskeys()], $this->inserted)
		);
	}//end testTheTotpAndPasskeysReachTheOwnerRowAndEveryCopy()

	/**
	 * A member copy without a field the owner row holds would leave that member without it:
	 * refused before anything is stored.
	 *
	 * @return void
	 */
	public function testAMemberCopyWithoutTheOwnersTotpOrPasskeysIsRefused(): void {
		$data = $this->request();
		$data['totp'] = 'TOTP-FOR-IRIS';
		$data['passkeys'] = 'PASSKEYS-FOR-IRIS';
		$data['copies'][0] += ['encryptedTotp' => 'TOTP-FOR-hank', 'encryptedPasskeys' => 'PASSKEYS-FOR-hank'];

		foreach ([[], ['encryptedTotp' => 'TOTP-FOR-jack', 'encryptedPasskeys' => null], ['encryptedTotp' => '']] as $jack) {
			$attempt = $data;
			$attempt['copies'][1] += $jack;
			try {
				$this->service->contribute(teamFolderId: 'tf-ops', data: $attempt, userId: 'hank');
				$this->fail('A member copy without the owner\'s fields was accepted');
			} catch (InvalidArgumentException $exception) {
				$this->assertStringStartsWith('Every member copy must carry', $exception->getMessage());
			}
		}

		$this->assertSame([], $this->inserted);
		$this->assertSame([], $this->events);
	}//end testAMemberCopyWithoutTheOwnersTotpOrPasskeysIsRefused()

	/**
	 * A member copy that carries a TOTP seed or passkeys the owner row does
	 * not hold would show that member a value the owner does not have:
	 * refused before anything is stored.
	 *
	 * @return void
	 */
	public function testAMemberCopyWithATotpOrPasskeysTheOwnerLacksIsRefused(): void {
		foreach (['encryptedTotp' => 'TOTP-FOR-jack', 'encryptedPasskeys' => 'PASSKEYS-FOR-jack'] as $field => $value) {
			$attempt = $this->request();
			$attempt['copies'][1][$field] = $value;
			try {
				$this->service->contribute(teamFolderId: 'tf-ops', data: $attempt, userId: 'hank');
				$this->fail('A member copy with '.$field.' the owner lacks was accepted');
			} catch (InvalidArgumentException $exception) {
				$this->assertStringStartsWith('Every member copy must carry', $exception->getMessage());
			}
		}

		$this->assertSame([], $this->inserted);
		$this->assertSame([], $this->events);
	}//end testAMemberCopyWithATotpOrPasskeysTheOwnerLacksIsRefused()

	/**
	 * Scenario "Read-grade member is refused", and a non-member: nothing stored.
	 *
	 * @return void
	 */
	public function testReadMemberAndNonMemberAreRefused(): void {
		foreach (['jack', 'lee'] as $uid) {
			try {
				$this->service->contribute(teamFolderId: 'tf-ops', data: $this->request(), userId: $uid);
				$this->fail($uid . ' contributed');
			} catch (ForbiddenException) {
				$this->addToAssertionCount(1);
			}
		}

		$this->assertSame([], $this->inserted);
	}//end testReadMemberAndNonMemberAreRefused()

	/**
	 * A copy for someone who is not a member is dropped.
	 *
	 * @return void
	 */
	public function testCopyForANonMemberIsDropped(): void {
		$result = $this->service->contribute(teamFolderId: 'tf-ops', data: $this->request(copyFor: ['hank', 'lee']), userId: 'hank');

		$this->assertSame(1, $result['copies']);
		$this->assertNotContains('lee', array_map(static fn ($s) => $s->getOwnerId(), $this->inserted));
	}//end testCopyForANonMemberIsDropped()

	/**
	 * A target folder outside the team folder is refused.
	 *
	 * @return void
	 */
	public function testFolderOutsideTheTeamFolderIsRefused(): void {
		$this->expectException(NotFoundException::class);
		$this->service->contribute(
			teamFolderId: 'tf-ops',
			data: ['folderId' => 'elsewhere'] + $this->request(),
			userId: 'hank'
		);
	}//end testFolderOutsideTheTeamFolderIsRefused()

	/**
	 * §4.3: hank may contribute to Ops, jack (read) and lee (no member) may not.
	 *
	 * @return void
	 */
	public function testContributableListsOnlyWriteFolders(): void {
		$this->assertSame(
			[['teamFolderId' => 'tf-ops', 'folderId' => 'folder-ops', 'folderName' => 'Ops']],
			$this->service->contributable(userId: 'hank')
		);
		$this->assertSame([], $this->service->contributable(userId: 'jack'));
		$this->assertSame([], $this->service->contributable(userId: 'lee'));
	}//end testContributableListsOnlyWriteFolders()

	/**
	 * §4.3: the context hands hank the owner and member certificates, and
	 * refuses jack.
	 *
	 * @return void
	 */
	public function testContextIsForWriteMembersOnly(): void {
		$context = $this->service->context(teamFolderId: 'tf-ops', userId: 'hank');

		$this->assertSame('CERT', $context['ownerCertificate']);
		$this->assertSame(['hank', 'jack'], array_column($context['recipients'], 'userId'));

		$this->expectException(ForbiddenException::class);
		$this->service->context(teamFolderId: 'tf-ops', userId: 'jack');
	}//end testContextIsForWriteMembersOnly()
}//end class
