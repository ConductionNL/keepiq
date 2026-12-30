<?php

/**
 * TeamFolderContributionService: the rollback when the copies fail, an owner
 * without a vault, an unknown team folder, and the skips of contributable().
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
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\TeamFolder;
use OCA\Keepiq\Db\TeamFolderMapper;
use OCA\Keepiq\Db\TeamFolderMember;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\SecretTypeService;
use OCA\Keepiq\Service\TeamFolderContributionService;
use OCA\Keepiq\Service\TeamFolderMembershipResolver;
use OCA\Keepiq\Service\TeamFolderQueryService;
use OCA\Keepiq\Service\TeamFolderShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Edges of contributing to a team folder.
 *
 * @spec openspec/specs/team-folder-sharing/spec.md
 */
#[CoversClass(TeamFolderContributionService::class)]
#[UsesClass(Secret::class)]
#[UsesClass(TeamFolder::class)]
#[UsesClass(TeamFolderMember::class)]
#[UsesClass(EncryptionSuite::class)]
#[UsesClass(Folder::class)]
#[UsesClass(\OCA\Keepiq\Service\CredentialFields::class)]
#[AllowMockObjectsWithoutExpectations]
class TeamFolderContributionEdgesTest extends TestCase {

	/**
	 * The team folders on record, by id.
	 *
	 * @var array<string,TeamFolder>
	 */
	private array $teamFolders = [];

	/**
	 * Whether iris (the owner) has an active vault.
	 *
	 * @var bool
	 */
	private bool $ownerHasVault = true;

	/**
	 * The secret mapper double.
	 *
	 * @var SecretMapper&MockObject
	 */
	private SecretMapper&MockObject $secrets;

	/**
	 * The share service double.
	 *
	 * @var TeamFolderShareService&MockObject
	 */
	private TeamFolderShareService&MockObject $shares;

	/**
	 * The membership resolver double.
	 *
	 * @var TeamFolderMembershipResolver&MockObject
	 */
	private TeamFolderMembershipResolver&MockObject $memberships;

	/**
	 * The folder mapper double.
	 *
	 * @var FolderMapper&MockObject
	 */
	private FolderMapper&MockObject $folders;

	/**
	 * Set up the doubles: hank writes everywhere except where noted.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->teamFolder(id: 'tf-ops', folderId: 'folder-ops');
		$this->secrets = $this->createMock(SecretMapper::class);
		$this->shares = $this->createMock(TeamFolderShareService::class);
		$this->memberships = $this->createMock(TeamFolderMembershipResolver::class);
		$this->memberships->method('effectiveUsers')->willReturn([]);
		$this->memberships->method('eligibleRecipients')->willReturn([]);
		$this->folders = $this->createMock(FolderMapper::class);
	}//end setUp()

	/**
	 * Store a team folder owned by iris.
	 *
	 * @param string $id       The team folder id
	 * @param string $folderId Its root folder
	 *
	 * @return TeamFolder
	 */
	private function teamFolder(string $id, string $folderId): TeamFolder {
		$teamFolder = new TeamFolder();
		$teamFolder->setId($id);
		$teamFolder->setFolderId($folderId);
		$teamFolder->setOwnerId('iris');
		$this->teamFolders[$id] = $teamFolder;
		return $teamFolder;
	}//end teamFolder()

	/**
	 * The service under test.
	 *
	 * @return TeamFolderContributionService
	 */
	private function service(): TeamFolderContributionService {
		$mapper = $this->createMock(TeamFolderMapper::class);
		$mapper->method('findById')->willReturnCallback(
			fn (string $id): TeamFolder => $this->teamFolders[$id] ?? throw new DoesNotExistException('none')
		);

		$queries = $this->createMock(TeamFolderQueryService::class);
		$queries->method('resolveGrade')->willReturnCallback(
			static fn (Secret $secret, string $userId): string => ($userId === 'hank' && $secret->getFolderId() !== 'folder-read') ? 'write' : 'read'
		);

		$suites = $this->createMock(EncryptionSuiteMapper::class);
		$suites->method('findActiveByOwner')->willReturnCallback(function (): EncryptionSuite {
			if ($this->ownerHasVault === false) {
				throw new DoesNotExistException('none');
			}

			$suite = new EncryptionSuite();
			$suite->setId('suite-iris');
			$suite->setCertificate('CERT');
			return $suite;
		});

		$types = $this->createMock(SecretTypeService::class);
		$types->method('resolveTypeForSecret')->willReturn('type-login');

		return new TeamFolderContributionService(
			teamFolderMapper: $mapper,
			folderMapper: $this->folders,
			queries: $queries,
			memberships: $this->memberships,
			shares: $this->shares,
			secretMapper: $this->secrets,
			suiteMapper: $suites,
			typeService: $types,
			eventDispatcher: null,
		);
	}//end service()

	/**
	 * When the member copies cannot be registered, the owner row is deleted again.
	 *
	 * @return void
	 */
	public function testAFailedFanOutRemovesTheOwnerRow(): void {
		$inserted = null;
		$this->secrets->expects($this->once())->method('insert')->willReturnCallback(function (Secret $secret) use (&$inserted): Secret {
			$inserted = $secret;
			return $secret;
		});
		$this->secrets->expects($this->once())->method('delete')->willReturnCallback(function (Secret $secret) use (&$inserted): Secret {
			$this->assertSame($inserted, $secret);
			return $secret;
		});
		$this->shares->method('registerFanOutShares')->willThrowException(new RuntimeException('share store offline'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('share store offline');
		$this->service()->contribute(teamFolderId: 'tf-ops', data: ['name' => 'db-root', 'key' => 'K'], userId: 'hank');
	}//end testAFailedFanOutRemovesTheOwnerRow()

	/**
	 * A contribution to a team folder whose owner has no vault stores nothing.
	 *
	 * @return void
	 */
	public function testAnOwnerWithoutAVaultCannotReceiveAContribution(): void {
		$this->ownerHasVault = false;
		$this->secrets->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The team folder owner has no active vault');
		$this->service()->contribute(teamFolderId: 'tf-ops', data: ['name' => 'db-root', 'key' => 'K'], userId: 'hank');
	}//end testAnOwnerWithoutAVaultCannotReceiveAContribution()

	/**
	 * The context of an unknown team folder, and of one whose owner has no vault, is not found.
	 *
	 * @return void
	 */
	public function testContextRefusals(): void {
		try {
			$this->service()->context(teamFolderId: 'nope', userId: 'hank');
			$this->fail('Expected not found');
		} catch (NotFoundException $exception) {
			$this->assertSame('Team folder not found', $exception->getMessage());
		}

		$this->ownerHasVault = false;
		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('The team folder owner has no active vault');
		$this->service()->context(teamFolderId: 'tf-ops', userId: 'hank');
	}//end testContextRefusals()

	/**
	 * Contributable lists each writable team folder once, skips unknown and
	 * read-only ones, and keeps one whose folder vanished with an empty name.
	 *
	 * @return void
	 */
	public function testContributableSkipsDuplicatesUnknownAndReadOnly(): void {
		$this->teamFolder(id: 'tf-read', folderId: 'folder-read');
		$this->teamFolder(id: 'tf-gone-folder', folderId: 'folder-gone');
		$rows = [];
		foreach (['tf-ops', 'tf-ops', 'tf-missing', 'tf-read', 'tf-gone-folder'] as $teamFolderId) {
			$row = new TeamFolderMember();
			$row->setTeamFolderId($teamFolderId);
			$rows[] = $row;
		}

		$this->memberships->method('membershipRowsForUser')->willReturnMap([['hank', $rows]]);
		$this->folders->method('findById')->willReturnCallback(static function (string $id): Folder {
			if ($id !== 'folder-ops') {
				throw new DoesNotExistException('none');
			}

			$folder = new Folder();
			$folder->setId($id);
			$folder->setName('Ops');
			return $folder;
		});

		$this->assertSame(
			[
				['teamFolderId' => 'tf-ops', 'folderId' => 'folder-ops', 'folderName' => 'Ops'],
				['teamFolderId' => 'tf-gone-folder', 'folderId' => 'folder-gone', 'folderName' => ''],
			],
			$this->service()->contributable(userId: 'hank')
		);
	}//end testContributableSkipsDuplicatesUnknownAndReadOnly()

	/**
	 * The owner never contributes through this path, even to their own folder.
	 *
	 * @return void
	 */
	public function testTheOwnerIsNotAContributor(): void {
		$row = new TeamFolderMember();
		$row->setTeamFolderId('tf-ops');
		$this->memberships->method('membershipRowsForUser')->willReturn([$row]);

		$this->assertSame([], $this->service()->contributable(userId: 'iris'));
	}//end testTheOwnerIsNotAContributor()
}//end class
