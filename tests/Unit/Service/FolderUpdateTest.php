<?php

/**
 * Unit tests for FolderUpdate and FolderEdit.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use Error;
use OCA\Keepiq\Service\FolderEdit;
use OCA\Keepiq\Service\FolderUpdate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A folder update request keeps the rename, the move and the attribute keys
 * it was given, and nothing else.
 */
#[CoversClass(FolderUpdate::class)]
#[CoversClass(FolderEdit::class)]
class FolderUpdateTest extends TestCase {

	/**
	 * An update carries the folder, the user and the edit it was built with.
	 *
	 * @return void
	 */
	public function testAnUpdateCarriesItsFolderUserAndEdit(): void {
		$edit = new FolderEdit(name: 'Team', parentId: null, move: false, attributeChanges: []);
		$update = new FolderUpdate(folderId: 'f-1', userId: 'alice', edit: $edit);

		$this->assertSame(expected: 'f-1', actual: $update->folderId);
		$this->assertSame(expected: 'alice', actual: $update->userId);
		$this->assertSame(expected: $edit, actual: $update->edit);
	}//end testAnUpdateCarriesItsFolderUserAndEdit()

	/**
	 * A move to the root is a move flag with a null parent, not a missing move.
	 *
	 * @return void
	 */
	public function testAMoveToTheRootKeepsTheMoveFlagWithANullParent(): void {
		$toRoot = new FolderEdit(name: null, parentId: null, move: true, attributeChanges: []);
		$noMove = new FolderEdit(name: null, parentId: null, move: false, attributeChanges: []);

		$this->assertTrue(condition: $toRoot->move);
		$this->assertNull(actual: $toRoot->parentId);
		$this->assertFalse(condition: $noMove->move);
	}//end testAMoveToTheRootKeepsTheMoveFlagWithANullParent()

	/**
	 * A rename, a new parent and an explicitly cleared attribute all survive.
	 *
	 * @return void
	 */
	public function testARenameANewParentAndAClearedAttributeSurvive(): void {
		$edit = new FolderEdit(
			name: 'Renamed',
			parentId: 'p-2',
			move: true,
			attributeChanges: ['color' => '#112233', 'icon' => null],
		);

		$this->assertSame(expected: 'Renamed', actual: $edit->name);
		$this->assertSame(expected: 'p-2', actual: $edit->parentId);
		$this->assertTrue(condition: $edit->move);
		$this->assertSame(expected: ['color' => '#112233', 'icon' => null], actual: $edit->attributeChanges);
		$this->assertArrayHasKey(key: 'icon', array: $edit->attributeChanges);
	}//end testARenameANewParentAndAClearedAttributeSurvive()

	/**
	 * A built request cannot be changed afterwards.
	 *
	 * @return void
	 */
	public function testABuiltRequestCannotBeChanged(): void {
		$edit = new FolderEdit(name: 'A', parentId: null, move: false, attributeChanges: []);
		$update = new FolderUpdate(folderId: 'f-1', userId: 'alice', edit: $edit);

		$this->expectException(exception: Error::class);
		$update->userId = 'mallory';
	}//end testABuiltRequestCannotBeChanged()
}//end class
