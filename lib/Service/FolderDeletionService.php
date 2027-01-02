<?php

/**
 * Keepiq Folder Deletion Service
 *
 * The three-mode deletion protocol of the folder tree, split out of
 * FolderService: an empty folder goes directly, a non-empty LEAF folder needs
 * the shorthand `cascade=delete|move`, and a folder that contains subfolders
 * needs a per-subfolder resolution plan. It also builds the children payload
 * the resolution dialog is driven from.
 *
 * Ownership of the folder is checked by the caller (FolderService::getOwned)
 * before any method here runs — this class receives a resolved Folder.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\Folder;
use OCA\Keepiq\Db\FolderMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\ConflictException;
use OCP\AppFramework\Db\TTransactional;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Runs the folder deletion protocol and audits the cascade.
 */
class FolderDeletionService {
	use TTransactional;

	/**
	 * Constructor for FolderDeletionService.
	 *
	 * @param FolderMapper $mapper The folder mapper
	 * @param SecretMapper $secretMapper The secret mapper (counts)
	 * @param FolderCascadeService $cascade The subtree cascade mechanics
	 * @param IDBConnection $db The database connection (transactions)
	 * @param LoggerInterface $logger The logger interface
	 * @param IEventDispatcher|null $eventDispatcher The event dispatcher
	 * @param AuditEventFactory $auditEvents The audit-event factory
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private FolderMapper $mapper,
		private SecretMapper $secretMapper,
		private FolderCascadeService $cascade,
		private IDBConnection $db,
		private LoggerInterface $logger,
		private ?IEventDispatcher $eventDispatcher = null,
		private AuditEventFactory $auditEvents = new AuditEventFactory(),
	) {
	}//end __construct()

	/**
	 * Build the children payload for the resolution dialog: the folder's
	 * direct secret count and its direct subfolders with recursive counts.
	 *
	 * @param string $id The folder ID (ownership already verified)
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.2
	 */
	public function describeChildren(string $id): array {
		$subfolders = [];
		foreach ($this->mapper->findChildren($id) as $child) {
			$subfolders[] = $this->describeSubfolder(child: $child);
		}

		return [
			'directSecretCount' => $this->secretMapper->countByFolder($id),
			'subfolders' => $subfolders,
		];
	}//end describeChildren()

	/**
	 * One direct subfolder with the secrets and subfolders of its whole subtree.
	 *
	 * @param Folder $child The direct subfolder
	 *
	 * @return array<string,mixed>
	 */
	private function describeSubfolder(Folder $child): array {
		$subtreeIds = $this->mapper->getSubtreeIds($child->getId());

		return [
			'id' => $child->getId(),
			'name' => $child->getName(),
			'secretCount' => $this->secretMapper->countByFolderIds($subtreeIds),
			'subfolderCount' => (count($subtreeIds) - 1),
		];
	}//end describeSubfolder()

	/**
	 * Delete a folder, applying the appropriate protocol. Every refusal comes
	 * before the first write, and the writes commit together or not at all;
	 * attachment blobs are files, so a rollback cannot bring those back.
	 *
	 * @param FolderDeletion $deletion The owned folder, cascade, resolution and user
	 *
	 * @return void
	 *
	 * @throws ConflictException When a non-empty folder is deleted without a plan
	 * @throws InvalidArgumentException When the resolution body is incomplete
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-folder-management
	 */
	public function delete(FolderDeletion $deletion): void {
		$id = $deletion->folder->getId();
		$children = $this->mapper->findChildren($id);
		$secretCount = $this->secretMapper->countByFolder($id);
		if ($children === [] && ($secretCount > 0) === false) {
			$this->deleteEmpty(deletion: $deletion);
			return;
		}

		$this->deleteContents(deletion: $deletion, children: $children);
		$this->auditCascade(
			deletion: $deletion,
			metadata: ['secretCount' => $secretCount, 'subfolderCount' => count($children)]
		);
	}//end delete()

	/**
	 * Delete an empty folder directly. No cascade event.
	 *
	 * @param FolderDeletion $deletion The deletion request
	 *
	 * @return void
	 */
	private function deleteEmpty(FolderDeletion $deletion): void {
		$this->mapper->delete($deletion->folder);
		$this->logger->info("Keepiq: empty folder {$deletion->folder->getId()} deleted by {$deletion->userId}");
	}//end deleteEmpty()

	/**
	 * Delete a folder that holds subfolders or secrets: by its resolution plan
	 * when it has subfolders, as a leaf otherwise.
	 *
	 * @param FolderDeletion $deletion The deletion request
	 * @param Folder[]       $children The folder's direct subfolders
	 *
	 * @return void
	 */
	private function deleteContents(FolderDeletion $deletion, array $children): void {
		if ($children !== []) {
			$this->deleteBranch(deletion: $deletion, children: $children);
			return;
		}

		$this->deleteLeaf(deletion: $deletion);
	}//end deleteContents()

	/**
	 * Delete a folder with subfolders by its checked resolution plan.
	 *
	 * @param FolderDeletion $deletion The deletion request
	 * @param Folder[]       $children The direct subfolders
	 *
	 * @return void
	 *
	 * @throws ConflictException When no resolution body is supplied
	 * @throws InvalidArgumentException When the plan is incomplete or invalid
	 */
	private function deleteBranch(FolderDeletion $deletion, array $children): void {
		$plan = $this->resolutionPlan(folder: $deletion->folder, children: $children, resolution: $deletion->resolution);
		$steps = array_map(static fn (Folder $child): array => [$child, $plan[$child->getId()]], $children);
		$this->atomic(fn: fn () => $this->deleteWithSubfolders(deletion: $deletion, steps: $steps), db: $this->db);
	}//end deleteBranch()

	/**
	 * Delete a non-empty leaf folder (secrets, no subfolders), which requires a cascade.
	 *
	 * @param FolderDeletion $deletion The deletion request
	 *
	 * @return void
	 *
	 * @throws ConflictException When the cascade is neither delete nor move
	 */
	private function deleteLeaf(FolderDeletion $deletion): void {
		$cascade = $deletion->cascade;
		if ($cascade !== 'delete' && $cascade !== 'move') {
			throw new ConflictException(message: 'Folder is not empty');
		}

		$this->atomic(fn: fn () => $this->deleteLeafWithSecrets(folder: $deletion->folder, cascade: $cascade), db: $this->db);
	}//end deleteLeaf()

	/**
	 * Audit a cascading folder deletion.
	 *
	 * @param FolderDeletion     $deletion The deletion request
	 * @param array<string,int> $metadata The direct secret and subfolder counts
	 *
	 * @return void
	 */
	private function auditCascade(FolderDeletion $deletion, array $metadata): void {
		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $deletion->userId,
				eventType: AuditEventTypes::FOLDER_DELETED_CASCADE,
				objectType: 'folder',
				objectId: $deletion->folder->getId(),
				objectName: $deletion->folder->getName(),
				metadata: $metadata,
			)
		);
	}//end auditCascade()

	/**
	 * Delete a leaf folder that contains secrets but no subfolders.
	 *
	 * @param Folder $folder The folder to delete
	 * @param string $cascade The cascade mode (delete or move)
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.2
	 */
	private function deleteLeafWithSecrets(Folder $folder, string $cascade): void {
		if ($cascade === 'delete') {
			$this->cascade->purgeSecretsIn(folderId: $folder->getId());
		}

		if ($cascade === 'move') {
			$this->cascade->moveSecretsFrom(folderId: $folder->getId(), targetId: $folder->getParentId());
		}

		$this->mapper->delete($folder);
		$this->logger->info("Keepiq: leaf folder {$folder->getId()} deleted (cascade={$cascade})");
	}//end deleteLeafWithSecrets()

	/**
	 * Read the resolution plan of a folder with subfolders, refusing it
	 * before anything is written.
	 *
	 * @param Folder $folder The folder to delete
	 * @param Folder[] $children The direct subfolders
	 * @param array<string,mixed>|null $resolution The resolution body
	 *
	 * @return array<string,string> The action per direct subfolder ID
	 *
	 * @throws ConflictException When no resolution body is supplied
	 * @throws InvalidArgumentException When the plan is incomplete or invalid
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-folder-management
	 */
	private function resolutionPlan(Folder $folder, array $children, ?array $resolution): array {
		$plan = $this->requiredPlan(resolution: $resolution, children: $children);

		$actions = [];
		foreach ($children as $child) {
			$action = $plan[$child->getId()];
			if (is_string($action) === false) {
				$action = '';
			}

			$this->cascade->assertSubfolderAction(subfolder: $child, action: $action, deleted: $folder);
			$actions[$child->getId()] = $action;
		}

		return $actions;
	}//end resolutionPlan()

	/**
	 * The per-subfolder plan of a resolution body, checked to name every direct subfolder.
	 *
	 * @param array<string,mixed>|null $resolution The resolution body
	 * @param Folder[]                 $children   The direct subfolders
	 *
	 * @return array<mixed> The plan keyed by subfolder ID
	 *
	 * @throws ConflictException When no resolution body is supplied
	 * @throws InvalidArgumentException When the plan is incomplete or invalid
	 */
	private function requiredPlan(?array $resolution, array $children): array {
		if ($resolution === null || isset($resolution['subfolders']) === false) {
			throw new ConflictException(message: 'Folder contains subfolders — resolution required');
		}

		$plan = $resolution['subfolders'];
		if (is_array($plan) === false) {
			throw new InvalidArgumentException('Invalid resolution body');
		}

		$this->assertPlanCovers(plan: $plan, children: $children);

		return $plan;
	}//end requiredPlan()

	/**
	 * Refuse a plan that does not account for every direct subfolder.
	 *
	 * @param array<mixed> $plan     The plan keyed by subfolder ID
	 * @param Folder[]     $children The direct subfolders
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a subfolder has no entry in the plan
	 */
	private function assertPlanCovers(array $plan, array $children): void {
		foreach ($children as $child) {
			if (array_key_exists($child->getId(), $plan) === false) {
				throw new InvalidArgumentException('Resolution body is missing one or more subfolders');
			}
		}
	}//end assertPlanCovers()

	/**
	 * Delete a folder that contains subfolders, using a checked resolution plan.
	 *
	 * @param FolderDeletion                    $deletion The deletion request: the folder, the requesting user and the resolution
	 * @param array<int,array{0:Folder,1:string}> $steps    Each direct subfolder with its checked action
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.2
	 */
	private function deleteWithSubfolders(FolderDeletion $deletion, array $steps): void {
		$folder = $deletion->folder;
		$parentId = $folder->getParentId();
		$this->resolveDirectSecrets(folder: $folder, resolution: $deletion->resolution);
		foreach ($steps as [$child, $action]) {
			$this->cascade->applySubfolderAction(subfolder: $child, action: $action, deletedParentId: $parentId);
		}

		$this->mapper->delete($folder);
		$this->logger->info("Keepiq: folder {$folder->getId()} deleted with resolution by {$deletion->userId}");
	}//end deleteWithSubfolders()

	/**
	 * Move the folder's direct secrets to its parent, or delete them when the
	 * resolution asks for it (`directSecrets: delete`).
	 *
	 * @param Folder              $folder     The folder being deleted
	 * @param array<string,mixed> $resolution The checked resolution body
	 *
	 * @return void
	 */
	private function resolveDirectSecrets(Folder $folder, array $resolution): void {
		if (($resolution['directSecrets'] ?? 'move') === 'delete') {
			$this->cascade->purgeSecretsIn(folderId: $folder->getId());
			return;
		}

		$this->cascade->moveSecretsFrom(folderId: $folder->getId(), targetId: $folder->getParentId());
	}//end resolveDirectSecrets()
}//end class
