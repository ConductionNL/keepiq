<?php

/**
 * FolderTreeService: name refusals, an empty parent as the root, and moving a
 * folder (to the root, under another folder, never into its own subtree).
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
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\FolderPlace;
use OCA\Keepiq\Service\FolderNameGuard;
use OCA\Keepiq\Service\FolderOwnershipGuard;
use OCA\Keepiq\Service\FolderTreeService;
use OCA\Keepiq\Service\NewFolder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Creating, renaming and moving folders.
 *
 * @spec openspec/specs/secrets/spec.md#requirement-folder-management
 */
#[CoversClass(FolderTreeService::class)]
#[UsesClass(Folder::class)]
#[UsesClass(FolderPlace::class)]
#[UsesClass(NewFolder::class)]
#[AllowMockObjectsWithoutExpectations]
class FolderTreeServiceTest extends TestCase {

	/**
	 * The folder mapper double.
	 *
	 * @var FolderMapper&MockObject
	 */
	private FolderMapper&MockObject $mapper;

	/**
	 * The ownership guard double.
	 *
	 * @var FolderOwnershipGuard&MockObject
	 */
	private FolderOwnershipGuard&MockObject $ownership;

	/**
	 * The name guard double.
	 *
	 * @var FolderNameGuard&MockObject
	 */
	private FolderNameGuard&MockObject $names;

	/**
	 * Alice's folders, by id.
	 *
	 * @var array<string,Folder>
	 */
	private array $folders = [];

	/**
	 * The service under test.
	 *
	 * @var FolderTreeService
	 */
	private FolderTreeService $service;

	/**
	 * Set up alice's tree: work > work-clients, and home.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		foreach (['work' => null, 'work-clients' => 'work', 'home' => null] as $id => $parentId) {
			$folder = new Folder();
			$folder->setId($id);
			$folder->setName(ucfirst($id));
			$folder->setParentId($parentId);
			$folder->setOwnerType('user');
			$folder->setOwnerId('alice');
			$this->folders[$id] = $folder;
		}

		$this->mapper = $this->createMock(FolderMapper::class);
		$this->mapper->method('getSubtreeIds')->willReturnCallback(
			static fn (string $id): array => $id === 'work' ? ['work-clients'] : []
		);
		$this->ownership = $this->createMock(FolderOwnershipGuard::class);
		$this->ownership->method('requireOwned')->willReturnCallback(fn (string $id): Folder => $this->folders[$id]);
		$this->names = $this->createMock(FolderNameGuard::class);

		$this->service = new FolderTreeService(
			mapper: $this->mapper,
			ownership: $this->ownership,
			nameGuard: $this->names,
			logger: $this->createStub(LoggerInterface::class),
		);
	}//end setUp()

	/**
	 * Names that are refused, by create and by rename.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function badNames(): array {
		return [
			'blank' => ['   ', 'Folder name is required'],
			'with a slash' => ['Work/Clients', 'Folder names cannot contain slashes'],
		];
	}//end badNames()

	/**
	 * Create refuses a blank name or one with a slash before anything is checked or stored.
	 *
	 * @param string $name    The name
	 * @param string $message The refusal
	 *
	 * @return void
	 */
	#[DataProvider('badNames')]
	public function testCreateRefusesABadName(string $name, string $message): void {
		$this->names->expects($this->never())->method('assertNameUnique');
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);
		$this->service->create(folder: new NewFolder(name: $name, parentId: null), userId: 'alice');
	}//end testCreateRefusesABadName()

	/**
	 * Rename refuses a blank name or one with a slash before the folder is loaded.
	 *
	 * @param string $name    The name
	 * @param string $message The refusal
	 *
	 * @return void
	 */
	#[DataProvider('badNames')]
	public function testRenameRefusesABadName(string $name, string $message): void {
		$this->ownership->expects($this->never())->method('requireOwned');
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);
		$this->service->rename(id: 'work', name: $name, userId: 'alice');
	}//end testRenameRefusesABadName()

	/**
	 * An empty parent id creates a root folder without an ownership check.
	 *
	 * @return void
	 */
	public function testAnEmptyParentCreatesARootFolder(): void {
		$this->ownership->expects($this->never())->method('requireOwned');
		$this->names->expects($this->once())->method('assertNameUnique')->with(new FolderPlace(ownerType: 'user', ownerId: 'alice', parentId: null), 'Bank');
		$this->mapper->expects($this->once())->method('insert');

		$folder = $this->service->create(folder: new NewFolder(name: ' Bank ', parentId: ''), userId: 'alice');

		$this->assertNull($folder->getParentId());
		$this->assertSame('Bank', $folder->getName());
	}//end testAnEmptyParentCreatesARootFolder()

	/**
	 * A folder under a parent checks the parent is owned and stores the owner,
	 * parent, icon, color and both timestamps.
	 *
	 * @return void
	 */
	public function testAFolderUnderAnOwnedParentKeepsItsKeys(): void {
		$this->ownership->expects($this->once())->method('requireOwned')->with('work', 'alice');
		$this->names->expects($this->once())->method('assertNameUnique')->with(new FolderPlace(ownerType: 'user', ownerId: 'alice', parentId: 'work'), 'Clients');
		$this->mapper->expects($this->once())->method('insert');

		$folder = $this->service->create(
			folder: new NewFolder(name: 'Clients ', parentId: 'work', customIcon: 'briefcase', customColor: 'blue'),
			userId: 'alice'
		);

		$this->assertSame(expected: 'Clients', actual: $folder->getName());
		$this->assertSame(expected: 'work', actual: $folder->getParentId());
		$this->assertSame(expected: 'user', actual: $folder->getOwnerType());
		$this->assertSame(expected: 'alice', actual: $folder->getOwnerId());
		$this->assertSame(expected: 'briefcase', actual: $folder->getCustomIcon());
		$this->assertSame(expected: 'blue', actual: $folder->getCustomColor());
		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f-]{36}$/', string: $folder->getId());
		$this->assertEquals(expected: $folder->getCreatedAt(), actual: $folder->getUpdatedAt());
	}//end testAFolderUnderAnOwnedParentKeepsItsKeys()

	/**
	 * An empty new parent moves the folder to the root.
	 *
	 * @return void
	 */
	public function testAnEmptyNewParentMovesToTheRoot(): void {
		$this->names->expects($this->once())->method('assertNameUnique')->with(new FolderPlace(ownerType: 'user', ownerId: 'alice', parentId: null), 'Work-clients', 'work-clients');
		$this->mapper->expects($this->once())->method('update')->with($this->folders['work-clients']);

		$moved = $this->service->move(id: 'work-clients', newParentId: '', userId: 'alice');

		$this->assertNull($moved->getParentId());
		$this->assertNotNull($moved->getUpdatedAt());
	}//end testAnEmptyNewParentMovesToTheRoot()

	/**
	 * A folder moves under another folder the user owns.
	 *
	 * @return void
	 */
	public function testAFolderMovesUnderAnotherOwnedFolder(): void {
		$this->mapper->expects($this->once())->method('update');

		$this->assertSame('home', $this->service->move(id: 'work', newParentId: 'home', userId: 'alice')->getParentId());
	}//end testAFolderMovesUnderAnotherOwnedFolder()

	/**
	 * A folder cannot move into itself or into its own subtree.
	 *
	 * @return void
	 */
	public function testAFolderCannotMoveIntoItselfOrItsSubtree(): void {
		$this->mapper->expects($this->never())->method('update');

		foreach (['work', 'work-clients'] as $target) {
			try {
				$this->service->move(id: 'work', newParentId: $target, userId: 'alice');
				$this->fail('Expected a refusal for ' . $target);
			} catch (InvalidArgumentException $exception) {
				$this->assertSame('Cannot move a folder into itself or its own subtree', $exception->getMessage());
			}
		}

		$this->assertNull($this->folders['work']->getParentId());
	}//end testAFolderCannotMoveIntoItselfOrItsSubtree()
}//end class
