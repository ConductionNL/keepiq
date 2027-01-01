<?php

/**
 * Tests for the two request values a secret or folder service is handed.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use Error;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Service\FolderDeletion;
use OCA\Keepiq\Service\SecretPlacement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins that SecretPlacement and FolderDeletion carry exactly what they were built with and cannot be changed after.
 */
#[CoversClass(SecretPlacement::class)]
#[CoversClass(FolderDeletion::class)]
#[UsesClass(Folder::class)]
final class SecretPlacementAndFolderDeletionTest extends TestCase {

	/**
	 * A placement keeps the owner, suite, type and folder of the secret about to be created.
	 *
	 * @return void
	 */
	public function testPlacementKeepsWhereTheRowLives(): void {
		$placement = new SecretPlacement(ownerType: 'user', ownerId: 'alice', suiteId: 'suite-1', typeId: 'password', folderId: 'folder-9');

		$this->assertSame(expected: 'user', actual: $placement->ownerType);
		$this->assertSame(expected: 'alice', actual: $placement->ownerId);
		$this->assertSame(expected: 'suite-1', actual: $placement->suiteId);
		$this->assertSame(expected: 'password', actual: $placement->typeId);
		$this->assertSame(expected: 'folder-9', actual: $placement->folderId);
	}//end testPlacementKeepsWhereTheRowLives()

	/**
	 * A placement without a folder sits at the vault root.
	 *
	 * @return void
	 */
	public function testPlacementWithoutFolderIsTheVaultRoot(): void {
		$placement = new SecretPlacement(ownerType: 'application', ownerId: 'app-1', suiteId: 's', typeId: 'api-key', folderId: null);

		$this->assertNull(actual: $placement->folderId);
	}//end testPlacementWithoutFolderIsTheVaultRoot()

	/**
	 * A placement is read only.
	 *
	 * @return void
	 */
	public function testPlacementCannotBeChanged(): void {
		$placement = new SecretPlacement(ownerType: 'user', ownerId: 'alice', suiteId: 's', typeId: 't', folderId: null);

		$this->expectException(exception: Error::class);
		$placement->ownerId = 'mallory';
	}//end testPlacementCannotBeChanged()

	/**
	 * A deletion keeps the folder, the cascade shorthand, the per-subfolder resolution and the requesting user.
	 *
	 * @return void
	 */
	public function testDeletionKeepsWhatItWasBuiltWith(): void {
		$folder     = new Folder();
		$resolution = ['sub-1' => 'move'];

		$deletion = new FolderDeletion(folder: $folder, cascade: 'delete', resolution: $resolution, userId: 'alice');

		$this->assertSame(expected: $folder, actual: $deletion->folder);
		$this->assertSame(expected: 'delete', actual: $deletion->cascade);
		$this->assertSame(expected: $resolution, actual: $deletion->resolution);
		$this->assertSame(expected: 'alice', actual: $deletion->userId);
	}//end testDeletionKeepsWhatItWasBuiltWith()

	/**
	 * A leaf folder is deleted without a cascade or a resolution.
	 *
	 * @return void
	 */
	public function testDeletionWithoutCascadeOrResolution(): void {
		$deletion = new FolderDeletion(folder: new Folder(), cascade: null, resolution: null, userId: 'bob');

		$this->assertNull(actual: $deletion->cascade);
		$this->assertNull(actual: $deletion->resolution);
	}//end testDeletionWithoutCascadeOrResolution()
}//end class
