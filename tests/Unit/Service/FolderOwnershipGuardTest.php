<?php

/**
 * FolderOwnershipGuard: a folder is handed back only to the user who owns it.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\FolderOwnershipGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Only the user who owns a folder gets it back.
 *
 * @spec openspec/specs/folder-permission-grades/spec.md
 */
#[AllowMockObjectsWithoutExpectations]
class FolderOwnershipGuardTest extends TestCase {
	/**
	 * The folder mapper.
	 *
	 * @var FolderMapper&MockObject
	 */
	private FolderMapper $mapper;

	/**
	 * Build the guard's mapper.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(type: FolderMapper::class);
	}//end setUp()

	/**
	 * A folder with the given owner.
	 *
	 * @param string $ownerType The owner type.
	 * @param string $ownerId   The owner id.
	 *
	 * @return Folder
	 */
	private function folder(string $ownerType, string $ownerId): Folder {
		$folder = new Folder();
		$folder->setOwnerType($ownerType);
		$folder->setOwnerId($ownerId);
		return $folder;
	}//end folder()

	/**
	 * The owner gets the folder the mapper found.
	 *
	 * @return void
	 */
	public function testTheOwnerGetsTheFolder(): void {
		$folder = $this->folder(ownerType: 'user', ownerId: 'alice');
		$this->mapper->method('findById')->with('f1')->willReturn($folder);

		$result = (new FolderOwnershipGuard(mapper: $this->mapper))->requireOwned(id: 'f1', userId: 'alice');

		$this->assertSame(expected: $folder, actual: $result);
	}//end testTheOwnerGetsTheFolder()

	/**
	 * A folder another user owns is refused.
	 *
	 * @return void
	 */
	public function testAFolderOfAnotherUserIsForbidden(): void {
		$this->mapper->method('findById')->willReturn($this->folder(ownerType: 'user', ownerId: 'bob'));

		$this->expectException(exception: ForbiddenException::class);
		$this->expectExceptionMessage(message: 'Folder belongs to another user');

		(new FolderOwnershipGuard(mapper: $this->mapper))->requireOwned(id: 'f1', userId: 'alice');
	}//end testAFolderOfAnotherUserIsForbidden()

	/**
	 * A folder owned by a team is refused even when the id matches the user.
	 *
	 * @return void
	 */
	public function testAFolderOfAnotherOwnerTypeIsForbidden(): void {
		$this->mapper->method('findById')->willReturn($this->folder(ownerType: 'team', ownerId: 'alice'));

		$this->expectException(exception: ForbiddenException::class);

		(new FolderOwnershipGuard(mapper: $this->mapper))->requireOwned(id: 'f1', userId: 'alice');
	}//end testAFolderOfAnotherOwnerTypeIsForbidden()

	/**
	 * A missing folder is reported as not found.
	 *
	 * @return void
	 */
	public function testAMissingFolderIsNotFound(): void {
		$this->mapper->method('findById')->willThrowException(new DoesNotExistException(msg: 'none'));

		$this->expectException(exception: NotFoundException::class);
		$this->expectExceptionMessage(message: 'Folder not found');

		(new FolderOwnershipGuard(mapper: $this->mapper))->requireOwned(id: 'f1', userId: 'alice');
	}//end testAMissingFolderIsNotFound()

	/**
	 * An ambiguous id is reported as not found as well.
	 *
	 * @return void
	 */
	public function testAnAmbiguousFolderIsNotFound(): void {
		$this->mapper->method('findById')->willThrowException(new MultipleObjectsReturnedException(msg: 'many'));

		$this->expectException(exception: NotFoundException::class);

		(new FolderOwnershipGuard(mapper: $this->mapper))->requireOwned(id: 'f1', userId: 'alice');
	}//end testAnAmbiguousFolderIsNotFound()
}//end class
