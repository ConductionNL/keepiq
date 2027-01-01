<?php

/**
 * Keepiq Share Save Service
 *
 * `PUT /secrets/{id}/share-save`: a shared secret, every local copy and every
 * partner share saved in one database transaction, from ciphertext the
 * client made for each holder. Partner instances are told after the commit.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use DateTime;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\PartnerUpgradeRequiredException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Kernel\Contracts\ShareSaveServiceInterface;
use OCA\Keepiq\Service\ShareSave\ShareSaveCall;
use OCA\Keepiq\Service\ShareSave\ShareSaveEntries;
use OCA\Keepiq\Service\ShareSave\ShareSaveHistory;
use OCA\Keepiq\Service\PrivilegedAccess\PrivilegedCopyGate;
use OCA\Keepiq\Service\ShareSave\ShareSavePath;
use OCA\Keepiq\Service\ShareSave\ShareSavePlan;
use OCA\Keepiq\Service\ShareSave\ShareSaveRefusal;
use OCA\Keepiq\Service\ShareSave\ShareSaveRequest;
use OCA\Keepiq\Service\ShareSave\ShareSaveScope;
use OCA\Keepiq\Service\ShareSave\ShareSaveStages;
use OCA\Keepiq\Service\ShareSave\ShareSaveTerms;
use OCA\Keepiq\Service\ShareSave\ShareSaveVersions;
use OCA\Keepiq\Service\ShareSave\ShareSaveWrite;
use OCA\Keepiq\Service\ShareSave\StagedBase;
use OCA\Keepiq\Service\ShareSave\StageKey;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Http;
use OCP\IDBConnection;
use Throwable;

/**
 * Saves a shared secret for every holder at once, or not at all.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The one place where the row
 *   save, the copy fan-out, the partner shares and the stages meet; each is
 *   its own service and the coupling is the orchestration itself.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
class ShareSaveService implements ShareSaveServiceInterface {
	use TTransactional;

	/**
	 * The fields a chunk is checked against: a share-save always changes a value field.
	 *
	 * @var string[]
	 */
	private const CHUNK_FIELDS = ['key'];

	/**
	 * The version checks and stale refusals of a save.
	 *
	 * @var ShareSaveVersions
	 */
	private readonly ShareSaveVersions $versions;

	/**
	 * Constructor.
	 *
	 * @param SecretService $secrets The row save
	 * @param SecretMapper $secretMapper The version compare-and-set
	 * @param ShareSyncService $sync The copy writes
	 * @param FederatedShareService $federatedShares The partner share writes
	 * @param FederatedNotificationDelivery $delivery Partner notifications
	 * @param ShareSaveHistory $history The restore and team-write audit
	 * @param ShareSaveScope $scope The rows to write
	 * @param ShareSaveStages $stages Staged chunks
	 * @param IDBConnection $db The transaction
	 * @param PrivilegedCopyGate|null $privilegedGate Withholds a privileged copy outside its approved window
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Container-injected
	 *   collaborators, not a call signature anyone writes by hand.
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private SecretService $secrets,
		private SecretMapper $secretMapper,
		private ShareSyncService $sync,
		private FederatedShareService $federatedShares,
		private FederatedNotificationDelivery $delivery,
		private ShareSaveHistory $history,
		private ShareSaveScope $scope,
		private ShareSaveStages $stages,
		private IDBConnection $db,
		private ?PrivilegedCopyGate $privilegedGate = null,
	) {
		$this->versions = new ShareSaveVersions();
	}//end __construct()

	/**
	 * Add a chunk to a stage. Nothing but the stage is written.
	 *
	 * @param string $id The caller's row
	 * @param ShareSaveRequest $request A request with `stage.final` false
	 * @param string $userId The caller
	 *
	 * @return array{stageId:string,expiresAt:string,staged:array{copies:int,federated:int}}
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-large-share-save-is-staged-in-chunks
	 */
	public function stage(string $id, ShareSaveRequest $request, string $userId): array {
		[$path, $entries, $expiresAt, $chunks] = $this->open(id: $id, request: $request, userId: $userId, fields: self::CHUNK_FIELDS);

		$entries->assertNoDuplicates();
		$this->scope->assertWithinReach(path: $path, entries: $entries, chunks: $chunks + 1, userId: $userId);

		$key = new StageKey(
			userId: $userId,
			secretId: $path->row->getId(),
			staged: new StagedBase(stageId: $request->stageId, base: $request->baseUpdatedAt, sourceBase: $request->sourceBaseUpdatedAt)
		);
		$added = $this->stages->add(key: $key, entries: $request->entries, expiresAt: $expiresAt);

		return [
			'stageId' => $added['stageId'],
			'expiresAt' => $added['expiresAt']->format(DATE_ATOM),
			'staged' => ['copies' => $entries->copyCount(), 'federated' => $entries->federatedCount()],
		];
	}//end stage()

	/**
	 * Save the row, every copy and every partner share in one transaction,
	 * then tell the partner instances.
	 *
	 * @param string $id The caller's row
	 * @param ShareSaveRequest $request A one-call request or a stage's final call
	 * @param string $userId The caller
	 *
	 * @return array<string,mixed> The 200 body
	 *
	 * @throws StaleWriteException When `{id}` changed since the base
	 * @throws ShareSaveRefusal A refusal with its code; nothing was written
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-partner-copies-change-only-with-the-owners-share-save
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-partner-shares-made-from-a-copy-are-reported
	 */
	public function save(string $id, ShareSaveRequest $request, string $userId): array {
		$plan = $this->plan(call: new ShareSaveCall(id: $id, request: $request, userId: $userId));
		$written = $this->dropStageWhenStale(
			request: $request,
			step: fn (): array => $this->atomic(
				fn: fn (): array => $this->write(
					path: $plan->path,
					request: $request,
					save: new ShareSaveWrite(
						patch: $plan->patch,
						entries: $plan->entries,
						terms: new ShareSaveTerms(userId: $userId, savedAt: $plan->savedAt, version: $plan->version, kept: $plan->kept)
					)
				),
				db: $this->db
			)
		);

		if ($plan->version !== null) {
			$this->history->logRestore(secret: $written['secret'], version: $plan->version, userId: $userId);
		}

		return $this->body(written: $written, plan: $plan);
	}//end save()

	/**
	 * Check the request against the caller's row and settle what the save writes.
	 *
	 * @param ShareSaveCall $call The caller's row, the request and the caller
	 *
	 * @return ShareSavePlan The path, lists and patch, with the restore's version and kept values and the version every row gets
	 */
	private function plan(ShareSaveCall $call): ShareSavePlan {
		[$request, $userId] = [$call->request, $call->userId];
		[$path, $entries] = $this->open(id: $call->id, request: $request, userId: $userId, fields: array_keys((array)$request->patch));
		$version = $this->versionToRestore(call: $call, path: $path);

		$request->assertConsistent(entries: $entries);
		$patch = (array)$request->patch;
		$kept = [];
		if ($version !== null) {
			[$patch, $entries, $kept] = $request->restoring(version: $version, entries: $entries, head: $path->row);
		}

		$this->scope->assertComplete(path: $path, entries: $entries, userId: $userId);
		$savedAt = $this->savedAt(path: $path, request: $request);

		return new ShareSavePlan(path: $path, entries: $entries, patch: $patch, version: $version, kept: $kept, userId: $userId, savedAt: $savedAt);
	}//end plan()

	/**
	 * The version a restore comes from, checked against the caller's row; null for a plain save.
	 *
	 * @param ShareSaveCall $call The caller's row, the request and the caller
	 * @param ShareSavePath $path The caller's row and its path
	 *
	 * @return mixed
	 */
	private function versionToRestore(ShareSaveCall $call, ShareSavePath $path): mixed {
		if ($call->request->restoredFrom === null) {
			return null;
		}

		return $this->history->versionToRestore(versionId: $call->request->restoredFrom, row: $path->row, userId: $call->userId);
	}//end versionToRestore()

	/**
	 * Build the 200 body of a save.
	 *
	 * @param array<string,mixed> $written The write's result
	 * @param ShareSavePlan $plan The checked inputs of the save, with the version every row got
	 *
	 * @return array<string,mixed> The 200 body
	 */
	private function body(array $written, ShareSavePlan $plan): array {
		return [
			// A privileged copy outside its window comes back without its
			// ciphertext (capability-requirements-from-the-matrix 3.1).
			'secret' => $this->privilegedGate?->serialisedFor(secret: $written['secret'], userId: $plan->userId)
				?? $written['secret']->jsonSerialize(),
			'sourceUpdatedAt' => $plan->savedAt->format(DATE_ATOM),
			'copies' => ['written' => $written['copies'], 'skipped' => count($plan->entries->skipped)],
			'federated' => $this->federatedSummary(written: $written, entries: $plan->entries),
		];
	}//end body()

	/**
	 * Notify the partners of the written federated rows and summarise the outcome.
	 *
	 * @param array<string,mixed> $written The write's result
	 * @param ShareSaveEntries $entries The staged entries followed by the request's
	 *
	 * @return array<string,int|mixed> The `federated` part of the 200 body
	 */
	private function federatedSummary(array $written, ShareSaveEntries $entries): array {
		$notified = $this->notify(rows: $written['federatedRows']);

		return [
			'written' => count($written['federatedRows']),
			'suspended' => count($entries->suspend),
			'notified' => $notified,
			'queued' => count($written['federatedRows']) - $notified,
			'ownerOnly' => $written['ownerOnly'],
			'notReached' => $written['notReached'],
		];
	}//end federatedSummary()

	/**
	 * Load and check the caller's row, its path, the stage and the base
	 * versions; nothing is written but a stale stage being dropped.
	 *
	 * @param string $id The caller's row
	 * @param ShareSaveRequest $request The request
	 * @param string $userId The caller
	 * @param string[] $fields The fields the save changes
	 *
	 * @return array{0:ShareSavePath,1:ShareSaveEntries,2:DateTime|null,3:int} The path, the staged
	 *   entries followed by the request's, the stage's end and its chunk count
	 */
	private function open(string $id, ShareSaveRequest $request, string $userId, array $fields): array {
		$path = $this->scope->resolve(
			row: $this->secrets->loadForUpdate(id: $id, fields: $fields, userId: $userId),
			userId: $userId
		);

		$this->assertCopyEditorRequest(path: $path, request: $request);

		$entries = $request->entries;
		$expiresAt = null;
		$chunks = 0;
		if ($request->stageId !== null) {
			$staged = $this->stages->load(key: new StageKey(
				userId: $userId,
				secretId: $path->row->getId(),
				staged: new StagedBase(stageId: $request->stageId, base: $request->baseUpdatedAt, sourceBase: $request->sourceBaseUpdatedAt)
			));
			$entries = $staged['entries']->merge($request->entries);
			$expiresAt = $staged['expiresAt'];
			$chunks = $staged['chunks'];
		}

		$this->dropStageWhenStale(
			request: $request,
			step: function () use ($path, $request): void {
				$this->versions->assertBasesCurrent(path: $path, request: $request);
			}
		);

		// Before a stage's reach check too, so every call of a caller who does not own the source gets the one answer.
		$this->scope->assertMayNamePartners(path: $path, entries: $entries, userId: $userId);

		return [$path, $entries, $expiresAt, $chunks];
	}//end open()

	/**
	 * A copy editor must name the source version the edit was made from.
	 * Nothing to check for the owner saving the source itself.
	 *
	 * @param ShareSavePath $path The path
	 * @param ShareSaveRequest $request The request
	 *
	 * @throws ShareSaveRefusal source_base_required
	 *
	 * @return void
	 */
	private function assertCopyEditorRequest(ShareSavePath $path, ShareSaveRequest $request): void {
		if ($path->isCopyEditor() === false) {
			return;
		}

		if ($request->sourceBaseUpdatedAt === null) {
			throw new ShareSaveRefusal(
				error: 'source_base_required',
				message: 'sourceBaseUpdatedAt is required when saving through a copy'
			);
		}
	}//end assertCopyEditorRequest()

	/**
	 * The transaction body: lock both versions, check the write grade and the
	 * lists again under the lock, write every copy, every partner share and
	 * the row itself.
	 *
	 * @param ShareSavePath $path The path
	 * @param ShareSaveRequest $request The request
	 * @param ShareSaveWrite $save The patch, lists, caller, version and restore data to write
	 *
	 * @return array{secret:Secret,copies:int,federatedRows:list<FederatedShare>,ownerOnly:bool,notReached:int}
	 */
	private function write(
		ShareSavePath $path,
		ShareSaveRequest $request,
		ShareSaveWrite $save,
	): array {
		$this->lockVersions(path: $path, request: $request, savedAt: $save->terms->savedAt);
		$path = $this->scope->assertStillWriter(path: $path, userId: $save->terms->userId);
		$required = $this->scope->assertComplete(path: $path, entries: $save->entries, userId: $save->terms->userId);

		$copies = $this->writeCopies(scope: ['path' => $path, 'required' => $required], save: $save);
		$federatedRows = $this->writePartners(
			path: $path,
			required: $required['federated'],
			save: $save
		);

		$secret = $this->writeRow(path: $path, save: $save);

		$this->history->recordTeamWrite(
			path: $path,
			userId: $save->terms->userId,
			skipped: $save->entries->skipped,
			copies: $required['copies']
		);
		$this->dropStage(request: $request);

		$writtenCopies = $this->writtenCopyIds(save: $save, required: $required['copies']);

		return [
			'secret' => $secret,
			'copies' => $copies,
			'federatedRows' => $federatedRows,
			'ownerOnly' => $required['ownerOnly'],
			'notReached' => $this->scope->partnersNotReached(path: $path, copyIds: $writtenCopies, userId: $save->terms->userId),
		];
	}//end write()

	/**
	 * Write the copy blobs the caller is allowed to touch.
	 *
	 * @param array{path: ShareSavePath, required: array{copies: array<mixed>}} $scope The path, and what the lists require
	 * @param ShareSaveWrite                                                    $save  The write
	 *
	 * @return int How many copies were written
	 */
	private function writeCopies(array $scope, ShareSaveWrite $save): int {
		return $this->sync->writeCopyBlobs(
			source: $scope['path']->source,
			updates: $save->entries->copies,
			allowedIds: array_fill_keys(array_keys($scope['required']['copies']), true),
			write: new CopyBlobWrite(savedAt: $save->terms->savedAt, writerId: $save->terms->userId, restored: $this->restoredFields(save: $save))
		);
	}//end writeCopies()

	/**
	 * Write the row itself and record a restore when one happened.
	 *
	 * @param ShareSavePath $path The path
	 * @param ShareSaveWrite $save The write
	 *
	 * @return Secret The saved secret
	 */
	private function writeRow(ShareSavePath $path, ShareSaveWrite $save): Secret {
		// The row goes last, through the same path as PUT /secrets/{id}, so its
		// snapshot, policy checks and audit are the ones every edit gets.
		$secret = $this->secrets->updateEdit(
			id: $path->row->getId(),
			edit: new SecretEdit(
				data: $save->patch,
				userId: $save->terms->userId,
				savedAt: $save->terms->savedAt,
				restoring: $save->terms->version !== null
			)
		);

		if ($save->terms->version !== null) {
			$this->history->recordRestore(secret: $secret, version: $save->terms->version, userId: $save->terms->userId);
		}

		return $secret;
	}//end writeRow()

	/**
	 * The fields a restore writes back: the version's credentials, old values, not replacements.
	 *
	 * @param ShareSaveWrite $save The write
	 *
	 * @return string[]
	 */
	private function restoredFields(ShareSaveWrite $save): array {
		if ($save->terms->version === null) {
			return [];
		}

		return CredentialFields::CREDENTIALS;
	}//end restoredFields()

	/**
	 * Drop the stage a final call finished.
	 *
	 * @param ShareSaveRequest $request The request
	 *
	 * @return void
	 */
	private function dropStage(ShareSaveRequest $request): void {
		if ($request->stageId !== null) {
			$this->stages->drop(stageId: $request->stageId);
		}
	}//end dropStage()

	/**
	 * The ids of the copies this write was required to cover and has entries for.
	 *
	 * @param ShareSaveWrite $save The write
	 * @param array<string,mixed> $required The required copies, by id
	 *
	 * @return string[]
	 */
	private function writtenCopyIds(ShareSaveWrite $save, array $required): array {
		return array_values(array_intersect(array_column($save->entries->copies, 'secretId'), array_keys($required)));
	}//end writtenCopyIds()

	/**
	 * Write and suspend the partner shares. A share revoked between the
	 * completeness check and this write is not overwritten: the lists are
	 * checked again, which now finds them incomplete.
	 *
	 * @param ShareSavePath $path The path
	 * @param array<string,FederatedShare> $required The active partner shares, by id
	 * @param ShareSaveWrite $save The patch each partner that stores its new fields mirrors, the lists, caller,
	 *   version and the head's kept values
	 *
	 * @return list<FederatedShare> The written shares
	 *
	 * @throws NotFoundException When a share or its partner went away and the lists still look complete
	 * @throws ShareSaveRefusal `partner_upgrade_required` when a partner cannot store a value field it is sent,
	 *   `copy_fields_mismatch` when an entry does not mirror the patch, or a kept field of the head, for a
	 *   partner that stores the field; the transaction is rolled back with either
	 */
	private function writePartners(
		ShareSavePath $path,
		array $required,
		ShareSaveWrite $save,
	): array {
		$written = [];
		try {
			foreach ($save->entries->federated as $share) {
				try {
					$written[] = $this->federatedShares->writeCiphertext(
						row: $required[$share['shareId']],
						certFingerprint: $share['certFingerprint'],
						// An absent new field is left out, so the partner copy keeps its value.
						ciphertext: array_intersect_key($share, array_flip(Secret::VALUE_FIELDS)),
						write: new PartnerWrite(savedAt: $save->terms->savedAt, patch: $save->patch, kept: $save->terms->kept),
					);
				} catch (PartnerUpgradeRequiredException $tooOld) {
					throw new ShareSaveRefusal(
						error: PartnerUpgradeRequiredException::CODE,
						message: $tooOld->getMessage(),
						status: Http::STATUS_CONFLICT,
						details: ['shareId' => $share['shareId'], 'requiredVersion' => $tooOld->getRequiredVersion()],
					);
				}
			}

			foreach ($save->entries->suspend as $suspend) {
				$this->federatedShares->suspend(shareId: $suspend['shareId'], userId: $save->terms->userId, reason: $suspend['reason']);
			}
		} catch (NotFoundException $gone) {
			$this->scope->assertComplete(path: $path, entries: $save->entries, userId: $save->terms->userId);
			throw $gone;
		}

		return $written;
	}//end writePartners()

	/**
	 * Move the source and the row to `$savedAt` if they are still at their
	 * base versions. The source goes first on both paths, so an owner save and
	 * a copy save of the same secret wait for each other instead of deadlocking.
	 *
	 * @param ShareSavePath $path The path
	 * @param ShareSaveRequest $request The request
	 * @param DateTime $savedAt The new version
	 *
	 * @return void
	 *
	 * @throws StaleWriteException|ShareSaveRefusal When a version moved on
	 */
	private function lockVersions(ShareSavePath $path, ShareSaveRequest $request, DateTime $savedAt): void {
		$sourceBase = $request->sourceBaseUpdatedAt;
		if ($path->isCopyEditor() === true && $sourceBase !== null) {
			$sourceId = $path->source->getId();
			if ($this->secretMapper->advanceVersion(id: $sourceId, base: $sourceBase, savedAt: $savedAt) === 0) {
				throw $this->versions->staleSource(current: $this->reload(id: $sourceId));
			}
		}

		$rowId = $path->row->getId();
		if ($this->secretMapper->advanceVersion(id: $rowId, base: $request->baseUpdatedAt, savedAt: $savedAt) === 0) {
			// The source stays at its base: moving it is rolled back with this refusal.
			throw $this->versions->staleRow(path: $path, current: $this->reload(id: $rowId), sourceVersion: $sourceBase);
		}
	}//end lockVersions()

	/**
	 * Run a step; when it finds a version moved on, drop the stage before
	 * the refusal leaves, because its ciphertext was made from that version.
	 *
	 * @param ShareSaveRequest $request The request
	 * @param callable():T $step The step
	 *
	 * @return T
	 *
	 * @template T
	 */
	private function dropStageWhenStale(ShareSaveRequest $request, callable $step): mixed {
		try {
			return $step();
		} catch (StaleWriteException|ShareSaveRefusal $refusal) {
			$stale = ($refusal instanceof StaleWriteException) || $refusal->getError() === 'stale_source';
			if ($stale === true && $request->stageId !== null) {
				$this->stages->drop(stageId: $request->stageId);
			}

			throw $refusal;
		}
	}//end dropStageWhenStale()

	/**
	 * The version every row of the save gets: now, but always after both
	 * bases, because the column and the stale check count whole seconds.
	 *
	 * @param ShareSavePath $path The path
	 * @param ShareSaveRequest $request The request
	 *
	 * @return DateTime
	 */
	private function savedAt(ShareSavePath $path, ShareSaveRequest $request): DateTime {
		$floor = max(time(), $request->baseUpdatedAt->getTimestamp() + 1);
		if ($path->isCopyEditor() === true && $request->sourceBaseUpdatedAt !== null) {
			$floor = max($floor, $request->sourceBaseUpdatedAt->getTimestamp() + 1);
		}

		return new DateTime('@'.$floor);
	}//end savedAt()

	/**
	 * A row read again inside the transaction.
	 *
	 * @param string $id The secret ID
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When it was deleted meanwhile
	 */
	private function reload(string $id): Secret {
		try {
			return $this->secretMapper->findById($id);
		} catch (DoesNotExistException) {
			throw new NotFoundException(message: 'Secret not found');
		}
	}//end reload()

	/**
	 * Tell each partner instance to pull again. A failure leaves the
	 * notification queued on the row for the retry job.
	 *
	 * @param list<FederatedShare> $rows The written partner shares
	 *
	 * @return int How many were delivered now
	 */
	private function notify(array $rows): int {
		$notified = 0;
		foreach ($rows as $row) {
			try {
				if ($this->delivery->deliver(row: $row, type: FederatedNotificationDelivery::SHARE_UPDATED) === true) {
					$notified++;
				}
			} catch (Throwable) {
				// Committed and queued on the row: the retry job sends it.
			}
		}

		return $notified;
	}//end notify()
}//end class
