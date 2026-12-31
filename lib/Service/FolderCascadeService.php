<?php

/**
 * Keepiq Folder Cascade Service
 *
 * The mechanics a folder delete cascades into: the per-subfolder resolution
 * actions (delete / move / keep) and the removal of a whole folder subtree's
 * rows. It knows how to move or destroy the secrets of a subtree and how to
 * unwind the folder rows deepest-first; it does NOT know when a delete is
 * allowed — that protocol lives in FolderDeletionService.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Db\FolderPlace;
use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Exception\DuplicateFolderNameException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;

/**
 * Applies the per-subfolder resolution actions of a folder delete.
 */
class FolderCascadeService {
	/**
	 * Constructor for FolderCascadeService.
	 *
	 * @param FolderMapper $mapper The folder mapper
	 * @param SecretMapper $secretMapper The secret mapper
	 * @param SecretChildDataCleaner $childData The attachment/version cascade
	 * @param FolderNameGuard $nameGuard The sibling-name guard
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private FolderMapper $mapper,
		private SecretMapper $secretMapper,
		private SecretChildDataCleaner $childData,
		private FolderNameGuard $nameGuard,
	) {
	}//end __construct()

	/**
	 * Hard-delete every secret directly in a folder, after removing the
	 * child data (attachments, grants, version history) they own.
	 *
	 * @param string $folderId The folder whose direct secrets are deleted
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.2
	 */
	public function purgeSecretsIn(string $folderId): void {
		$this->childData->purgeForFolder(folderId: $folderId);
		$this->secretMapper->deleteByFolderId($folderId);
	}//end purgeSecretsIn()

	/**
	 * Re-home every secret directly in a folder to another folder (or to
	 * root when the target is null).
	 *
	 * @param string $folderId The folder losing its secrets
	 * @param string|null $targetId The destination folder ID, or null for root
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.2
	 */
	public function moveSecretsFrom(string $folderId, ?string $targetId): void {
		$this->secretMapper->updateFolderForSecrets($folderId, $targetId);
	}//end moveSecretsFrom()

	/**
	 * Refuse a per-subfolder resolution action before any of the delete is written.
	 *
	 * @param Folder $subfolder The direct subfolder
	 * @param string $action The action: delete, move, or keep
	 * @param Folder $deleted The folder being deleted
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the action is unknown
	 * @throws DuplicateFolderNameException When a kept subfolder's name is taken one level up
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-folder-management
	 */
	public function assertSubfolderAction(Folder $subfolder, string $action, Folder $deleted): void {
		if (in_array($action, ['delete', 'move', 'keep'], true) === false) {
			throw new InvalidArgumentException('Unknown subfolder action: ' . $action);
		}

		// Siblings have unique names, so a kept subfolder named like the deleted folder only meets that folder.
		if ($action !== 'keep' || $subfolder->getName() === $deleted->getName()) {
			return;
		}

		$this->nameGuard->assertNameUnique(
			place: new FolderPlace(ownerType: $subfolder->getOwnerType(), ownerId: $subfolder->getOwnerId(), parentId: $deleted->getParentId()),
			name: $subfolder->getName(),
			excludeId: $subfolder->getId()
		);
	}//end assertSubfolderAction()

	/**
	 * Apply a single per-subfolder resolution action (delete/move/keep)
	 * that assertSubfolderAction accepted.
	 *
	 * @param Folder $subfolder The direct subfolder
	 * @param string $action The action: delete, move, or keep
	 * @param string|null $deletedParentId The parent of the deleted folder (re-parent target)
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the action is unknown
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.2
	 */
	public function applySubfolderAction(Folder $subfolder, string $action, ?string $deletedParentId): void {
		match ($action) {
			'delete' => $this->deleteSubtree(subfolder: $subfolder),
			'move' => $this->liftSubtree(subfolder: $subfolder, targetId: $deletedParentId),
			'keep' => $this->reparent(subfolder: $subfolder, parentId: $deletedParentId),
			default => throw new InvalidArgumentException('Unknown subfolder action: ' . $action),
		};
	}//end applySubfolderAction()

	/**
	 * Purge every secret in the subfolder's subtree, then delete its folders.
	 *
	 * @param Folder $subfolder The direct subfolder
	 *
	 * @return void
	 */
	private function deleteSubtree(Folder $subfolder): void {
		$subtreeIds = $this->mapper->getSubtreeIds($subfolder->getId());
		foreach ($subtreeIds as $folderId) {
			$this->purgeSecretsIn(folderId: (string)$folderId);
		}

		$this->deleteSubtreeFolders(folderIds: $subtreeIds);
	}//end deleteSubtree()

	/**
	 * Move every secret in the subfolder's subtree to the target, then delete its folders.
	 *
	 * @param Folder      $subfolder The direct subfolder
	 * @param string|null $targetId  The folder the secrets move to (null = root)
	 *
	 * @return void
	 */
	private function liftSubtree(Folder $subfolder, ?string $targetId): void {
		$subtreeIds = $this->mapper->getSubtreeIds($subfolder->getId());
		foreach ($subtreeIds as $folderId) {
			$this->moveSecretsFrom(folderId: (string)$folderId, targetId: $targetId);
		}

		$this->deleteSubtreeFolders(folderIds: $subtreeIds);
	}//end liftSubtree()

	/**
	 * Hang the subfolder under a new parent.
	 *
	 * @param Folder      $subfolder The direct subfolder
	 * @param string|null $parentId  The new parent (null = root)
	 *
	 * @return void
	 */
	private function reparent(Folder $subfolder, ?string $parentId): void {
		$subfolder->setParentId($parentId);
		$subfolder->setUpdatedAt(new DateTime());
		$this->mapper->update($subfolder);
	}//end reparent()

	/**
	 * Delete a set of folder rows by ID (leaves deepest first to avoid
	 * orphaning, though parent_id has no FK constraint).
	 *
	 * @param string[] $folderIds The folder IDs to delete
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.2
	 */
	public function deleteSubtreeFolders(array $folderIds): void {
		// Reverse so descendants are removed before ancestors.
		foreach (array_reverse($folderIds) as $folderId) {
			try {
				$this->mapper->delete($this->mapper->findById($folderId));
			} catch (DoesNotExistException|MultipleObjectsReturnedException) {
				continue;
			}
		}
	}//end deleteSubtreeFolders()
}//end class
