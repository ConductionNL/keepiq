<?php

/**
 * Keepiq Direct Share Registrar
 *
 * Bulk registration of DIRECT user-to-user shares from client-encrypted
 * blobs (bulk-actions §6.1/§7.1). For each row the server creates the
 * recipient's Secret copy from the pre-encrypted fields and links the
 * ShareTarget — idempotent, owner-scoped per item, and skip-not-fail so a
 * mixed selection never aborts the run. The server never sees plaintext
 * (ADR-003).
 *
 * Extracted from ShareService: bulk registration has its own report
 * shape, its own per-item guard vocabulary and its own recipient-copy
 * builder, none of which the single-share lifecycle uses.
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

use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretVersionLock;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Exception\StaleShareSourceException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Registers batches of pre-encrypted direct shares.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The registrar validates each
 *   row (owner, restriction, idempotency) and writes the copy, the share row,
 *   the restriction and the audit entry; each collaborator is one of those.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) Same cause: each refusal of a row is a status the batch reports,
 *   and the copy is minted and linked in one transaction (GHSA-m5p9-6pw7-pf3g).
 * @SuppressWarnings(PHPMD.TooManyMethods) 26 against a threshold of 25. The unit-size
 *   refactoring gave each refusal of a row its own small named check, so a row
 *   refusal reads as one line in refusalFor() and each check stays testable.
 */
class DirectShareRegistrar {

	/**
	 * The share audit trail.
	 *
	 * @var ShareAuditTrail
	 */
	private ShareAuditTrail $auditTrail;

	/**
	 * The source version check, made on first use.
	 *
	 * @var ShareSourceVersion|null
	 */
	private ?ShareSourceVersion $sourceVersions = null;

	/**
	 * Constructor for DirectShareRegistrar.
	 *
	 * @param ShareTargetMapper $mapper The share-target mapper
	 * @param ShareRowJudge $rowJudge Judged share rows (ShareRowJudge); every lookup of a share row goes through it
	 * @param SecretMapper $secretMapper The Secret mapper (owner lookups)
	 * @param RecipientSecretCopyFactory $copyFactory The recipient-copy factory
	 * @param NotificationService $notificationService The notification dispatcher
	 * @param ShareAuditTrail|null $auditTrail The share audit trail
	 * @param GroupShareMapper|null $groupShareMapper The group-share mapper (rows linked to a group share)
	 * @param ShareRestrictionResolver|null $restrictions Materialises use-only and end dates onto copies
	 * @param ShareAuthorizationService|null $authorization Owner-or-delegate check on the source secret
	 * @param IDBConnection|null $connection Wraps the copy mint and link insert in one transaction
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; the registration behaviour carries the spec anchors.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Constructor DI list: the registrar reads and writes share rows
	 *   (the mapper and the required judge), the copies and the restrictions, and audits and notifies each share.
	 */
	public function __construct(
		private ShareTargetMapper $mapper,
		private ShareRowJudge $rowJudge,
		private SecretMapper $secretMapper,
		private RecipientSecretCopyFactory $copyFactory,
		private NotificationService $notificationService,
		?ShareAuditTrail $auditTrail = null,
		private ?GroupShareMapper $groupShareMapper = null,
		private ?ShareRestrictionResolver $restrictions = null,
		private ?ShareAuthorizationService $authorization = null,
		private ?IDBConnection $connection = null,
	) {
		$this->auditTrail = ($auditTrail ?? new ShareAuditTrail());
	}//end __construct()

	/**
	 * Register a batch of DIRECT user-to-user shares from client-encrypted
	 * blobs: idempotent (an existing share reports `exists`), owner-scoped
	 * per item, and skip-not-fail for ineligible rows. Mirrors the
	 * team-folder fan-out registration.
	 *
	 * @param string $userId The sharing owner
	 * @param array<int,array<string,mixed>> $shares Rows {sourceSecretId, targetUserId, encryptedKey,
	 *   encryptedLogin?, encryptedAdditionalFields?, encryptedTotp?, encryptedPasskeys?, groupShareId?, useOnly?, expiresAt?}
	 *
	 * @return array<int,array{sourceSecretId:string,targetUserId:string,status:string,recipientSecretId?:string}>
	 *
	 * @spec openspec/specs/bulk-actions/spec.md#requirement-the-four-bulk-operations
	 * @spec openspec/specs/sharing-group/spec.md#requirement-share-with-a-group
	 * @spec openspec/changes/archive/2026-10-04-sharing-use-only-and-expiring-shares/tasks.md#task-2.1
	 */
	public function registerDirectShares(string $userId, array $shares): array {
		$report = [];
		$newRecipients = [];
		foreach ($shares as $row) {
			$entry = $this->registerDirectShare(userId: $userId, row: $row);
			$report[] = $entry;
			if ($entry['status'] === 'created') {
				$newRecipients[$entry['targetUserId']][] = $entry;
			}
		}

		// One notification per recipient per run — not per secret. A recipient
		// who got one secret reads its name and opens their copy from it.
		foreach ($newRecipients as $recipientId => $entries) {
			$this->notificationService->notify(
				subject: 'secret_shared',
				recipientId: (string)$recipientId,
				params: $this->sharedNotificationParams(userId: $userId, entries: $entries),
			);
		}

		return $report;
	}//end registerDirectShares()

	/**
	 * The parameters of a recipient's "shared with you" notification: the
	 * sharer, and when this run gave them one secret, its name and their copy.
	 *
	 * @param string $userId The sharing owner
	 * @param array<int,array<string,string>> $entries The recipient's created report entries
	 *
	 * @return array<string,string>
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-notification-on-share-received
	 */
	private function sharedNotificationParams(string $userId, array $entries): array {
		$params = ['shared_by' => $userId];
		if (count($entries) !== 1) {
			return $params;
		}

		try {
			$params['secret_name'] = $this->secretMapper->findById($entries[0]['sourceSecretId'])->getName();
		} catch (\Throwable) {
			return $params;
		}

		$params['secret_id'] = (string)($entries[0]['recipientSecretId'] ?? '');
		return $params;
	}//end sharedNotificationParams()

	/**
	 * The active-suite PEM certificate of a share recipient — public key
	 * material only (needed client-side to encrypt the copy; ADR-003).
	 *
	 * @param string $targetUserId The prospective recipient
	 *
	 * @return string|null The PEM certificate (null = no active suite)
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
	 */
	public function recipientCertificate(string $targetUserId): ?string {
		return $this->copyFactory->certificateFor(targetUserId: $targetUserId);
	}//end recipientCertificate()

	/**
	 * The active certificates of several prospective recipients.
	 *
	 * @param string[] $targetUserIds The prospective recipients
	 *
	 * @return array<string,string> PEM certificate, keyed by user ID
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-recipient-shareability-lookup
	 */
	public function recipientCertificates(array $targetUserIds): array {
		return $this->copyFactory->certificatesFor(targetUserIds: $targetUserIds);
	}//end recipientCertificates()

	/**
	 * Validate one bulk-share row and, when it is well-formed, register it.
	 *
	 * Skip-not-fail: every rejection is reported as a status so a mixed
	 * selection never aborts the run.
	 *
	 * @param string $userId The sharing owner
	 * @param array<string,mixed> $row One {sourceSecretId, targetUserId, encryptedKey, ...} row
	 *
	 * @return array{sourceSecretId:string,targetUserId:string,status:string,recipientSecretId?:string}
	 */
	private function registerDirectShare(string $userId, array $row): array {
		$share = new DirectShareRow(
			userId: $userId,
			sourceSecretId: (string)($row['sourceSecretId'] ?? ''),
			targetUserId: (string)($row['targetUserId'] ?? ''),
			encryptedKey: (string)($row['encryptedKey'] ?? ''),
			row: $row,
		);
		if ($share->isIncomplete() === true) {
			return $share->outcome(status: 'invalid');
		}

		if ($share->targetUserId === $userId) {
			return $share->outcome(status: 'self');
		}

		return $this->createDirectShare(share: $share);
	}//end registerDirectShare()

	/**
	 * Create the recipient copy and the ShareTarget row for one validated
	 * bulk-share row, enforcing the owner guard and idempotency.
	 *
	 * @param DirectShareRow $share The validated row
	 *
	 * @return array{sourceSecretId:string,targetUserId:string,status:string,recipientSecretId?:string}
	 */
	private function createDirectShare(DirectShareRow $share): array {
		$mint = $this->admit(share: $share);
		if ($mint instanceof DirectShareMint === false) {
			return $mint;
		}

		$status = $this->preflightStatus(mint: $mint);
		if ($status !== null) {
			return $share->outcome(status: $status);
		}

		try {
			$copy = $this->mintAndLink(mint: $mint);
		} catch (StaleShareSourceException $stale) {
			return $share->stale(current: $stale->currentVersion());
		}

		if (is_string($copy) === true) {
			return $share->outcome(status: $copy);
		}

		$this->auditTrail->recordBulkShareGranted(
			userId: $share->userId,
			sourceSecretId: $mint->source->getId(),
			secretName: $mint->source->getName(),
			recipientId: $share->targetUserId,
		);

		return $share->created(copy: $copy);
	}//end createDirectShare()

	/**
	 * Resolve a row's source and restriction into the mint, or the outcome that refuses it.
	 *
	 * @param DirectShareRow $share The validated row
	 *
	 * @return DirectShareMint|array{sourceSecretId:string,targetUserId:string,status:string}
	 */
	private function admit(DirectShareRow $share): DirectShareMint|array {
		// Per-item owner guard: a foreign secret is skipped, never a
		// whole-batch failure and never an oracle. A use-only or expiring
		// copy is never a share source (D4), and a malformed restriction is
		// reported, not guessed.
		$source = $this->loadOwnedSource(sourceSecretId: $share->sourceSecretId, userId: $share->userId);
		$restriction = $this->parseRestriction(row: $share->row);
		$refusal = $this->refusalFor(source: $source, restriction: $restriction, userId: $share->userId, row: $share->row);
		if ($refusal !== null || $source === null || $restriction === null) {
			return $share->outcome(status: ($refusal ?? 'invalid'));
		}

		return new DirectShareMint(share: $share, source: $source, restriction: $restriction);
	}//end admit()

	/**
	 * The status that ends a row before anything is minted: it already exists, or it names no source version.
	 *
	 * @param DirectShareMint $mint The row and its resolved source
	 *
	 * @return string|null `exists`, `invalid` or null when the row may be minted
	 */
	private function preflightStatus(DirectShareMint $mint): ?string {
		if ($this->alreadyShared(mint: $mint) === true) {
			return 'exists';
		}

		if ($this->sourceVersions()?->sent(row: $mint->share->row) === '') {
			return 'invalid';
		}

		return null;
	}//end preflightStatus()

	/**
	 * Idempotency: a live share of the source with this recipient, of any
	 * provenance, is `exists`; a quarantined row does not count.
	 *
	 * @param DirectShareMint $mint The row and its resolved source
	 *
	 * @return bool
	 */
	private function alreadyShared(DirectShareMint $mint): bool {
		try {
			$this->mapper->findBySourceSecretAndTargetUser(
				sourceSecretId: $mint->source->getId(),
				targetUserId: $mint->share->targetUserId
			);
			return true;
		} catch (DoesNotExistException) {
			// No existing share — create below.
			return false;
		}
	}//end alreadyShared()

	/**
	 * Mint the recipient copy, link it and give it its restriction in one
	 * transaction: if the link insert fails the minted copy is rolled back
	 * with it, so a decryptable copy is never left behind with no share row to
	 * revoke it, and a use-only or expiring share never commits a full copy
	 * (GHSA-m5p9-6pw7-pf3g).
	 *
	 * @param DirectShareMint $mint The row, its resolved source and its restriction
	 *
	 * @return Secret|string The copy, or the status when neither it nor its row was written:
	 *   `copy_fields_mismatch` when the row's totp or passkeys does not mirror the source's, `no_suite`, `exists`
	 *
	 * @throws StaleShareSourceException When the row names a source version that is no longer current; nothing is written
	 */
	private function mintAndLink(DirectShareMint $mint): Secret|string {
		// A copy without the source's TOTP seed or passkeys, or with ones it
		// does not hold, would show the recipient another value.
		if ((new CredentialFields())->notMirrored(source: $mint->source, copy: $mint->share->carriedFields()) !== []) {
			return 'copy_fields_mismatch';
		}

		$this->connection?->beginTransaction();
		try {
			$this->assertSourceCurrent(mint: $mint);
			$copy = $this->mintCopy(mint: $mint);
			if ($copy === null) {
				$this->connection?->rollBack();
				return 'no_suite';
			}

			$persisted = $this->mapper->insert($this->shareTargetFor(mint: $mint, copy: $copy));
			$this->restrictions?->resolveMinted(target: $persisted);
			$this->connection?->commit();
		} catch (Throwable $exception) {
			$this->connection?->rollBack();

			return $this->existsOrRethrow(exception: $exception);
		}//end try

		return $copy;
	}//end mintAndLink()

	/**
	 * The `exists` status for a unique-index violation, otherwise the exception again.
	 *
	 * Defensive guard for the unique index on secret_id: if a copy is somehow already linked to a share,
	 * report it as an existing share rather than a 500; the copy minted by the caller is gone with its rollback.
	 *
	 * @param Throwable $exception What the mint and link threw
	 *
	 * @return string The status `exists`
	 *
	 * @throws Throwable The exception, when it is not a unique-index violation
	 */
	private function existsOrRethrow(Throwable $exception): string {
		if ($exception instanceof DbException
			&& $exception->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION
		) {
			return 'exists';
		}

		throw $exception;
	}//end existsOrRethrow()

	/**
	 * The source version check over this registrar's connection, made on first use; none without one.
	 *
	 * @return ShareSourceVersion|null
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-share-is-made-from-the-current-version
	 */
	private function sourceVersions(): ?ShareSourceVersion {
		if ($this->connection === null) {
			return null;
		}

		return $this->sourceVersions ??= new ShareSourceVersion(locks: new SecretVersionLock(db: $this->connection));
	}//end sourceVersions()

	/**
	 * Refuse a row encrypted from an older version of the row it was encrypted from, under the source's row
	 * lock, the lock a share-save takes first. That is the source itself, or the caller's own copy of it when a
	 * delegate shares from their copy: a share-save writes that copy in the same transaction, so its version
	 * is read after the source's lock, in the order a share-save takes them. A row that names no version (an
	 * older client) is not checked.
	 *
	 * @param DirectShareMint $mint The row and its resolved source
	 *
	 * @return void
	 *
	 * @throws StaleShareSourceException When the row it was encrypted from moved on since
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-share-is-made-from-the-current-version
	 */
	private function assertSourceCurrent(DirectShareMint $mint): void {
		$versions = $this->sourceVersions();
		$sent     = $versions?->sent(row: $mint->share->row);
		if ($versions === null || $sent === null || $sent === '') {
			return;
		}

		$current = $versions->lockedVersion(sourceId: $mint->source->getId(), readId: $mint->share->sourceSecretId);
		if ($versions->isCurrent(sent: $sent, current: $current) === false) {
			throw new StaleShareSourceException(current: $current);
		}
	}//end assertSourceCurrent()

	/**
	 * Mint the recipient's copy of the source from the row's ciphertexts.
	 *
	 * @param DirectShareMint $mint The row and its resolved source
	 *
	 * @return Secret|null The copy, or null when the recipient has no active suite
	 */
	private function mintCopy(DirectShareMint $mint): ?Secret {
		$row  = $mint->share->row;
		$blob = fn (string $field): ?string => $this->optionalString(value: ($row[$field] ?? null));

		return $this->copyFactory->createCopy(
			source: $mint->source,
			ciphertext: new RecipientCiphertext(
				recipientId: $mint->share->targetUserId, key: $mint->share->encryptedKey,
				login: $blob('encryptedLogin'), additionalFields: $blob('encryptedAdditionalFields'),
				totp: $blob('encryptedTotp'), passkeys: $blob('encryptedPasskeys')
			)
		);
	}//end mintCopy()

	/**
	 * The ShareTarget row linking the source to the recipient's copy. A
	 * group-linked row takes its restriction from the group share.
	 *
	 * @param DirectShareMint $mint The row, its resolved source and its restriction
	 * @param Secret $copy The recipient's copy
	 *
	 * @return ShareTarget
	 */
	private function shareTargetFor(DirectShareMint $mint, Secret $copy): ShareTarget {
		$entity = new ShareTarget();
		$entity->setId(Uuid::uuid4()->toString());
		$entity->setSourceSecretId($mint->source->getId());
		$entity->setTargetUserId($mint->share->targetUserId);
		$entity->setSecretId($copy->getId());
		$entity->setGroupShareId($this->optionalString(value: ($mint->share->row['groupShareId'] ?? null)));
		$entity->setCreatedBy($mint->share->userId);
		$entity->setCreatedAt(new DateTime());
		if ($entity->getGroupShareId() === null) {
			$entity->setUseOnly($mint->restriction->useOnly);
			$entity->setExpiresAt($mint->restriction->expiresAt);
		}

		return $entity;
	}//end shareTargetFor()

	/**
	 * The source secret the caller may share — one they own or hold an active
	 * delegation on — or null. An active delegate may create shares exactly as
	 * the owner can (user-sharing: Who may create a share), matching the group
	 * share path, and may name their own received copy, which resolves to its
	 * source; without the authorization service wired the check falls back
	 * to plain ownership.
	 *
	 * @param string $sourceSecretId The source secret, or a delegate's own copy of it
	 * @param string $userId The sharing owner or delegate
	 *
	 * @return Secret|null
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-share-a-secret
	 */
	private function loadOwnedSource(string $sourceSecretId, string $userId): ?Secret {
		try {
			$source = $this->secretMapper->findById($sourceSecretId);
		} catch (DoesNotExistException) {
			return null;
		}

		if ($this->authorization === null) {
			return $this->ownedBy(secret: $source, userId: $userId);
		}

		$source = $this->authorization->resolveShareSource(secret: $source, userId: $userId);
		if ($this->authorization->isOwnerOrDelegate(secret: $source, userId: $userId) === false) {
			return null;
		}

		return $source;
	}//end loadOwnedSource()

	/**
	 * The secret when the user owns it outright, else null.
	 *
	 * @param Secret $secret The secret
	 * @param string $userId The sharing owner
	 *
	 * @return Secret|null
	 */
	private function ownedBy(Secret $secret, string $userId): ?Secret {
		if ($secret->getOwnerType() === 'user' && $secret->getOwnerId() === $userId) {
			return $secret;
		}

		return null;
	}//end ownedBy()

	/**
	 * A row's use-only flag and end date, or null when the date is refused.
	 *
	 * @param array<string,mixed> $row The row
	 *
	 * @return ShareRestriction|null
	 *
	 * @spec openspec/changes/archive/2026-10-04-sharing-use-only-and-expiring-shares/tasks.md#task-2.1
	 */
	private function parseRestriction(array $row): ?ShareRestriction {
		try {
			return (new ShareRestrictionRules())->fromRequest(
				useOnly: ($row['useOnly'] ?? false),
				expiresAt: ($row['expiresAt'] ?? null),
				now: new DateTime('now', new DateTimeZone('UTC'))
			);
		} catch (InvalidArgumentException) {
			return null;
		}
	}//end parseRestriction()

	/**
	 * The status a row is refused with, or null when it may proceed.
	 *
	 * @param Secret|null $source The caller's own source, or null
	 * @param ShareRestriction|null $restriction The parsed restriction, or null
	 * @param string $userId The sharing owner or delegate
	 * @param array<string,mixed> $row The row (its optional groupShareId)
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/use-only-shares/spec.md#requirement-the-server-refuses-what-it-can-enforce
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	private function refusalFor(?Secret $source, ?ShareRestriction $restriction, string $userId, array $row): ?string {
		if ($source === null) {
			return 'not_owned';
		}

		return $this->copyRefusal(source: $source, userId: $userId)
			?? $this->restrictionRefusal(restriction: $restriction)
			?? $this->groupShareRefusal(source: $source, row: $row);
	}//end refusalFor()

	/**
	 * Why the source or the caller's own grant keeps the row from being minted, or null.
	 *
	 * @param Secret $source The caller's own source
	 * @param string $userId The sharing owner or delegate
	 *
	 * @return string|null
	 */
	private function copyRefusal(Secret $source, string $userId): ?string {
		$sourceRefusal = $this->sourceRefusal(source: $source);
		if ($sourceRefusal !== null) {
			return $sourceRefusal;
		}

		// A delegate borrows the owner's authority but keeps their own copy's
		// limits: a use-only, expiring or read-only copy may not mint a full one
		// (GHSA-m5p9-6pw7-pf3g).
		return $this->callerCopyRefusal(source: $source, userId: $userId);
	}//end copyRefusal()

	/**
	 * `invalid` when the row's restriction did not parse.
	 *
	 * @param ShareRestriction|null $restriction The parsed restriction, or null
	 *
	 * @return string|null
	 */
	private function restrictionRefusal(?ShareRestriction $restriction): ?string {
		if ($restriction === null) {
			return 'invalid';
		}

		return null;
	}//end restrictionRefusal()

	/**
	 * `invalid` when the row's group share is not the source's own.
	 *
	 * @param Secret $source The caller's own source
	 * @param array<string,mixed> $row The row (its optional groupShareId)
	 *
	 * @return string|null
	 */
	private function groupShareRefusal(Secret $source, array $row): ?string {
		if ($this->groupShareMatches(sourceSecretId: $source->getId(), row: $row) === false) {
			return 'invalid';
		}

		return null;
	}//end groupShareRefusal()

	/**
	 * Why the source itself cannot be shared: a restricted copy, a row the scan
	 * has not judged yet, or a received copy. Null when it may be a source.
	 *
	 * @param Secret $source The source secret
	 *
	 * @return string|null `restricted`, `share_scan_pending`, `not_shareable` or null
	 */
	private function sourceRefusal(Secret $source): ?string {
		if ($source->isRestrictedCopy() === true) {
			return 'restricted';
		}

		// Only an original may be a share source: a received copy (one that is
		// itself a share target's recipient secret) is never one, so a recipient
		// can never re-share what was shared with them (user-sharing: Share a Secret).
		// A delegate's own copy was already resolved to its source.
		$verdict = $this->rowJudge->forCopy(copy: $source);
		if ($verdict->awaitsTheScan() === true) {
			// The row naming the source waits for the scan, as on the other share paths.
			return 'share_scan_pending';
		}

		if ($verdict->countsAsCopy() === true) {
			return 'not_shareable';
		}

		return null;
	}//end sourceRefusal()

	/**
	 * Why the caller's own grant keeps them from minting a full copy, or null
	 * when it does not. The owner is judged by the source itself and never
	 * refused this way; a delegate is judged by the copy their delegation sits
	 * on, and one with no copy or two is `restricted`
	 * (ShareAuthorizationService::assertMayShareOnward()). A delegate whose
	 * copy's row the pending quarantine scan cannot judge gets
	 * `share_scan_pending`, as when they name that copy itself.
	 *
	 * @param Secret $source The source secret
	 * @param string $userId The sharing owner or delegate
	 *
	 * @return string|null `restricted`, `share_scan_pending` or null
	 *
	 * @spec openspec/specs/expiring-shares/spec.md#requirement-an-expiring-copy-cannot-be-shared-onward
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	private function callerCopyRefusal(Secret $source, string $userId): ?string {
		if ($this->ownedBy(secret: $source, userId: $userId) !== null) {
			return null;
		}

		if ($this->authorization === null) {
			return 'restricted';
		}

		return $this->authorization->onwardRefusal(source: $source, userId: $userId);
	}//end callerCopyRefusal()

	/**
	 * Whether a row's optional groupShareId names a group share of the SAME
	 * source secret. A row without one matches; an unknown group share, one
	 * of another secret, or no mapper to check with does not (fail closed).
	 *
	 * @param string $sourceSecretId The row's source secret, after a delegate's copy resolved to it
	 * @param array<string,mixed> $row The row
	 *
	 * @return bool
	 */
	private function groupShareMatches(string $sourceSecretId, array $row): bool {
		$groupShareId = $this->optionalString(value: ($row['groupShareId'] ?? null));
		if ($groupShareId === null) {
			return true;
		}

		if ($this->groupShareMapper === null) {
			return false;
		}

		try {
			$groupShare = $this->groupShareMapper->findById($groupShareId);
		} catch (DoesNotExistException) {
			return false;
		}

		return $groupShare->getSecretId() === $sourceSecretId;
	}//end groupShareMatches()

	/**
	 * Normalise an optional blob value to a non-empty string or null.
	 *
	 * @param mixed $value The raw value
	 *
	 * @return string|null
	 */
	private function optionalString(mixed $value): ?string {
		if (is_string($value) === true && $value !== '') {
			return $value;
		}

		return null;
	}//end optionalString()
}//end class
