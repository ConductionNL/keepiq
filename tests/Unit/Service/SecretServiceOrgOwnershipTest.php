<?php

/**
 * Team folder ownership policy on every secret write path
 * (admin-vault-policies §4.1): create, move and import, through the REAL
 * OrgOwnershipGuard, TeamFolderQueryService and FolderOwnershipGuard over
 * mocked mappers.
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

use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretType;
use OCA\Keepiq\Db\SecretTypeMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMemberMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Exception\PolicyViolationException;
use OCA\Keepiq\Service\FolderOwnershipGuard;
use OCA\Keepiq\Service\FolderService;
use OCA\Keepiq\Service\ImportService;
use OCA\Keepiq\Service\LinkShareService;
use OCA\Keepiq\Service\MigrationService;
use OCA\Keepiq\Service\OrgOwnershipGuard;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\VaultPolicyService;
use OCA\Keepiq\Service\ShareSaveRequiredGuard;
use OCA\Keepiq\Service\ViewOnlyCopyGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCA\Keepiq\Service\TeamFolderSecretExit;
use OCA\Keepiq\Service\TeamFolderShareService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use OCA\Keepiq\Tests\Support\ShareRowJudgeFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * gina owns folder Private (personal) and folder Team (a team folder she
 * owns) with a child Team/Sub.
 */
#[AllowMockObjectsWithoutExpectations]
class SecretServiceOrgOwnershipTest extends TestCase {
	use ShareRowJudgeFixture;

	private bool $policyOn = true;

	private string $nextType = 'type-login';

	private SecretMapper&MockObject $mapper;

	private SecretService $service;

	private OrgOwnershipGuard $findingsGuard;

	private TeamFolderShareService&MockObject $folderShares;

	/**
	 * Wire the real guards.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(SecretMapper::class);
		$this->mapper->method('insert')->willReturnArgument(0);
		$this->mapper->method('update')->willReturnArgument(0);

		$suite = new EncryptionSuite();
		$suite->setId('suite-1');
		$suite->setStatus('active');
		$suiteMapper = $this->createStub(EncryptionSuiteMapper::class);
		$suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$typeService = $this->createStub(SecretTypeService::class);
		$typeService->method('resolveTypeForSecret')->willReturnCallback(
			fn ($typeId): string => ($typeId ?? $this->nextType)
		);
		$migrationService = $this->createStub(MigrationService::class);
		$migrationService->method('isWriteLocked')->willReturn(false);

		$folders = [
			'private' => $this->folder(id: 'private', parent: null),
			'team' => $this->folder(id: 'team', parent: null),
			'sub' => $this->folder(id: 'sub', parent: 'team'),
		];
		$folderMapper = $this->createStub(FolderMapper::class);
		$folderMapper->method('findById')->willReturnCallback(
			static fn (string $id) => ($folders[$id] ?? throw new DoesNotExistException(''))
		);

		$teamFolder = new TeamFolder();
		$teamFolder->setId('tf-team');
		$teamFolder->setFolderId('team');
		$teamFolder->setOwnerId('gina');
		$teamFolderMapper = $this->createStub(TeamFolderMapper::class);
		$teamFolderMapper->method('findByFolder')->willReturnCallback(
			static fn (string $id) => ($id === 'team' ? $teamFolder : throw new DoesNotExistException(''))
		);

		$typeMapper = $this->createStub(SecretTypeMapper::class);
		$typeMapper->method('findById')->willReturnCallback(static function (string $id): SecretType {
			$type = new SecretType();
			$type->setName(substr($id, 5));
			return $type;
		});

		$policies = $this->createStub(VaultPolicyService::class);
		$policies->method('appliesTo')->willReturnCallback(fn (): bool => $this->policyOn);
		$policies->method('ownershipTypes')->willReturn(['login', 'api_key', 'database']);

		$memberMapper = $this->createStub(TeamFolderMemberMapper::class);
		$groupManager = $this->createStub(IGroupManager::class);
		$queries = new TeamFolderQueryService(
			mapper: $teamFolderMapper,
			memberMapper: $memberMapper,
			folderMapper: $folderMapper,
			secretMapper: $this->mapper,
			groupManager: $groupManager,
			memberships: $this->createStub(TeamFolderMembershipResolver::class),
			subAdmin: $this->createStub(\OCP\Group\ISubAdmin::class),
		);

		$this->service = new SecretService(
			mapper: $this->mapper,
			typeService: $typeService,
			suiteMapper: $suiteMapper,
			migrationService: $migrationService,
			linkShareService: $this->createStub(LinkShareService::class),
			logger: $this->createStub(LoggerInterface::class),
			db: $this->createStub(\OCP\IDBConnection::class),
			viewOnlyCopies: $this->createStub(ViewOnlyCopyGuard::class),
			shareSaveRequired: $this->createStub(ShareSaveRequiredGuard::class),
			auditEvents: new AuditEventFactory(),
			folderOwnership: new FolderOwnershipGuard(
				mapper: $folderMapper,
				teamFolderExit: new TeamFolderSecretExit(queries: $queries, shares: ($this->folderShares = $this->createMock(TeamFolderShareService::class))),
			),
			orgOwnership: new OrgOwnershipGuard(policies: $policies, teamFolders: $queries, typeMapper: $typeMapper, rowJudge: $this->shareRowJudge()),
		);

		$shareTargetMapper = $this->createStub(\OCA\Keepiq\Db\ShareTargetMapper::class);
		$shareTargetMapper->method('findByRecipientSecret')->willReturnCallback(
			static function (string $id): \OCA\Keepiq\Db\ShareTarget {
				if ($id !== 'copy-from-iris') {
					throw new DoesNotExistException('');
				}

				// A real row: gina, its target, holds the copy it names.
				$row = new \OCA\Keepiq\Db\ShareTarget();
				$row->setTargetUserId('gina');
				$row->setSecretId('copy-from-iris');
				return $row;
			}
		);
		$this->findingsGuard = new OrgOwnershipGuard(
			policies: $policies,
			teamFolders: $queries,
			typeMapper: $typeMapper,
			secretMapper: $this->mapper,
			rowJudge: $this->shareRowJudge(targets: $shareTargetMapper, secrets: $this->mapper),
		);
	}//end setUp()

	/**
	 * A folder gina owns.
	 *
	 * @param string $id The folder id
	 * @param string|null $parent The parent id
	 *
	 * @return Folder
	 */
	private function folder(string $id, ?string $parent): Folder {
		$folder = new Folder();
		$folder->setId($id);
		$folder->setName($id);
		$folder->setOwnerType('user');
		$folder->setOwnerId('gina');
		$folder->setParentId($parent);
		return $folder;
	}//end folder()

	/**
	 * A create payload.
	 *
	 * @param string $type The type id
	 * @param string|null $folderId The folder
	 *
	 * @return array<string,mixed>
	 */
	private function payload(string $type, ?string $folderId): array {
		return ['name' => 'Bank', 'key' => 'CIPHER', 'typeId' => $type, 'folderId' => $folderId];
	}//end payload()

	/**
	 * Scenario "Personal login refused": 403 code, nothing stored.
	 *
	 * @return void
	 */
	public function testPersonalLoginIsRefused(): void {
		$this->mapper->expects($this->never())->method('insert');

		foreach (['private', null] as $folderId) {
			try {
				$this->service->create($this->payload(type: 'type-login', folderId: $folderId), 'gina');
				$this->fail('A personal login was stored');
			} catch (PolicyViolationException $e) {
				$this->assertSame('org_ownership_required', $e->policyCode);
			}
		}
	}//end testPersonalLoginIsRefused()

	/**
	 * Scenario "Exempt type stays personal".
	 *
	 * @return void
	 */
	public function testExemptTypeStaysPersonal(): void {
		$secret = $this->service->create($this->payload(type: 'type-card', folderId: 'private'), 'gina');

		$this->assertSame('private', $secret->getFolderId());
	}//end testExemptTypeStaysPersonal()

	/**
	 * A login in (a subfolder of) an owned team folder is fine.
	 *
	 * @return void
	 */
	public function testLoginInOwnedTeamFolderIsStored(): void {
		$this->assertSame('sub', $this->service->create($this->payload(type: 'type-login', folderId: 'sub'), 'gina')->getFolderId());
	}//end testLoginInOwnedTeamFolderIsStored()

	/**
	 * Moving a login out of the team folder is refused; nothing is written.
	 *
	 * @return void
	 */
	public function testMovingALoginOutIsRefused(): void {
		$secret = new Secret();
		$secret->setId('s1');
		$secret->setName('Bank');
		$secret->setOwnerType('user');
		$secret->setOwnerId('gina');
		$secret->setTypeId('type-login');
		$secret->setFolderId('team');
		$this->mapper->method('findById')->willReturn($secret);
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(PolicyViolationException::class);
		$this->service->update('s1', ['folderId' => 'private'], 'gina');
	}//end testMovingALoginOutIsRefused()

	/**
	 * A move the policy refuses keeps the team folder's copies: the revoke runs only after the write.
	 *
	 * @return void
	 */
	public function testARefusedMoveRevokesNoCopy(): void {
		$this->mapper->method('findById')->willReturn($this->loginIn(folderId: 'team'));
		$this->folderShares->expects($this->never())->method('revokeForSecretLeaving');

		$this->expectException(PolicyViolationException::class);
		$this->service->update('s1', ['folderId' => 'private'], 'gina');
	}//end testARefusedMoveRevokesNoCopy()

	/**
	 * An allowed move out of the team folder revokes its copies once the row is written;
	 * a move into its own subfolder revokes none.
	 *
	 * @return void
	 */
	public function testAStoredMoveOutRevokesTheCopiesAfterTheWrite(): void {
		$this->policyOn = false;
		$order = [];
		$this->mapper->method('findById')->willReturn($this->loginIn(folderId: 'team'));
		$this->mapper->method('update')->willReturnCallback(static function (Secret $secret) use (&$order): Secret {
			$order[] = 'write';
			return $secret;
		});
		$this->folderShares->expects($this->once())->method('revokeForSecretLeaving')->with('tf-team', 's1')
			->willReturnCallback(static function () use (&$order): int {
				$order[] = 'revoke';
				return 1;
			});

		$this->service->update('s1', ['folderId' => 'private'], 'gina');

		$this->assertSame(['write', 'revoke'], array_values(array_unique($order)));
	}//end testAStoredMoveOutRevokesTheCopiesAfterTheWrite()

	/**
	 * A move into a subfolder of the same team folder revokes nothing.
	 *
	 * @return void
	 */
	public function testAMoveIntoTheTeamFoldersOwnSubfolderRevokesNothing(): void {
		$this->mapper->method('findById')->willReturn($this->loginIn(folderId: 'team'));
		$this->folderShares->expects($this->never())->method('revokeForSecretLeaving');

		$this->assertSame('sub', $this->service->update('s1', ['folderId' => 'sub'], 'gina')->getFolderId());
	}//end testAMoveIntoTheTeamFoldersOwnSubfolderRevokesNothing()

	/**
	 * gina's login s1 in a folder.
	 *
	 * @param string $folderId The folder
	 *
	 * @return Secret
	 */
	private function loginIn(string $folderId): Secret {
		$secret = new Secret();
		$secret->setId('s1');
		$secret->setName('Bank');
		$secret->setOwnerType('user');
		$secret->setOwnerId('gina');
		$secret->setTypeId('type-login');
		$secret->setFolderId($folderId);
		return $secret;
	}//end loginIn()

	/**
	 * With the policy off, a personal login is stored as before.
	 *
	 * @return void
	 */
	public function testPolicyOffChangesNothing(): void {
		$this->policyOn = false;

		$this->assertSame('private', $this->service->create($this->payload(type: 'type-login', folderId: 'private'), 'gina')->getFolderId());
	}//end testPolicyOffChangesNothing()

	/**
	 * Import commits through create(): a login at the root fails per item,
	 * a card is created.
	 *
	 * @return void
	 */
	public function testImportRefusesThePersonalLoginPerItem(): void {
		$import = new ImportService(
			secretService: $this->service,
			folderService: $this->createStub(FolderService::class),
			logger: $this->createStub(LoggerInterface::class),
		);

		$result = $import->commitChunk(
			items: [
				['name' => 'Bank', 'key' => 'Q0lQSEVSVEVYVC1PTkUtQUJDREVGRw==', 'typeId' => 'type-login'],
				['name' => 'Visa', 'key' => 'Q0lQSEVSVEVYVC1UV08tQUJDREVGRw==', 'typeId' => 'type-card'],
			],
			userId: 'gina'
		);

		$this->assertSame(['failed', 'created'], array_column($result['results'], 'status'));
		$this->assertStringContainsString('team folder', $result['results'][0]['error']);
	}//end testImportRefusesThePersonalLoginPerItem()

	/**
	 * Scenario "Existing personal login is listed": a personal login is
	 * listed; a login in the team folder, a card and a received copy are not.
	 *
	 * @return void
	 */
	public function testFindingsListOnlyOwnPersonalWorkLogins(): void {
		$rows = [];
		foreach ([['old-login', 'type-login', 'private'], ['team-login', 'type-login', 'sub'], ['visa', 'type-card', 'private'], ['copy-from-iris', 'type-login', null]] as [$id, $type, $folder]) {
			$secret = new Secret();
			$secret->setId($id);
			$secret->setOwnerType('user');
			$secret->setOwnerId('gina');
			$secret->setName($id);
			$secret->setTypeId($type);
			$secret->setFolderId($folder);
			$rows[] = $secret;
		}
		$this->mapper->method('findByOwner')->willReturn($rows);

		$this->assertSame(['old-login'], array_column($this->findingsGuard->findings(userId: 'gina'), 'id'));

		$this->policyOn = false;
		$this->assertSame([], $this->findingsGuard->findings(userId: 'gina'));
	}//end testFindingsListOnlyOwnPersonalWorkLogins()
}//end class
