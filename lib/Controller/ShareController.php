<?php

/**
 * Keepiq Share Controller
 *
 * Authenticated API controller for user-to-user secret-share CRUD
 * (scaffold). The full sharing flow (group expansion, delegation,
 * sync-on-update) is deferred to the implement-user-sharing build cycle.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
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

namespace OCA\Keepiq\Controller;

use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Keepiq\Attribute\VaultKeyProofRequired;
use OCA\Keepiq\Exception\ConflictException;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\ShareServiceInterface;
use OCA\Keepiq\Kernel\Contracts\VaultKeyProofServiceInterface;
use OCA\Keepiq\Service\ShareRestriction;
use OCA\Keepiq\Service\ShareRestrictionRules;
use OCA\Keepiq\Support\MessageResponse;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Authenticated API controller for ShareTarget CRUD.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) One public method per share
 *   operation; the use-only change added the restriction update.
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) A revoke of a quarantined
 *   share (GHSA-m5p9-6pw7-pf3g) gets its own 409, which takes its own exception.
 */
class ShareController extends OCSController {
	/**
	 * The most recipients recipientCertificates() will probe in one request.
	 *
	 * A limit on how many distinct people one lookup may ask about, not a
	 * defensive bound on input size: the endpoint fans out to a single IN
	 * query and deduplication is linear, so the work is proportional to what
	 * was actually asked. 100 comfortably covers a sharee-search page, which
	 * is where the ids come from.
	 *
	 * @var int
	 */
	private const MAX_RECIPIENT_PROBE = 100;

	/**
	 * Constructor for ShareController.
	 *
	 * @param IRequest $request The request object
	 * @param ShareServiceInterface $shareService The share service
	 * @param IUserSession $userSession The user session
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private ShareServiceInterface $shareService,
		private IUserSession $userSession,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * List share targets for a source secret.
	 *
	 * @param string $secretId The source secret ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-user-sharing/tasks.md#task-9.1
	 */
	#[NoAdminRequired]
	public function index(string $secretId): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$shares = $this->shareService->listSharesForSecret(
			sourceSecretId: $secretId,
			userId: $user->getUID()
		);

		return new JSONResponse(
			data: array_map(
				static fn ($share) => $share->jsonSerialize(),
				$shares
			)
		);
	}//end index()

	/**
	 * Change the use-only flag and end date of a direct share. Owner or
	 * delegate only; the recipient is refused, because the source is not
	 * theirs.
	 *
	 * @param string $id The share-target row ID
	 * @param bool $useOnly Whether the recipient may only use the value
	 * @param string|null $expiresAt When the recipient's access ends (ISO 8601, null clears it)
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 403 409
	 *
	 * @spec openspec/changes/archive/2026-10-04-sharing-use-only-and-expiring-shares/tasks.md#task-2.1
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $useOnly is a request body
	 *   field the server stores, not a mode switch.
	 */
	#[NoAdminRequired]
	public function update(string $id, bool $useOnly = false, ?string $expiresAt = null): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$restriction = (new ShareRestrictionRules())->fromRequest(
				useOnly: $useOnly,
				expiresAt: $expiresAt,
				now: new DateTime('now', new DateTimeZone('UTC'))
			);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}

		return $this->applyRestriction(shareId: $id, restriction: $restriction);
	}//end update()

	/**
	 * Store a share's restriction for the session user and answer with the share, or with the refusal.
	 *
	 * @param string           $shareId     The share-target row ID
	 * @param ShareRestriction $restriction The validated restriction
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-user-sharing/tasks.md#task-9.1
	 */
	private function applyRestriction(string $shareId, ShareRestriction $restriction): JSONResponse {
		try {
			$share = $this->shareService->updateRestriction(
				shareId: $shareId,
				restriction: $restriction,
				userId: (string) $this->userSession->getUser()?->getUID()
			);
		} catch (ForbiddenException | ConflictException | InvalidArgumentException $e) {
			return $this->restrictionRefusal(error: $e);
		}

		return new JSONResponse(data: $share->jsonSerialize());
	}//end applyRestriction()

	/**
	 * Map a refused restriction update to its response.
	 *
	 * A delegate's copy from another organisation and an invalid restriction are forbidden;
	 * a share still being scanned or quarantined is a conflict.
	 *
	 * @param ForbiddenException|ConflictException|InvalidArgumentException $error The refusal
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-user-sharing/tasks.md#task-9.1
	 */
	private function restrictionRefusal(ForbiddenException|ConflictException|InvalidArgumentException $error): JSONResponse {
		if ($error instanceof ShareScanPendingException) {
			return new JSONResponse(
				data: ['error' => 'share_scan_pending', 'message' => $error->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		}

		if ($error instanceof ConflictException) {
			return new JSONResponse(
				data: ['error' => 'share_quarantined', 'message' => $error->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		}

		return new JSONResponse(data: ['message' => $error->getMessage()], statusCode: Http::STATUS_FORBIDDEN);
	}//end restrictionRefusal()

	/**
	 * Revoke a share target.
	 *
	 * @param string $id The share-target row ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-user-sharing/tasks.md#task-9.1
	 */
	#[NoAdminRequired]
	public function destroy(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->shareService->revokeShare(shareId: $id, userId: $user->getUID());
		} catch (ShareScanPendingException $e) {
			return new JSONResponse(
				data: ['error' => 'share_scan_pending', 'message' => $e->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		} catch (ConflictException $e) {
			return new JSONResponse(
				data: ['error' => 'share_quarantined', 'message' => $e->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse(data: ['status' => 'deleted']);
	}//end destroy()

	/**
	 * Register a batch of DIRECT user shares from client-encrypted blobs
	 * (bulk-actions §6.1/§7.1). Idempotent per (secret × recipient); the
	 * per-item report never aborts on a skipped row.
	 *
	 * @param array $shares Rows {sourceSecretId, targetUserId, encryptedKey, encryptedLogin?, encryptedAdditionalFields?,
	 *   encryptedTotp?, encryptedPasskeys?}
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/bulk-actions/specs/bulk-actions/spec.md#requirement-bulk-share
	 * @spec openspec/specs/user-sharing/spec.md#requirement-sharing-with-a-new-party-requires-a-verified-key-proof
	 */
	#[NoAdminRequired]
	#[VaultKeyProofRequired(purpose: VaultKeyProofServiceInterface::PURPOSE_SHARE_REGISTER_BATCH)]
	public function registerBatch(array $shares = []): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$report = $this->shareService->registerDirectShares(userId: $user->getUID(), shares: $shares);

		return new JSONResponse(data: ['items' => $report]);
	}//end registerBatch()

	/**
	 * The active-suite certificate of a prospective recipient — public
	 * key material only, needed client-side to encrypt the copy.
	 *
	 * @param string $userId The prospective recipient
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @no-admin-idor-exempt public-key distribution. The only thing returned is
	 * EncryptionSuite::getCertificate() — the PUBLIC half of the recipient's
	 * suite, and never any private material. Any authenticated user must be
	 * able to fetch any recipient's certificate, because that certificate is
	 * precisely what the browser needs in order to encrypt a secret TO them;
	 * withholding it would not protect anything and would break sharing.
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-recipient-shareability-lookup
	 */
	#[NoAdminRequired]
	public function recipientCertificate(string $userId = ''): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		// Optional in the signature so a call without it reaches this line: a required parameter the
		// request lacks is refused by the framework with an empty HTML 400 the client cannot read.
		if (trim($userId) === '') {
			return new JSONResponse(data: ['message' => 'userId is required'], statusCode: Http::STATUS_BAD_REQUEST);
		}

		// Goes through the batch lookup so both endpoints resolve a recipient
		// by exactly one code path and cannot drift apart.
		$certificates = $this->shareService->recipientCertificates(targetUserIds: [$userId]);
		$certificate = ($certificates[$userId] ?? null);
		if ($certificate === null) {
			return new JSONResponse(
				data: ['message' => 'Recipient has no active encryption suite'],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		return new JSONResponse(data: ['userId' => $userId, 'certificate' => $certificate]);
	}//end recipientCertificate()

	/**
	 * The active-suite certificates of several prospective recipients.
	 *
	 * Batch form of recipientCertificate(), so a share dialog offering a list
	 * of candidates does not need one request per candidate.
	 *
	 * IT PROBES, IT DOES NOT ENUMERATE. The caller supplies the candidate
	 * ids — in practice from Nextcloud's own sharee search, which is already
	 * permission-filtered — and learns nothing about any user it did not
	 * already name. There is deliberately no endpoint that LISTS the users
	 * holding a suite: certificates are public keys and safe to hand out, but
	 * "who has a keepiq vault" is a membership disclosure gated by no sharing
	 * permission, and a list endpoint would leak it to every authenticated
	 * account.
	 *
	 * A NON-SHAREABLE RECIPIENT AND AN UNKNOWN ONE ARE REPORTED IDENTICALLY,
	 * on purpose. Distinguishing them would turn this into a user-existence
	 * oracle for any authenticated caller, and the single-recipient endpoint
	 * already collapses both into one 404, so nothing is gained by splitting
	 * them here.
	 *
	 * @param string[] $userIds The prospective recipients
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @no-admin-idor-exempt public-key distribution, same as
	 * recipientCertificate(). The only per-recipient value returned is
	 * EncryptionSuite::getCertificate() — the PUBLIC half of the suite, never
	 * any private material — and that certificate is precisely what the
	 * browser needs in order to encrypt a secret TO that recipient.
	 * Withholding it would not protect anything and would break sharing.
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-recipient-shareability-lookup
	 */
	#[NoAdminRequired]
	public function recipientCertificates(array $userIds): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$requested = $this->normaliseUserIds(userIds: $userIds);

		if ($requested === []) {
			return new JSONResponse(
				data: ['message' => 'userIds must contain at least one user id'],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		// The bound is on DISTINCT recipients, which is the thing a caller can
		// reason about: "this secret may not go to more than N people". It is
		// checked after deduplication because a list naming the same person
		// twice is asking about one person, and normaliseUserIds() is now cheap
		// enough that reaching this point costs nothing worth guarding.
		if (count($requested) > self::MAX_RECIPIENT_PROBE) {
			return new JSONResponse(
				data: [
					'message' => sprintf(
						'At most %d distinct recipients may be looked up at once, %d given',
						self::MAX_RECIPIENT_PROBE,
						count($requested)
					),
				],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		$certificates = $this->shareService->recipientCertificates(targetUserIds: $requested);

		return new JSONResponse(data: ['recipients' => $this->recipientRows(requested: $requested, certificates: $certificates)]);
	}//end recipientCertificates()

	/**
	 * One shareability row per requested recipient, in request order.
	 *
	 * @param string[] $requested The distinct user ids asked about
	 * @param array<string, mixed> $certificates The certificate per shareable user id
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function recipientRows(array $requested, array $certificates): array {
		$recipients = [];
		foreach ($requested as $userId) {
			$certificate = ($certificates[$userId] ?? null);

			if ($certificate === null) {
				$recipients[] = ['userId' => $userId, 'shareable' => false, 'reason' => 'no_active_suite'];
				continue;
			}

			$recipients[] = ['userId' => $userId, 'shareable' => true, 'certificate' => $certificate];
		}

		return $recipients;
	}//end recipientRows()

	/**
	 * The write context of a secret for the current user
	 * (folder-permission-grades §4): source resolution + effective grade
	 * + the owner-row material a write-grade fan-out needs. A caller who
	 * does not reach the secret gets the 404 of an unknown id.
	 *
	 * @param string $id The secret (source or recipient copy) UUID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/folder-permission-grades/spec.md#requirement-a-write-grade-member-may-update-a-folder-secret-for-all-recipients
	 * @spec openspec/specs/sharing-group/spec.md#requirement-a-group-member-saves-for-everyone-it-is-shared-with
	 */
	#[NoAdminRequired]
	public function writeContext(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			return new JSONResponse(
				data: $this->shareService->writeContext(secretId: $id, userId: $user->getUID())
			);
		} catch (ShareScanPendingException $exception) {
			return new JSONResponse(
				data: ['error' => 'share_scan_pending', 'message' => $exception->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		} catch (InvalidArgumentException) {
			return new JSONResponse(data: ['message' => 'Not found'], statusCode: Http::STATUS_NOT_FOUND);
		}
	}//end writeContext()
	/**
	 * Reduce a raw id list to the distinct non-empty strings it contains.
	 *
	 * First-seen order is preserved as a convenience, but it is NOT a
	 * positional contract: duplicates and non-string entries are dropped, so
	 * the result can be shorter than the input. Callers correlate by `userId`.
	 *
	 * @param array<mixed> $userIds The raw ids as submitted.
	 *
	 * @return string[] The distinct ids, in the order first seen.
	 */
	private function normaliseUserIds(array $userIds): array {
		// Deduplication is array_unique's job: it keeps the FIRST occurrence and
		// the original order, which is exactly the semantics wanted here. The hand-rolled loop this
		// replaces called in_array() against a growing array, making the walk
		// quadratic in the number of distinct ids.
		//
		// Not a keyed set. PHP coerces an array key that is a CANONICAL decimal
		// integer string, so a user id of "123" or "-7" comes back from
		// array_keys() as an int, while "0123", "007" and "1e3" stay strings.
		// Nextcloud user ids may be numeric, so the ones that survive and the
		// ones that change type would depend on the id - which is worse than
		// if it broke uniformly.
		return array_values(
			array_unique(
				array_filter(
					$userIds,
					static fn (mixed $candidate): bool => (is_string($candidate) === true && $candidate !== '')
				)
			)
		);
	}//end normaliseUserIds()
}//end class
