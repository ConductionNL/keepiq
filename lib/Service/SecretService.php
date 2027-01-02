<?php

/**
 * Keepiq Secret Service
 *
 * Business logic for the Secret entity: create (with encryption-suite link
 * and write-lock check), read (with revoked-suite blocking), update,
 * delete (cascading to link shares), list (paginated/filtered/sorted with
 * blocked-secret metadata), and two-stage fuzzy search.
 *
 * The service never decrypts the key/login/additional_fields blobs; it
 * stores and returns the ciphertext produced in the browser. Encryption and
 * decryption happen client-side using the owner's RSA key (ADR-003).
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
use InvalidArgumentException;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\GroupShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRowWindow;
use OCA\Keepiq\Db\SecretTagMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\PreconditionFailedException;
use OCA\Keepiq\Exception\ShareSaveRequiredException;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Exception\StaleWriteException;
use OCA\Keepiq\Exception\SuiteBlockedException;
use OCA\Keepiq\Exception\WriteLockedException;
use OCA\Keepiq\Service\PrivilegedAccess\PrivilegedCopyGate;
use OCA\Keepiq\Service\PrivilegedAccess\ServedTo;
use OCA\Keepiq\Kernel\Contracts\SecretServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/**
 * Business logic for the Secret entity.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) The service owns the full
 *   secret lifecycle (CRUD + revoked-suite blocking + write-lock + two-stage
 *   fuzzy search); each concern is a small, cohesive method.
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)   The service legitimately
 *   coordinates the secret mapper, type/migration/link-share services, the
 *   suite mapper, and the typed domain exceptions.
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)     Same rationale: one
 *   cohesive lifecycle owner; the length is documentation-heavy method
 *   docblocks, not tangled logic.
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)     The public surface is the
 *   secret lifecycle itself (user CRUD + application-vault seam + search);
 *   splitting it would scatter the own-vault scoping invariants.
 * @SuppressWarnings(PHPMD.TooManyMethods)           loadForUpdate() is update()'s
 *   own pre-check, public so a share-save refuses exactly what update() refuses.
 * @SuppressWarnings(PHPMD.ExcessiveParameterList)   Constructor DI list; the
 *   trailing optional dependencies keep pre-audit call sites compiling.
 * @SuppressWarnings(PHPMD.LongVariable)             $secretDelegationMapper
 *   names the collaborator exactly; abbreviating it would obscure the
 *   sharing-graph cascade.
 */
class SecretService implements SecretServiceInterface {
	use TTransactional;

	/**
	 * Rows fetched per page during the Stage-2 fuzzy Levenshtein scan
	 * (bound-fuzzy-secret-search §1.2). A fixed page keeps memory flat and
	 * lets the scan stop early once the result window is filled — the old
	 * implementation loaded the ENTIRE vault (`findByOwner($total)`) for
	 * every fuzzy search, which does not survive large vaults.
	 *
	 * @var int
	 */
	public const FUZZY_SCAN_PAGE_SIZE = 200;

	/**
	 * Hard ceiling on rows the fuzzy scan will Levenshtein-inspect in one
	 * search (bound-fuzzy-secret-search §1.2). Trade-off documented in the
	 * change proposal: a match beyond the ceiling in a very large vault is
	 * not found by fuzzy matching (the Stage-1 SQL substring pre-filter,
	 * itself bounded to this ceiling, still applies) — bounded latency is
	 * preferred over exhaustive typo-tolerance at vault scale.
	 *
	 * @var int
	 */
	public const FUZZY_SCAN_MAX_CANDIDATES = 2000;

	/**
	 * The maximum page size.
	 *
	 * @var int
	 */
	public const MAX_LIMIT = 100;

	/**
	 * The suite statuses that block access to encrypted fields.
	 *
	 * @var string[]
	 */
	private const BLOCKING_STATUSES = ['revoked', 'compromised'];

	/**
	 * Constructor for SecretService.
	 *
	 * @param SecretMapper $mapper The secret mapper
	 * @param SecretTypeService $typeService The secret type service
	 * @param EncryptionSuiteMapper $suiteMapper The encryption suite mapper
	 * @param MigrationService $migrationService The migration (write-lock) service
	 * @param LinkShareService $linkShareService The link share service (cascade delete)
	 * @param LoggerInterface $logger The logger interface
	 * @param IDBConnection $db The transaction an update's version lock runs in
	 * @param ViewOnlyCopyGuard $viewOnlyCopies Refuses a value change of a copy its holder may not write
	 * @param ShareSaveRequiredGuard $shareSaveRequired Refuses a plain update of a shared secret's value (keepiq#1300)
	 * @param SecretRequestService|null $secretRequestService The secret-request service
	 * @param ShareService|null $shareService The share service
	 * @param GroupShareMapper|null $groupShareMapper The group-share mapper
	 * @param SecretDelegationMapper|null $secretDelegationMapper The secret-delegation mapper
	 * @param IEventDispatcher|null $eventDispatcher The event dispatcher
	 * @param AuditService|null $auditService The audit recorder (single write path)
	 * @param AttachmentService|null $attachmentService The attachment service (delete cascade)
	 * @param SecretVersionService|null $versionService The version-history service (pre-update snapshots)
	 * @param RotationPolicyService|null $rotationService The rotation service (flag cascade)
	 * @param AuditEventFactory $auditEvents The audit-event factory
	 * @param FolderOwnershipGuard|null $folderOwnership Checks a secret's folder belongs to its owner (keepiq#795);
	 *                                                   without it every folder is refused
	 * @param SecretTagMapper|null $tagMapper The holder's tags (vault-favourites-tags-and-last-used):
	 *                                        list rows carry them, a delete removes them
	 * @param OrgOwnershipGuard|null $orgOwnership The team folder ownership policy (admin-vault-policies)
	 * @param OfflineEditGuard $editGuard Refuses an offline edit made on an older version
	 * @param FederatedShareService|null $federatedShares Tells partner recipients of a new name or URL
	 * @param SecretDeleteCascade|null $deleteCascade Ends a deleted secret's partner shares and removes its extra website addresses;
	 *                                                without it a delete is refused
	 * @param PrivilegedCopyGate|null $privilegedGate Withholds a privileged copy outside its approved window
	 * @param BrokerMintRecorder|null $brokerMints Stores a broker mint's notAfter and who it was minted for
	 * @param TeamFolderSecretExit|null $teamFolderExit Revokes a team folder's copies of a secret moved out of it
	 *
	 * @return void
	 */
	public function __construct(
		private SecretMapper $mapper,
		private SecretTypeService $typeService,
		private EncryptionSuiteMapper $suiteMapper,
		private MigrationService $migrationService,
		private LinkShareService $linkShareService,
		private LoggerInterface $logger,
		private IDBConnection $db,
		private ViewOnlyCopyGuard $viewOnlyCopies,
		private ShareSaveRequiredGuard $shareSaveRequired,
		private ?SecretRequestService $secretRequestService = null,
		private ?ShareService $shareService = null,
		private ?GroupShareMapper $groupShareMapper = null,
		private ?SecretDelegationMapper $secretDelegationMapper = null,
		private ?IEventDispatcher $eventDispatcher = null,
		private ?AuditService $auditService = null,
		private ?AttachmentService $attachmentService = null,
		private ?SecretVersionService $versionService = null,
		private ?RotationPolicyService $rotationService = null,
		private AuditEventFactory $auditEvents = new AuditEventFactory(),
		private ?FolderOwnershipGuard $folderOwnership = null,
		private ?SecretTagMapper $tagMapper = null,
		private ?OrgOwnershipGuard $orgOwnership = null,
		private OfflineEditGuard $editGuard = new OfflineEditGuard(),
		private ?FederatedShareService $federatedShares = null,
		private ?SecretDeleteCascade $deleteCascade = null,
		private ?PrivilegedCopyGate $privilegedGate = null,
		private ?BrokerMintRecorder $brokerMints = null,
		private ?TeamFolderSecretExit $teamFolderExit = null,
	) {
	}//end __construct()

	/**
	 * Record a typed audit event through the single append-only write path,
	 * fail-soft and independent of listener registration.
	 *
	 * When the AuditService recorder is wired (the DI default in every app
	 * context), the event is persisted DIRECTLY via AuditService::record — the
	 * exact same single write path the AuditListener delegates to. It is NOT
	 * also dispatched on the event bus: doing both would write the row twice
	 * whenever the listener is registered.
	 *
	 * Recording directly rather than through the event bus is what fixes
	 * keepiq#54: the application-vault seam methods (getByNameForApplication /
	 * deleteByApplication) are resolved cross-app by another Nextcloud app (e.g.
	 * OpenRegister via OCP\Server::get). That caller's request never boots
	 * Keepiq's frontend Application::register, so its event dispatcher carries
	 * NO AuditListener and a bus dispatch fires into a listener-less dispatcher —
	 * nothing persists. AuditService and its AuditEntryMapper are autowired from
	 * the same container that already built this SecretService (they have
	 * strictly simpler dependencies than SecretMapper), so a direct record lands
	 * the row whichever app resolved the service.
	 *
	 * Fail-soft parity with AuditListener: an audit-write failure is logged at
	 * error level and swallowed, so it can never roll back or fail the audited
	 * secret operation. The optional recorder/dispatcher keep pre-audit call
	 * sites compiling; when only the dispatcher is present (legacy fixtures) the
	 * bus dispatch remains the fallback for an in-app AuditListener.
	 *
	 * @param AuditEvent $event The audit event
	 *
	 * @return void
	 *
	 * @spec openspec/changes/application-secret-delete/specs/secrets/spec.md
	 */
	private function dispatchAudit(AuditEvent $event): void {
		if ($this->auditService !== null) {
			try {
				$this->auditService->record($event);
			} catch (Throwable $e) {
				$this->logger->error(
					'Keepiq: audit entry could not be recorded: ' . $e->getMessage(),
					['exception' => $e]
				);
			}

			return;
		}

		// Back-compat fallback: no recorder wired (legacy call sites) — dispatch
		// on the bus so an in-app AuditListener still persists the row.
		$this->eventDispatcher?->dispatchTyped($event);
	}//end dispatchAudit()

	/**
	 * Create a secret for a user.
	 *
	 * @param array<string,mixed> $data The submitted fields (encrypted blobs + metadata)
	 * @param string $userId The owning Nextcloud user ID
	 * @param bool $allowUnfilled Permit an empty `key` because this Secret is the
	 *                            placeholder a secret request will write into.
	 *                            Defaults to false, so an ordinary user create
	 *                            still cannot store a valueless secret.
	 *
	 * @return Secret
	 *
	 * @throws InvalidArgumentException When required fields are missing or invalid
	 * @throws NotFoundException When the named folder does not exist
	 * @throws ForbiddenException When the folder belongs to another user or a vault policy refuses the write
	 * @throws SuiteBlockedException When the user has no active suite
	 * @throws WriteLockedException When a compromise-recovery migration is in progress
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) - `$allowUnfilled` is an explicit
	 * opt-in for a single caller (the secret-request placeholder), not a mode
	 * switch. Same adjudication as `createByApplication()` (#266): splitting it
	 * into two public methods would duplicate the write-lock, validation, type
	 * resolution and suite checks below, while relaxing the key requirement for
	 * every user write would let an ordinary create silently store a valueless
	 * secret — the failure this flag exists to prevent.
	 *
	 * @spec openspec/specs/secrets/spec.md#requirement-unfilled-request-placeholder
	 */
	public function create(array $data, string $userId, bool $allowUnfilled = false): Secret {
		$this->assertNotWriteLocked(userId: $userId);

		// A NAME is required in both modes: a nameless empty Secret cannot be
		// identified in a vault. The key requirement is what the placeholder
		// exception relaxes, and only when the caller asks for it — a Secret may
		// be keyless ONLY while a pending request targets it.
		$this->requireName(data: $data);
		if ($allowUnfilled === false) {
			$this->requireKey(data: $data);
		}

		$secret = $this->newRow(data: $data, placement: $this->userPlacement(data: $data, userId: $userId));
		(new CredentialFields())->stampChanges(after: $secret, before: new Secret(), now: $secret->getCreatedAt());

		$this->mapper->insert($secret);
		$this->logger->info("Keepiq: secret {$secret->getId()} created by {$userId}");
		$this->dispatchAudit(event: $this->createdEvent(secret: $secret, actor: $this->auditEvents->forUser(...)));

		return $secret;
	}//end create()

	/**
	 * Where a user's new secret lives: in a folder the user owns, sealed for
	 * the user's active suite, with its type resolved under the user, and
	 * allowed there by the team folder policy (admin-vault-policies D4).
	 * Import commits through here too.
	 *
	 * @param array<string,mixed> $data   The submitted fields
	 * @param string              $userId The owning Nextcloud user ID
	 *
	 * @return SecretPlacement
	 *
	 * @throws ForbiddenException When the folder belongs to another user, or the policy refuses the type there
	 * @throws SuiteBlockedException When the user has no active suite
	 */
	private function userPlacement(array $data, string $userId): SecretPlacement {
		$folderId = $this->nullableString(value: $data['folderId'] ?? null);
		$this->requireFolderOwnedBy(folderId: $folderId, userId: $userId);
		$suite = $this->getActiveSuiteOrBlock(userId: $userId);
		$typeId = $this->typeService->resolveTypeForSecret(
			$data['typeId'] ?? null,
			$userId
		);
		$this->orgOwnership?->assertAllowed(userId: $userId, typeId: $typeId, folderId: $folderId);

		return new SecretPlacement(ownerType: 'user', ownerId: $userId, suiteId: $suite->getId(), typeId: $typeId, folderId: $folderId);
	}//end userPlacement()

	/**
	 * Create a secret keyed to an application's EncryptionSuite.
	 *
	 * Used by the write-secret-for-app flow: an authenticated NC user
	 * encrypts a secret with the application's public key client-side
	 * and POSTs the ciphertext + metadata; the server stores the row
	 * with `owner_type=application` / `owner_id=$applicationId` and
	 * links it to the application's active EncryptionSuite. The writing
	 * user is NOT recorded on the row — once written, only the
	 * application can decrypt (it holds the private key).
	 *
	 * @param array<string,mixed> $data The submitted fields (ciphertext + metadata)
	 * @param string $applicationId The owning application ID
	 * @param string $writingUserId The NC user performing the write (audit only)
	 *
	 * @return Secret
	 *
	 * @throws InvalidArgumentException When required fields are missing, or a totp or passkeys value is sent
	 * @throws SuiteBlockedException When the application has no active suite
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-9.4
	 */
	public function createForApplication(array $data, string $applicationId, string $writingUserId): Secret {
		$this->refuseApplicationCreate(data: $data, applicationId: $applicationId);
		$this->requireName(data: $data);
		$this->requireKey(data: $data);

		// Keepiq#873: a secret may only sit in a folder its OWNER owns, because
		// the folder owner's delete purges every secret in it. The owner here
		// is the application, which owns no folder, so this path refuses any
		// folder exactly like the machine paths do. Without this, the writing
		// user could purge the application's secret by deleting their folder.
		$this->refuseApplicationFolder(data: $data);
		$suite = $this->activeApplicationSuite(applicationId: $applicationId);

		// Resolve the type under the writing user's namespace so the
		// SecretType resolver still finds a default; application secrets
		// do not own a type-namespace yet.
		$typeId = $this->typeService->resolveTypeForSecret($data['typeId'] ?? null, $writingUserId);
		$secret = $this->newRow(
			data: $data,
			placement: new SecretPlacement(ownerType: 'application', ownerId: $applicationId, suiteId: $suite->getId(), typeId: $typeId, folderId: null)
		);

		$this->mapper->insert($secret);
		$this->logger->info(
			"Keepiq: application-secret {$secret->getId()} created for app {$applicationId} by {$writingUserId}"
		);

		return $secret;
	}//end createForApplication()

	/**
	 * Create a secret written by the application itself (machine write-back).
	 *
	 * The application is the principal — it submits metadata plus fields it
	 * already encrypted with its own public certificate (which it trivially
	 * holds). The server validates shape only and can never inspect the
	 * plaintext. The audit actor is the application, not a user. Used by the
	 * machine secret-store API `POST /api/v1/app/secrets`.
	 *
	 * @param array<string,mixed> $data The submitted fields (ciphertext + metadata)
	 * @param string $applicationId The owning application ID
	 * @param bool $allowUnfilled Permit an empty `key` because this is a
	 *                            secret-request shell awaiting a human fill.
	 *                            Defaults to false, so an ordinary write-back
	 *                            still cannot store a valueless secret.
	 *
	 * @return Secret
	 *
	 * @throws InvalidArgumentException When required fields are missing, or a totp or passkeys value is sent
	 * @throws SuiteBlockedException When the application has no active suite
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) - `$allowUnfilled` is an explicit
	 * opt-in for a single caller (the secret-request shell), not a mode switch.
	 * Splitting it into two public methods would duplicate the validation and
	 * suite checks below, and relaxing the key requirement for every application
	 * write instead would let an ordinary write-back silently store a valueless
	 * secret — the failure this flag exists to prevent. See the comment on the
	 * check itself.
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 */
	public function createByApplication(
		array $data,
		string $applicationId,
		bool $allowUnfilled = false,
	): Secret {
		$this->refuseApplicationCreate(data: $data, applicationId: $applicationId);

		// `$allowUnfilled` exists for ONE caller: the secret-request shell, which
		// is created before anyone has supplied a value. On the user side the
		// client encrypts a placeholder, so `key` is ciphertext and never empty;
		// an application has no plaintext to encrypt and must not be handed one
		// (ADR-003), so its shell is genuinely keyless until the fill arrives.
		//
		// It is an explicit opt-in rather than a relaxed check because dropping
		// the key requirement for every application write would let an ordinary
		// write-back silently store a valueless secret. A missing NAME stays an
		// error in both modes, and the message is unchanged so existing callers
		// and their assertions see exactly what they saw before.
		$this->requireName(data: $data);
		if ($allowUnfilled === false) {
			$this->requireKey(data: $data);
		}

		$secret = $this->newRow(data: $data, placement: $this->machinePlacement(data: $data, applicationId: $applicationId));
		// A broker mint may carry the certificate's notAfter and who it was
		// minted for (connection-certificate-expiry-for-integriq).
		$this->brokerMints?->applyExpiry(secret: $secret, data: $data);
		$this->mapper->insert($secret);
		$this->brokerMints?->record(secret: $secret, data: $data);
		$this->dispatchAudit(event: $this->createdEvent(secret: $secret, actor: $this->auditEvents->forApplication(...)));

		return $secret;
	}//end createByApplication()

	/**
	 * Where an application's own new secret lives: sealed for the
	 * application's active suite, with its type resolved under the
	 * application, at the vault root. Keepiq#795: folders belong to users and
	 * a machine write has no user, so an application cannot file a secret in
	 * a folder.
	 *
	 * @param array<string,mixed> $data          The submitted fields
	 * @param string              $applicationId The owning application ID
	 *
	 * @return SecretPlacement
	 *
	 * @throws SuiteBlockedException When the application has no active suite
	 * @throws InvalidArgumentException When a folder is named
	 */
	private function machinePlacement(array $data, string $applicationId): SecretPlacement {
		$suite = $this->activeApplicationSuite(applicationId: $applicationId);
		$typeId = $this->typeService->resolveTypeForSecret($data['typeId'] ?? null, $applicationId);
		$this->refuseApplicationFolder(data: $data);

		return new SecretPlacement(ownerType: 'application', ownerId: $applicationId, suiteId: $suite->getId(), typeId: $typeId, folderId: null);
	}//end machinePlacement()

	/**
	 * Refuse an application create that sends a totp or passkeys value, or names no application.
	 *
	 * @param array<string,mixed> $data          The submitted fields
	 * @param string              $applicationId The owning application ID
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a value blob is sent or the application ID is empty
	 */
	private function refuseApplicationCreate(array $data, string $applicationId): void {
		$this->refuseApplicationValueFields(data: $data);
		if ($applicationId === '') {
			throw new InvalidArgumentException('applicationId is required');
		}
	}//end refuseApplicationCreate()

	/**
	 * Refuse a folder on an application's new secret: an application owns no folder.
	 *
	 * @param array<string,mixed> $data The submitted fields
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a folder is named
	 *
	 * @spec exclude keepiq#795 security fix, no OpenSpec requirement names this guard yet
	 */
	private function refuseApplicationFolder(array $data): void {
		if ($this->nullableString(value: $data['folderId'] ?? null) !== null) {
			throw new InvalidArgumentException('An application cannot file a secret in a folder');
		}
	}//end refuseApplicationFolder()

	/**
	 * The application's active encryption suite.
	 *
	 * No MultipleObjectsReturnedException arm: findActiveByOwner() sets
	 * maxResults(1) precisely so findEntity() can never see two rows. That
	 * bound IS the fix for the bug its docblock describes — the unbounded
	 * version threw mid-migration and this catch then reported "No active
	 * encryption suite" to a user who had two.
	 *
	 * @param string $applicationId The owning application ID
	 *
	 * @return EncryptionSuite
	 *
	 * @throws SuiteBlockedException When the application has no active suite
	 */
	private function activeApplicationSuite(string $applicationId): EncryptionSuite {
		try {
			return $this->suiteMapper->findActiveByOwner('application', $applicationId);
		} catch (DoesNotExistException) {
			throw new SuiteBlockedException(
				message: 'No active EncryptionSuite for application ' . $applicationId
			);
		}
	}//end activeApplicationSuite()

	/**
	 * Refuse submitted data without a name.
	 *
	 * @param array<string,mixed> $data The submitted fields
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the trimmed name is empty
	 */
	private function requireName(array $data): void {
		if (trim((string)($data['name'] ?? '')) === '') {
			throw new InvalidArgumentException('A secret requires a name and a key');
		}
	}//end requireName()

	/**
	 * Refuse submitted data without a key.
	 *
	 * @param array<string,mixed> $data The submitted fields
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the key is empty
	 */
	private function requireKey(array $data): void {
		if ((string)($data['key'] ?? '') === '') {
			throw new InvalidArgumentException('A secret requires a name and a key');
		}
	}//end requireKey()

	/**
	 * A new secret row from the submitted fields, placed as given and stamped
	 * now: created, updated and ciphertext age all start at creation (never
	 * decrypts, password-health D4). A totp or passkeys value the data does
	 * not carry leaves its column unset.
	 *
	 * @param array<string,mixed> $data      The submitted fields
	 * @param SecretPlacement     $placement Where the row lives
	 *
	 * @return Secret
	 */
	private function newRow(array $data, SecretPlacement $placement): Secret {
		$now = new DateTime();
		$secret = new Secret();
		$secret->setId(Uuid::uuid4()->toString());
		$secret->setName(trim((string)($data['name'] ?? '')));
		$secret->setUrl($this->nullableString(value: $data['url'] ?? null));
		$secret->setTypeId($placement->typeId);
		$secret->setFolderId($placement->folderId);
		$secret->setKey((string)($data['key'] ?? ''));
		$this->applyOptionalFields(secret: $secret, data: $data);
		$secret->setEncryptionSuiteId($placement->suiteId);
		$secret->setOwnerType($placement->ownerType);
		$secret->setOwnerId($placement->ownerId);
		$secret->setCreatedAt($now);
		$secret->setUpdatedAt($now);
		$secret->setKeyUpdatedAt($now);
		return $secret;
	}//end newRow()

	/**
	 * Set the login, additional fields, totp and passkeys of a new row.
	 *
	 * @param Secret              $secret The new row
	 * @param array<string,mixed> $data   The submitted fields
	 *
	 * @return void
	 */
	private function applyOptionalFields(Secret $secret, array $data): void {
		$secret->setLogin($this->nullableString(value: $data['login'] ?? null));
		$secret->setAdditionalFields($this->nullableString(value: $data['additionalFields'] ?? null));
		$secret->setTotp($this->nullableString(value: $data['totp'] ?? null));
		$secret->setPasskeys($this->nullableString(value: $data['passkeys'] ?? null));
		$secret->setReprompt(($data['reprompt'] ?? false) === true);
	}//end applyOptionalFields()

	/**
	 * The secret.created audit event for a new row, with its owner as actor.
	 *
	 * @param Secret   $secret The new row
	 * @param \Closure $actor  The audit factory method for the owner kind, `forUser` or `forApplication`
	 *
	 * @phpstan-param \Closure(string, string, string, ?string, ?string, array<string,mixed>): AuditEvent $actor
	 *
	 * @return AuditEvent
	 */
	private function createdEvent(Secret $secret, \Closure $actor): AuditEvent {
		return $actor(
			$secret->getOwnerId(),
			AuditEventTypes::SECRET_CREATED,
			'secret',
			$secret->getId(),
			$secret->getName(),
			['typeId' => $secret->getTypeId(), 'folderId' => $secret->getFolderId()]
		);
	}//end createdEvent()

	/**
	 * Update a secret written by the application itself (machine write-back).
	 *
	 * Strictly own-vault scoped: the secret must belong to the calling
	 * application or a NotFoundException is raised (no existence oracle).
	 * Replaces the client-encrypted ciphertext and advances updatedAt;
	 * advances keyUpdatedAt only when the `key` ciphertext blob changes
	 * (ciphertext-age tracking, never decrypts). The server validates shape
	 * only. Used by `PUT /api/v1/app/secrets/{id}`.
	 *
	 * The write is locked on the version it read, as a user's update is. When
	 * another write lands between the read and the write, the update is made
	 * once more on the row as it is now, which keeps that write as a version;
	 * a second such loss refuses the update. A precondition is checked on the
	 * row each attempt writes, so a caller that names the version it read
	 * (an `If-Match` ETag) is refused instead of written over a newer one.
	 *
	 * @param string $id The secret ID
	 * @param array<string,mixed> $data The submitted fields (ciphertext + metadata)
	 * @param string $applicationId The owning application ID
	 * @param \Closure|null $precondition Whether the row as read may be written; null writes any version
	 *
	 * @phpstan-param (\Closure(Secret): bool)|null $precondition
	 * @psalm-param (\Closure(Secret): bool)|null $precondition
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist in this vault, or is gone by the write
	 * @throws InvalidArgumentException When a submitted field is invalid, or a totp or passkeys value is sent
	 * @throws PreconditionFailedException When the row the write would change does not meet `$precondition`
	 * @throws StaleWriteException When the row moved between the read and the write twice
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 * @spec openspec/specs/secret-store-api/spec.md#requirement-conditional-machine-write-back
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function updateByApplication(string $id, array $data, string $applicationId, ?\Closure $precondition = null): Secret {
		$this->refuseApplicationValueFields(data: $data);
		$secret = $this->findInApplicationVault(id: $id, applicationId: $applicationId);
		try {
			$run = $this->writeByApplication(secret: $secret, data: $data, applicationId: $applicationId, precondition: $precondition);
		} catch (StaleWriteException $moved) {
			$run = $this->writeByApplication(secret: $moved->getCurrent(), data: $data, applicationId: $applicationId, precondition: $precondition);
		}

		$this->brokerMints?->record(secret: $run->secret, data: $data);
		$this->auditApplicationUpdate(run: $run);

		return $run->secret;
	}//end updateByApplication()

	/**
	 * One attempt at a machine write-back on the row as read: check the
	 * precondition, apply the fields and write under the version lock.
	 *
	 * @param Secret $secret The row as read from the application's vault
	 * @param array<string,mixed> $data The submitted fields
	 * @param string $applicationId The owning application ID
	 * @param \Closure|null $precondition Whether the row as read may be written
	 *
	 * @phpstan-param (\Closure(Secret): bool)|null $precondition
	 * @psalm-param (\Closure(Secret): bool)|null $precondition
	 *
	 * @return ApplicationSecretUpdateRun
	 *
	 * @throws PreconditionFailedException When the row does not meet `$precondition`
	 * @throws StaleWriteException When the row moved on after it was read, carrying it as it is now
	 * @throws NotFoundException When the row left the vault after it was read
	 */
	private function writeByApplication(Secret $secret, array $data, string $applicationId, ?\Closure $precondition): ApplicationSecretUpdateRun {
		if ($precondition !== null && $precondition($secret) !== true) {
			throw new PreconditionFailedException(current: $secret);
		}

		$run = new ApplicationSecretUpdateRun(
			secret: $secret,
			data: $data,
			applicationId: $applicationId,
			now: $this->nextVersion(row: $secret)
		);
		$this->applyApplicationFields(run: $run);
		$this->applyApplicationKey(run: $run);
		$this->storeApplicationUpdate(run: $run);

		return $run;
	}//end writeByApplication()

	/**
	 * The secret with this id in the application's own vault. A row owned by
	 * another vault is indistinguishable from a nonexistent one: the same
	 * NotFoundException, no existence oracle.
	 *
	 * @param string $id            The secret ID
	 * @param string $applicationId The owning application ID
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist in this vault
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 */
	private function findInApplicationVault(string $id, string $applicationId): Secret {
		try {
			$secret = $this->mapper->findById($id);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			throw new NotFoundException(message: 'Secret not found');
		}

		if ($secret->getOwnerType() !== 'application'
			|| $secret->getOwnerId() !== $applicationId
		) {
			throw new NotFoundException(message: 'Secret not found');
		}

		return $secret;
	}//end findInApplicationVault()

	/**
	 * Apply the name, URL, folder, login and additional fields a machine
	 * write-back sends.
	 *
	 * @param ApplicationSecretUpdateRun $run The write-back
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the name is empty or a folder is named
	 */
	private function applyApplicationFields(ApplicationSecretUpdateRun $run): void {
		$secret = $run->secret;
		$this->applyName(secret: $secret, data: $run->data);
		if ($run->sends('url') === true) {
			$secret->setUrl($this->nullableString(value: $run->data['url']));
		}

		$this->clearApplicationFolder(run: $run);
		if ($run->sends('login') === true) {
			$secret->setLogin($this->nullableString(value: $run->data['login']));
		}

		if ($run->sends('additionalFields') === true) {
			$secret->setAdditionalFields($this->nullableString(value: $run->data['additionalFields']));
		}

		$this->brokerMints?->applyExpiry(secret: $secret, data: $run->data);
	}//end applyApplicationFields()

	/**
	 * Write a changed key and stamp its ciphertext age with the write-back's
	 * time; an unchanged key keeps its age.
	 *
	 * @param ApplicationSecretUpdateRun $run The write-back
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the key is empty
	 */
	private function applyApplicationKey(ApplicationSecretUpdateRun $run): void {
		$key = $this->changedKey(secret: $run->secret, data: $run->data);
		if ($key !== null) {
			$run->secret->setKey($key);
			$run->secret->setKeyUpdatedAt($run->now);
		}
	}//end applyApplicationKey()

	/**
	 * Apply the folder a machine write-back sends. Keepiq#795: folders belong
	 * to users and a machine write has no user, so an application cannot
	 * file a secret in a folder. Clearing it stays allowed.
	 *
	 * @param ApplicationSecretUpdateRun $run The write-back
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a folder is named
	 *
	 * @spec exclude keepiq#795 security fix, no OpenSpec requirement names this guard yet
	 */
	private function clearApplicationFolder(ApplicationSecretUpdateRun $run): void {
		if ($run->sends('folderId') === false) {
			return;
		}

		$folderId = $this->nullableString(value: $run->data['folderId']);
		if ($folderId !== null) {
			throw new InvalidArgumentException('An application cannot file a secret in a folder');
		}

		$run->secret->setFolderId($folderId);
	}//end clearApplicationFolder()

	/**
	 * Clear an answered compromise warning by the same rule as the owner path
	 * in update(), then write the row at the write-back's time, locked on the
	 * version it was read at. The head is snapshotted when a field changed,
	 * only once the lock is won, so a lost write leaves no version behind.
	 *
	 * @param ApplicationSecretUpdateRun $run The write-back
	 *
	 * @return void
	 *
	 * @throws StaleWriteException When the row moved on after it was read, carrying it as it is now
	 * @throws NotFoundException When the row left the vault after it was read
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	private function storeApplicationUpdate(ApplicationSecretUpdateRun $run): void {
		$secret = $run->secret;
		if ((new CredentialFields())->answersCompromiseWarning(after: $secret, before: $run->preUpdate) === true) {
			$secret->setPossiblyCompromisedAt(null);
		}

		$this->writeLocked(
			secret: $secret,
			move: new VersionMove(base: $run->base, savedAt: $run->now),
			snapshot: function () use ($run): void {
				if ($this->versionService?->fieldsChanged(before: $run->preUpdate, after: $run->secret) === true) {
					$this->versionService->snapshot(preUpdate: $run->preUpdate, actorType: 'application', actorId: $run->applicationId);
				}
			},
			stale: fn (): StaleWriteException => new StaleWriteException(
				current: $this->findInApplicationVault(id: $secret->getId(), applicationId: $run->applicationId)
			)
		);
	}//end storeApplicationUpdate()

	/**
	 * Record the write-back with the fields it changed: the key alone when
	 * the key changed. An accepted empty totp or passkeys changes nothing and
	 * is not named.
	 *
	 * @param ApplicationSecretUpdateRun $run The write-back
	 *
	 * @return void
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 */
	private function auditApplicationUpdate(ApplicationSecretUpdateRun $run): void {
		$secret = $run->secret;
		$changedFields = array_values(array_diff(array_keys($run->data), (new CredentialFields())->unchanged(after: $secret, before: $run->preUpdate)));
		if ($run->keyChanged() === true) {
			$changedFields = ['key'];
		}

		$this->dispatchAudit(
			event: $this->auditEvents->forApplication(
				actorId: $run->applicationId,
				eventType: AuditEventTypes::SECRET_UPDATED,
				objectType: 'secret',
				objectId: $secret->getId(),
				objectName: $secret->getName(),
				metadata: ['changedFields' => $changedFields],
			)
		);
	}//end auditApplicationUpdate()

	/**
	 * Delete a secret from an application's own vault (in-process seam).
	 *
	 * In-process only: consumed by a same-instance trusted caller (another
	 * Nextcloud app resolving SecretService via DI, e.g. OpenRegister's
	 * credential custody). Deliberately NOT exposed on any HTTP route — the
	 * machine secret-store surface keeps its no-DELETE stance; a bearer
	 * token can never destroy credentials.
	 *
	 * Strictly own-vault scoped: only a row with owner_type=application AND
	 * owner_id=$applicationId is ever deleted. Idempotent silent no-op on a
	 * nonexistent id or a cross-vault id (another application or a user) —
	 * the two outcomes are byte-for-byte indistinguishable to the caller
	 * (void return, no exception, no log/audit difference), so there is no
	 * existence oracle and cleanup retries are always safe. Note the
	 * deliberate divergence from updateByApplication, which throws: a failed
	 * write-back must be loud, a cleanup must be retry-safe. An empty
	 * $applicationId can match no vault and no-ops naturally.
	 *
	 * An actual deletion cascades the sharing-graph cleanup exactly as the
	 * user-scoped delete() (no orphan rows survive) and dispatches exactly
	 * one secret.deleted audit event with the application as actor — never
	 * on a no-op.
	 *
	 * @param string $secretId The secret ID
	 * @param string $applicationId The owning application ID
	 *
	 * @return void
	 *
	 * @spec openspec/changes/application-secret-delete/specs/secrets/spec.md
	 */
	public function deleteByApplication(string $secretId, string $applicationId): void {
		$secret = $this->ownApplicationRow(secretId: $secretId, applicationId: $applicationId);
		if ($secret === null) {
			return;
		}

		// Cascade parity with the user-scoped delete(). Structurally a no-op
		// for application-vault secrets today (every sharing creation path is
		// user-owner scoped) but kept so "a secret delete leaves no orphan
		// sharing-graph rows" holds unconditionally (design D4).
		$this->deleteSharingGraph(secretId: $secretId);

		$this->mapper->delete($secret);
		$this->logger->info(
			"Keepiq: application-secret {$secretId} deleted from vault of app {$applicationId}"
		);

		$this->dispatchAudit(
			event: $this->auditEvents->forApplication(
				actorId: $applicationId,
				eventType: AuditEventTypes::SECRET_DELETED,
				objectType: 'secret',
				objectId: $secretId,
				objectName: $secret->getName(),
			)
		);
	}//end deleteByApplication()

	/**
	 * The row with this id when it sits in the application's own vault, null
	 * otherwise. Idempotent: a nonexistent id is a silent no-op (design D2),
	 * and a row owned by another vault (another application or a user) is
	 * indistinguishable from a nonexistent one — same silent answer, no
	 * existence oracle (design D2).
	 *
	 * @param string $secretId      The secret ID
	 * @param string $applicationId The owning application ID
	 *
	 * @return Secret|null
	 *
	 * @spec openspec/changes/application-secret-delete/specs/secrets/spec.md
	 */
	private function ownApplicationRow(string $secretId, string $applicationId): ?Secret {
		try {
			$secret = $this->mapper->findById($secretId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		}

		if ($secret->getOwnerType() !== 'application'
			|| $secret->getOwnerId() !== $applicationId
		) {
			return null;
		}

		return $secret;
	}//end ownApplicationRow()

	/**
	 * Resolve a secret by exact name from an application's own vault
	 * (in-process seam).
	 *
	 * In-process only: consumed by a same-instance trusted caller (another
	 * Nextcloud app resolving SecretService via DI, e.g. OpenRegister's
	 * credential custody, which names secrets by credential UUID).
	 * Deliberately NOT exposed on any HTTP route — the machine secret-store
	 * surface (bearer token, envelope responses) remains the only remote
	 * read path.
	 *
	 * Resolution mirrors the machine HTTP by-name path: the owner-keyed
	 * exact-match SecretMapper::findByName query (owner_type=application AND
	 * owner_id=$applicationId, vault-wide) is structurally incapable of
	 * reaching another vault. Zero matches return null — a name existing
	 * only in another vault yields the same empty set, so cross-vault and
	 * nonexistent are indistinguishable (no existence oracle). More than one
	 * match returns null and logs a warning: ambiguity is never resolved by
	 * guessing (the in-process equivalent of the machine API's 409), and to
	 * the caller it is indistinguishable from absence. Null-not-throw:
	 * "absent" is a normal answer for a resolution query, unlike the loud
	 * updateByApplication write-back.
	 *
	 * A single match returns the entity with its encrypted fields (key,
	 * login, additionalFields) as stored ciphertext — nothing is ever
	 * decrypted server-side (ADR-003), the caller decrypts with its own
	 * private key. A hit dispatches exactly one application.secret_retrieved
	 * audit event with the application as actor (parity with the machine
	 * HTTP full-read dispatch); a null outcome dispatches nothing.
	 *
	 * @param string $name The exact plaintext secret name
	 * @param string $applicationId The owning application ID
	 *
	 * @return Secret|null The secret (ciphertext intact), or null when the
	 *                     name resolves to nothing or is ambiguous
	 *
	 * @spec openspec/changes/application-secret-delete/specs/secrets/spec.md
	 */
	public function getByNameForApplication(string $name, string $applicationId): ?Secret {
		$matches = $this->mapper->findByName(
			ownerType: 'application',
			ownerId: $applicationId,
			name: $name,
		);

		if (count($matches) === 0) {
			// Owner-keyed query: nonexistent and cross-vault names produce
			// the same empty set — no existence oracle (design D6).
			return null;
		}

		if (count($matches) > 1) {
			// Never guess between same-named secrets — the in-process
			// equivalent of the machine API's 409 (design D6). To the
			// caller, ambiguity is indistinguishable from absence.
			$this->logger->warning(
				'Keepiq: ambiguous secret name "' . $name . '" in vault of app '
				. $applicationId . ' — ' . count($matches)
				. ' matches, returning null (never guessing)'
			);
			return null;
		}

		$secret = $matches[0];

		// Audit parity with the machine HTTP full read (envelopeResponse):
		// exactly one application.secret_retrieved on a hit, nothing on any
		// null outcome (design D7).
		$this->dispatchAudit(
			event: $this->auditEvents->forApplication(
				actorId: $applicationId,
				eventType: AuditEventTypes::APPLICATION_SECRET_RETRIEVED,
				objectType: 'secret',
				objectId: $secret->getId(),
				objectName: $secret->getName(),
			)
		);

		return $secret;
	}//end getByNameForApplication()

	/**
	 * Get a secret owned by the user, enforcing revoked-suite blocking.
	 *
	 * @param string $id The secret ID
	 * @param string $userId The requesting Nextcloud user ID
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist
	 * @throws ForbiddenException When the secret belongs to another user
	 * @throws SuiteBlockedException When the encryption suite is revoked/compromised
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.1
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-sort-by-date-last-used
	 */
	public function get(string $id, string $userId): Secret {
		$secret = $this->loadOwned(id: $id, userId: $userId);

		$blockReason = $this->suiteBlockReason(secret: $secret);
		if ($blockReason !== null) {
			throw new SuiteBlockedException(message: $blockReason);
		}

		// A recipient's copy of a privileged login is served only inside an
		// approved window and address range (capability-requirements-from-the-matrix 3.1).
		$this->privilegedGate?->assertServable(secret: $secret, userId: $userId, channel: 'web');

		// The secret.read event fires on an individual encrypted-blob fetch only — never
		// on list/search (those do not call get()). Audit-trail §3.1.
		$this->dispatchAudit(
			event: $this->auditEvents->forUser(
				actorId: $userId,
				eventType: AuditEventTypes::SECRET_READ,
				objectType: 'secret',
				objectId: $secret->getId(),
				objectName: $secret->getName(),
			)
		);

		// Opening the value is a use (vault-favourites-tags-and-last-used D3);
		// the list and search never come through here.
		$this->mapper->markUsed($secret->getId(), $userId, new DateTime());

		return $secret;
	}//end get()

	/**
	 * Refuse a folder the given user does not own (keepiq#795).
	 *
	 * A secret may only be filed in a folder its owner owns: the folder owner's
	 * delete counts and purges every secret in it without an owner filter.
	 * Without the guard wired, every folder is refused rather than trusted.
	 * A null folder (no folder, or clearing it) is always allowed.
	 *
	 * @param string|null $folderId The folder the secret is filed in
	 * @param string $userId The user who must own that folder
	 *
	 * @return void
	 *
	 * @throws NotFoundException When the folder does not exist
	 * @throws ForbiddenException When the folder belongs to another user or cannot be checked
	 *
	 * @spec exclude keepiq#795 security fix, no OpenSpec requirement names this guard yet
	 */
	private function requireFolderOwnedBy(?string $folderId, string $userId): void {
		if ($folderId === null) {
			return;
		}

		($this->folderOwnership ?? throw new ForbiddenException(message: 'The folder cannot be checked'))
			->requireOwned(id: $folderId, userId: $userId);
	}//end requireFolderOwnedBy()

	/**
	 * Update a secret owned by the user.
	 *
	 * @param string $id The secret ID
	 * @param array<string,mixed> $data The fields to update
	 * @param string $userId The requesting Nextcloud user ID
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist
	 * @throws ForbiddenException When the secret belongs to another user, or its value changes on a copy its holder may only view
	 * @throws WriteLockedException When a compromise-recovery migration is in progress
	 * @throws InvalidArgumentException When a provided field is invalid
	 * @throws StaleWriteException When `baseUpdatedAt` names an older version, or the row moved on after it was read
	 * @throws ShareScanPendingException When the secret is a copy whose share row waits for the share quarantine scan
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.1
	 * @spec openspec/specs/use-only-shares/spec.md#requirement-the-server-refuses-what-it-can-enforce
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	public function update(string $id, array $data, string $userId): Secret {
		return $this->updateEdit(id: $id, edit: new SecretEdit(data: $data, userId: $userId));
	}//end update()

	/**
	 * Update a secret owned by the user as one SecretEdit: update(), or a
	 * share-save's row write with the version it locked in.
	 *
	 * @param string     $id   The secret ID
	 * @param SecretEdit $edit The fields, caller, version and restore flag of the edit
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist
	 * @throws ForbiddenException When the secret belongs to another user, or its value changes on a copy its holder may only view
	 * @throws WriteLockedException When a compromise-recovery migration is in progress
	 * @throws InvalidArgumentException When a provided field is invalid
	 * @throws StaleWriteException When `baseUpdatedAt` names an older version, or the row moved on after it was read
	 * @throws ShareScanPendingException When the secret is a copy whose share row waits for the share quarantine scan
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.1
	 * @spec openspec/specs/use-only-shares/spec.md#requirement-the-server-refuses-what-it-can-enforce
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	public function updateEdit(string $id, SecretEdit $edit): Secret {
		$secret = $this->loadForUpdate(id: $id, fields: array_keys($edit->data), userId: $edit->userId);
		$this->viewOnlyCopies->assertMayChangeValue(
			row: $secret,
			fields: $this->changedValueFields(secret: $secret, data: $edit->data),
			userId: $edit->userId
		);

		return $this->updateLoaded(run: $edit->runOn(secret: $secret));
	}//end updateEdit()

	/**
	 * Update a secret through the plain `PUT /api/v1/secrets/{id}`: as
	 * update(), but a change of its value is refused when it would reach this
	 * row only, on a secret with copies or partner shares or on a copy its
	 * holder writes for everyone. That change goes through the share-save.
	 *
	 * @param string $id The secret ID
	 * @param array<string,mixed> $data The fields to update
	 * @param string $userId The requesting Nextcloud user ID
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist
	 * @throws ForbiddenException When the secret belongs to another user, or its value changes on a copy its holder may only view
	 * @throws WriteLockedException When a compromise-recovery migration is in progress
	 * @throws InvalidArgumentException When a provided field is invalid
	 * @throws StaleWriteException When `baseUpdatedAt` names an older version, or the row moved on after it was read
	 * @throws ShareScanPendingException When a share row of the secret waits for the share quarantine scan
	 * @throws ShareSaveRequiredException When the value change must go through the share-save
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-value-change-of-a-shared-secret-goes-through-the-share-save
	 */
	public function updateAlone(string $id, array $data, string $userId): Secret {
		$secret = $this->loadForUpdate(id: $id, fields: array_keys($data), userId: $userId);
		$changed = $this->changedValueFields(secret: $secret, data: $data);
		$this->viewOnlyCopies->assertMayChangeValue(row: $secret, fields: $changed, userId: $userId);
		$this->shareSaveRequired->assertSavedAlone(row: $secret, fields: $changed);

		return $this->updateLoaded(run: new SecretUpdateRun(secret: $secret, data: $data, userId: $userId, savedAt: null, restoring: false));
	}//end updateAlone()

	/**
	 * Apply an update to a row loaded and checked by update() or updateAlone().
	 *
	 * @param SecretUpdateRun $run The row as loaded, the fields to update, the user, the new version (a share-save
	 *                             passes the one it already locked in) and whether it restores a version
	 *
	 * @return Secret
	 *
	 * @throws InvalidArgumentException When a provided field is invalid
	 * @throws StaleWriteException When `baseUpdatedAt` names an older version, or the row moved on after it was read
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.1
	 */
	private function updateLoaded(SecretUpdateRun $run): Secret {
		// The run locks the write against the version just read, whether or
		// not the client named one; the edit guard compares a named one. A
		// share-save locked its own version already. The pre-update snapshot
		// is captured before any field is applied and persisted only when a
		// field actually changes (a no-op resubmit creates no version).
		return $this->applyUpdate(run: $run->withData(data: $this->editGuard->checkedUpdate(secret: $run->secret, data: $run->data)));
	}//end updateLoaded()

	/**
	 * Apply an owner update in order: the metadata fields, the team folder
	 * policy, the key, the other value fields and their change times, then
	 * the write, the partner notice and the audit entry.
	 *
	 * @param SecretUpdateRun $run The update
	 *
	 * @return Secret
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.1
	 */
	private function applyUpdate(SecretUpdateRun $run): Secret {
		$secret = $run->secret;
		$this->applyDetailFields(run: $run);
		$this->orgOwnership?->assertKept(secret: $secret, before: $run->preUpdate, userId: $run->userId);
		$move = new FolderMove(from: $run->preUpdate->getFolderId(), to: $secret->getFolderId(), secretId: (string)$secret->getId());
		$this->teamFolderExit?->assertMayLeave(move: $move);
		$this->applyChangedKey(secret: $secret, data: $run->data);
		$this->applyValueFields(run: $run);
		$credentials = $this->stampCredentials(run: $run);

		$this->store(run: $run);
		// Only once the move is stored: a refused update keeps the folder's copies.
		$this->teamFolderExit?->leave(move: $move);
		$this->notifyPartnersOfDetails(run: $run);
		$this->auditUpdate(run: $run, credentials: $credentials);

		return $secret;
	}//end applyUpdate()

	/**
	 * Apply the name, URL, folder and type an owner update sends. A folder
	 * that changes must be one the user owns.
	 *
	 * @param SecretUpdateRun $run The update
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the name is empty
	 * @throws ForbiddenException When the new folder belongs to another user
	 */
	private function applyDetailFields(SecretUpdateRun $run): void {
		$secret = $run->secret;
		$this->applyName(secret: $secret, data: $run->data);
		if ($run->sends('url') === true) {
			$secret->setUrl($this->nullableString(value: $run->data['url']));
		}

		$this->applyOwnedFolder(run: $run);
		if ($run->sends('typeId') === true) {
			$secret->setTypeId($this->typeService->resolveTypeForSecret($run->data['typeId'], $run->userId));
		}

		if ($run->sends('reprompt') === true) {
			$secret->setReprompt($run->data['reprompt'] === true);
		}
	}//end applyDetailFields()

	/**
	 * Apply the folder an owner update sends, checking a changed one is the user's.
	 *
	 * @param SecretUpdateRun $run The update
	 *
	 * @return void
	 *
	 * @throws ForbiddenException When the new folder belongs to another user
	 *
	 * @spec exclude keepiq#795 security fix, no OpenSpec requirement names this guard yet
	 */
	private function applyOwnedFolder(SecretUpdateRun $run): void {
		if ($run->sends('folderId') === false) {
			return;
		}

		$folderId = $this->nullableString(value: $run->data['folderId']);
		if ($folderId !== $run->secret->getFolderId()) {
			$this->requireFolderOwnedBy(folderId: $folderId, userId: $run->userId);
		}

		$run->secret->setFolderId($folderId);
	}//end applyOwnedFolder()

	/**
	 * Apply the trimmed name the data sends, refusing an empty one.
	 *
	 * @param Secret              $secret The row being changed
	 * @param array<string,mixed> $data   The submitted fields
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the name is empty
	 */
	private function applyName(Secret $secret, array $data): void {
		if (array_key_exists('name', $data) === false) {
			return;
		}

		$name = trim((string)$data['name']);
		if ($name === '') {
			throw new InvalidArgumentException('Secret name cannot be empty');
		}

		$secret->setName($name);
	}//end applyName()

	/**
	 * The key ciphertext the data sends when it differs from the stored one,
	 * null when it sends none or the same. Pure string inequality; no
	 * decryption (password-health design D4).
	 *
	 * @param Secret              $secret The row being changed
	 * @param array<string,mixed> $data   The submitted fields
	 *
	 * @return string|null
	 *
	 * @throws InvalidArgumentException When the key is empty
	 */
	private function changedKey(Secret $secret, array $data): ?string {
		if (array_key_exists('key', $data) === false) {
			return null;
		}

		$key = (string)$data['key'];
		if ($key === '') {
			throw new InvalidArgumentException('Secret key cannot be empty');
		}

		if ($key === $secret->getKey()) {
			return null;
		}

		return $key;
	}//end changedKey()

	/**
	 * Write a changed key and stamp its ciphertext age. A no-op re-submit of
	 * the same ciphertext (or a rename that also resends the key) must not
	 * un-stale the credential.
	 *
	 * @param Secret              $secret The row being changed
	 * @param array<string,mixed> $data   The submitted fields
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the key is empty
	 */
	private function applyChangedKey(Secret $secret, array $data): void {
		$key = $this->changedKey(secret: $secret, data: $data);
		if ($key !== null) {
			$secret->setKey($key);
			$secret->setKeyUpdatedAt(new DateTime());
		}
	}//end applyChangedKey()

	/**
	 * Apply the login, additional fields, totp and passkeys an owner update
	 * sends; request-filled blobs the client merged into the additional
	 * fields are dropped with them (keepiq#750).
	 *
	 * @param SecretUpdateRun $run The update
	 *
	 * @return void
	 */
	private function applyValueFields(SecretUpdateRun $run): void {
		$secret = $run->secret;
		if ($run->sends('login') === true) {
			$secret->setLogin($this->nullableString(value: $run->data['login']));
		}

		if ($run->sends('additionalFields') === true) {
			$secret->setAdditionalFields($this->nullableString(value: $run->data['additionalFields']));
			$secret->dropMergedPending(count: (int)($run->data['mergedPending'] ?? 0));
		}

		if ($run->sends('totp') === true) {
			$secret->setTotp($this->nullableString(value: $run->data['totp']));
		}

		if ($run->sends('passkeys') === true) {
			$secret->setPasskeys($this->nullableString(value: $run->data['passkeys']));
		}
	}//end applyValueFields()

	/**
	 * Stamp the change time of each credential that changed and clear the
	 * possibly-compromised warning once none is left exposed. A restore
	 * writes back old ciphertext: its credentials are no new values, so they
	 * replace nothing and have no change time.
	 *
	 * The warning says "replace the exposed values at their source". A login
	 * can hold three credentials, so it clears only once none of `key`,
	 * `totp` and `passkeys` is left exposed; a rename, move or other metadata
	 * edit, or a resent unchanged ciphertext, never clears it.
	 *
	 * @param SecretUpdateRun $run The update
	 *
	 * @return CredentialFields
	 *
	 * @spec openspec/specs/use-only-shares/spec.md#requirement-the-server-refuses-what-it-can-enforce
	 */
	private function stampCredentials(SecretUpdateRun $run): CredentialFields {
		$credentials = new CredentialFields();
		$restored = [];
		if ($run->restoring === true) {
			$restored = CredentialFields::CREDENTIALS;
			$flagOpen = ($this->versionService?->compromiseFlagOpen(secretId: $run->secret->getId()) === true);
			$credentials->stampRestore(after: $run->secret, before: $run->preUpdate, now: new DateTime(), compromiseFlagOpen: $flagOpen);
		}

		if ($run->restoring === false) {
			$credentials->stampChanges(after: $run->secret, before: $run->preUpdate, now: new DateTime());
		}

		if ($credentials->answersCompromiseWarning(after: $run->secret, before: $run->preUpdate, restored: $restored) === true) {
			$run->secret->setPossiblyCompromisedAt(null);
		}

		return $credentials;
	}//end stampCredentials()

	/**
	 * Tell recipients at partner organisations of a new name or URL
	 * (sharing-federated-recipients 4.5). A new value reaches them through
	 * the share-save, which notifies them itself.
	 *
	 * @param SecretUpdateRun $run The update
	 *
	 * @return void
	 */
	private function notifyPartnersOfDetails(SecretUpdateRun $run): void {
		$before = $run->preUpdate;
		$secret = $run->secret;
		if ($this->federatedShares !== null
			&& array_intersect(Secret::VALUE_FIELDS, array_keys($run->data)) === []
			&& ($before->getName() !== $secret->getName() || $before->getUrl() !== $secret->getUrl())
		) {
			$this->federatedShares->detailsChanged(secretId: $secret->getId(), userId: $run->userId);
		}
	}//end notifyPartnersOfDetails()

	/**
	 * Record the update with the fields it changed.
	 *
	 * @param SecretUpdateRun  $run         The update
	 * @param CredentialFields $credentials The credential rule that stamped it
	 *
	 * @return void
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.1
	 */
	private function auditUpdate(SecretUpdateRun $run, CredentialFields $credentials): void {
		$secret = $run->secret;
		$changedFields = array_values(
			array_diff(
				array_intersect(
					['name', 'url', 'folderId', 'typeId', 'key', 'login', 'additionalFields', 'totp', 'passkeys'],
					array_keys($run->data)
				),
				$credentials->unchanged(after: $secret, before: $run->preUpdate)
			)
		);
		$this->dispatchAudit(
			event: $this->auditEvents->forUser(
				actorId: $run->userId,
				eventType: AuditEventTypes::SECRET_UPDATED,
				objectType: 'secret',
				objectId: $secret->getId(),
				objectName: $secret->getName(),
				metadata: ['changedFields' => $changedFields],
			)
		);
	}//end auditUpdate()

	/**
	 * Snapshot the head and write the updated row. Without a version from a
	 * share-save the row gets now, but always after its stored version, since
	 * the column and the stale check count whole seconds. The row is moved off
	 * the version it was read at by a compare-and-set in the same transaction,
	 * as a share-save does, so a save that commits after the read refuses this
	 * update instead of being overwritten by it.
	 *
	 * @param SecretUpdateRun $run The update: the row with it applied, the row as loaded, the user, the version it was
	 *                             read at (null skips the lock, which a share-save holds already) and the version a
	 *                             share-save locked in
	 *
	 * @return void
	 *
	 * @throws StaleWriteException When the row moved on from the version it was read at
	 * @throws NotFoundException When the row was deleted after it was read
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	private function store(SecretUpdateRun $run): void {
		$savedAt  = $run->savedAt ?? $this->nextVersion(row: $run->preUpdate);
		$snapshot = function () use ($run): void {
			$this->versionService?->snapshotIfChanged(preUpdate: $run->preUpdate, after: $run->secret, actorType: 'user', actorId: $run->userId);
		};

		if ($run->base === null) {
			$this->writeHead(secret: $run->secret, savedAt: $savedAt, snapshot: $snapshot);
			return;
		}

		$this->writeLocked(
			secret: $run->secret,
			move: new VersionMove(base: $run->base, savedAt: $savedAt),
			snapshot: $snapshot,
			stale: fn (): StaleWriteException => new StaleWriteException(current: $this->loadOwned(id: $run->secret->getId(), userId: $run->userId))
		);
	}//end store()

	/**
	 * The version an update stamps a row with: now, but always after its
	 * stored version, since the column and the stale check count whole seconds.
	 *
	 * @param Secret $row The row as read
	 *
	 * @return DateTime
	 */
	private function nextVersion(Secret $row): DateTime {
		return new DateTime('@'.max(time(), ($row->getUpdatedAt()?->getTimestamp() ?? 0) + 1));
	}//end nextVersion()

	/**
	 * Move the row off the version it was read at by a compare-and-set, then
	 * snapshot the head and write the row, all in one transaction. When the
	 * row moved on (or is gone) nothing is snapshotted or written: `$stale`
	 * builds the refusal, inside the transaction, from the row as it is now.
	 *
	 * @param Secret $secret The row with the update applied
	 * @param VersionMove $move The version the update was read at and the new version
	 * @param \Closure $snapshot Keeps the pre-update head as a version when it should be kept
	 * @param \Closure $stale The refusal for a row that moved on; it throws itself when the row is no longer the caller's
	 *
	 * @phpstan-param \Closure(): void $snapshot
	 * @phpstan-param \Closure(): StaleWriteException $stale
	 * @psalm-param \Closure(): void $snapshot
	 * @psalm-param \Closure(): StaleWriteException $stale
	 *
	 * @return void
	 *
	 * @throws StaleWriteException When the row moved on from the version it was read at
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	private function writeLocked(Secret $secret, VersionMove $move, \Closure $snapshot, \Closure $stale): void {
		$this->atomic(
			fn: function () use ($secret, $move, $snapshot, $stale): void {
				if ($this->mapper->advanceVersion(id: $secret->getId(), base: $move->base(), savedAt: $move->savedAt()) === 0) {
					throw $stale();
				}

				$this->writeHead(secret: $secret, savedAt: $move->savedAt(), snapshot: $snapshot);
			},
			db: $this->db
		);
	}//end writeLocked()

	/**
	 * Run `$write` in one transaction, so a row lock it takes with
	 * SecretMapper::advanceVersion() holds until the rest of it commits.
	 *
	 * @param \Closure $write The work; it is rolled back when it throws
	 *
	 * @phpstan-param \Closure(): void $write
	 * @psalm-param \Closure(): void $write
	 *
	 * @return void
	 *
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function inTransaction(\Closure $write): void {
		$this->atomic(fn: $write, db: $this->db);
	}//end inTransaction()

	/**
	 * Snapshot the head and write the updated row at its new version.
	 *
	 * @param Secret $secret The row with the update applied
	 * @param DateTime $savedAt The new version
	 * @param \Closure $snapshot Keeps the pre-update head as a version when it should be kept
	 *
	 * @phpstan-param \Closure(): void $snapshot
	 * @psalm-param \Closure(): void $snapshot
	 *
	 * @return void
	 */
	private function writeHead(Secret $secret, DateTime $savedAt, \Closure $snapshot): void {
		$snapshot();
		$secret->setUpdatedAt($savedAt);
		$this->mapper->update($secret);
	}//end writeHead()

	/**
	 * Delete a secret owned by the user, cascading to its link shares.
	 *
	 * @param string $id The secret ID
	 * @param string $userId The requesting Nextcloud user ID
	 * @param string|null $purgeReason Set when this delete purges a trashed secret:
	 *                                 'owner' or 'retention' (vault-trash-and-archive)
	 *
	 * @return void
	 *
	 * @throws NotFoundException When the secret does not exist
	 * @throws ForbiddenException When the secret belongs to another user
	 * @throws RuntimeException When the partner shares cannot be ended; nothing is deleted then
	 *
	 * @spec openspec/changes/add-secret-audit-trail/tasks.md#task-3.1
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-deleting-the-secret-for-good-removes-bobs-copy
	 */
	public function delete(string $id, string $userId, ?string $purgeReason = null): void {
		$secret = $this->loadOwned(id: $id, userId: $userId);
		$deletion = new SecretDeletion(userId: $userId, purgeReason: $purgeReason);

		// First, so a delete that stops part-way leaves the partner shares revoked rather than live.
		$this->endPartnerShares(secretId: $id, deletion: $deletion);
		$this->deleteSharingGraph(secretId: $id);
		$this->deleteSecretData(secretId: $id);
		$this->mapper->delete($secret);
		$this->logger->info("Keepiq: secret {$id} deleted by {$userId}");

		$this->dispatchAudit(event: $this->deletionEvent(secret: $secret, deletion: $deletion));
	}//end delete()

	/**
	 * Revoke the partner shares of a secret that is deleted for good, so each partner deletes its copy.
	 * The owner's delete tells every partner now; the retention job leaves that to the retry job.
	 *
	 * @param string         $secretId The secret ID
	 * @param SecretDeletion $deletion Who deletes it, and why when it is a purge
	 *
	 * @return void
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-deleting-the-secret-for-good-removes-bobs-copy
	 */
	private function endPartnerShares(string $secretId, SecretDeletion $deletion): void {
		$cascade = $this->deleteCascade ?? throw new RuntimeException('The partner shares of a deleted secret cannot be ended');
		$cascade->endPartnerShares(secretId: $secretId, deletion: $deletion);
	}//end endPartnerShares()

	/**
	 * Remove the sharing graph of a secret: derived link shares, secret
	 * requests, user shares (ShareTargets), group shares and secret
	 * delegations. The mappers for group shares and delegations are optional
	 * dependencies so the existing constructors without them keep compiling;
	 * when wired, a secret delete leaves no orphan sharing-graph rows behind.
	 *
	 * @param string $secretId The secret ID
	 *
	 * @return void
	 */
	private function deleteSharingGraph(string $secretId): void {
		$this->linkShareService->deleteBySecretId($secretId);
		if ($this->secretRequestService !== null) {
			$this->secretRequestService->deleteAllForSecret($secretId);
		}

		if ($this->shareService !== null) {
			$this->shareService->deleteAllForSecret($secretId);
		}

		if ($this->groupShareMapper !== null) {
			$this->groupShareMapper->deleteBySecret($secretId);
		}

		if ($this->secretDelegationMapper !== null) {
			$this->secretDelegationMapper->deleteBySecret($secretId);
		}
	}//end deleteSharingGraph()

	/**
	 * Remove what hangs off a user's secret besides its sharing graph: its
	 * attachments (grants and reference-counted blobs, encrypted-attachments
	 * §3.1) and the grants it holds as a recipient copy, its version history
	 * (secret-version-history §5.2), its rotation flags
	 * (rotation-expiry-policies) and the holder's tags
	 * (vault-favourites-tags-and-last-used).
	 *
	 * @param string $secretId The secret ID
	 *
	 * @return void
	 */
	private function deleteSecretData(string $secretId): void {
		if ($this->attachmentService !== null) {
			$this->attachmentService->deleteForSecret($secretId);
			$this->attachmentService->deleteGrantsForSecretCopy($secretId);
		}

		$this->versionService?->deleteForSecret($secretId);
		$this->rotationService?->deleteForSecret($secretId);
		$this->tagMapper?->deleteBySecret($secretId);
		$this->deleteCascade?->deleteUrls(secretId: $secretId);
	}//end deleteSecretData()

	/**
	 * The audit event of a user's delete. A purge from the trash
	 * (vault-trash-and-archive) records its own event: by the owner, or by
	 * the system when the retention ran out.
	 *
	 * @param Secret         $secret   The deleted row
	 * @param SecretDeletion $deletion Who deleted it, and why when it was a purge
	 *
	 * @return AuditEvent
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
	 */
	private function deletionEvent(Secret $secret, SecretDeletion $deletion): AuditEvent {
		if ($deletion->byRetention() === true) {
			return $this->auditEvents->forSystem(
				eventType: $deletion->eventType(),
				objectType: 'secret',
				objectId: $secret->getId(),
				objectName: $secret->getName(),
				metadata: $deletion->metadata(),
			);
		}

		return $this->auditEvents->forUser(
			actorId: $deletion->userId,
			eventType: $deletion->eventType(),
			objectType: 'secret',
			objectId: $secret->getId(),
			objectName: $secret->getName(),
			metadata: $deletion->metadata(),
		);
	}//end deletionEvent()

	/**
	 * List a user's secrets, paginated, optionally filtered by folder, sorted.
	 *
	 * Blocked secrets (revoked/compromised suite) are included with metadata
	 * only — their encrypted blobs are omitted.
	 *
	 * @param string          $userId The requesting Nextcloud user ID
	 * @param SecretListQuery $query  The filters, state, sort and page window
	 *
	 * @return array{items: array<int,array<string,mixed>>, total: int, page: int, limit: int}
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
	 */
	public function list(string $userId, SecretListQuery $query): array {
		$limit = $this->clampLimit(limit: $query->window->limit);
		$page = max(1, $query->window->page);
		$offset = (($page - 1) * $limit);

		$filter  = $query->filterFor(userId: $userId);
		$secrets = $this->mapper->findByOwner(
			filter: $filter,
			window: new SecretRowWindow(sort: $query->window->sort, direction: $query->window->direction, limit: $limit, offset: $offset)
		);
		$total   = $this->mapper->countByOwner($filter);

		return [
			'items' => $this->withTags(items: $this->serialiseAllFor(secrets: $secrets, userId: $userId), userId: $userId),
			'total' => $total,
			'page' => $page,
			'limit' => $limit,
		];
	}//end list()

	/**
	 * Search a user's secrets with two-stage fuzzy matching.
	 *
	 * @param string          $userId The requesting Nextcloud user ID
	 * @param string          $term   The search term
	 * @param SecretListQuery $query  The page window and the folder, type, star and tag filters (sort and state are not used)
	 *
	 * @return array{items: array<int,array<string,mixed>>, total: int, page: int, limit: int}
	 *
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
	 */
	public function search(string $userId, string $term, SecretListQuery $query): array {
		$search = new SecretSearch(
			userId: $userId,
			term: trim($term),
			query: $query,
			page: max(1, $query->window->page),
			limit: $this->clampLimit(limit: $query->window->limit)
		);

		if ($search->term === '') {
			return ['items' => [], 'total' => 0, 'page' => $search->page, 'limit' => $search->limit];
		}

		return $this->searchPage(matched: $this->searchMatches(search: $search), search: $search);
	}//end search()

	/**
	 * The secrets matching a search term, narrowed to the active list filters.
	 *
	 * The requested window lets the paged scan stop early once it is filled
	 * with margin (bound-fuzzy-secret-search §1.2/§1.4). With a list filter
	 * the window says nothing about how many survive it, so the scan then
	 * runs to its ceiling.
	 *
	 * @param SecretSearch $search The search, with a non-empty term
	 *
	 * @return Secret[]
	 */
	private function searchMatches(SecretSearch $search): array {
		$tag = mb_strtolower(trim((string)$search->query->filters->tag));
		if ($this->hasListFilters(query: $search->query, tag: $tag) === false) {
			return $this->fuzzyMatch(userId: $search->userId, term: $search->term, targetCount: $search->targetCount());
		}

		$matched = $this->fuzzyMatch(userId: $search->userId, term: $search->term, targetCount: 0);
		return $this->keepListFilters(secrets: $matched, userId: $search->userId, query: $search->query, tag: $tag);
	}//end searchMatches()

	/**
	 * Whether a folder, type, star or tag filter is active.
	 *
	 * @param SecretListQuery $query The list filters
	 * @param string          $tag   The lowercased, trimmed tag filter
	 *
	 * @return bool
	 */
	private function hasListFilters(SecretListQuery $query, string $tag): bool {
		return $query->filters->folderId !== null
			|| $query->filters->typeId !== null
			|| $query->filters->favourite === true
			|| $tag !== '';
	}//end hasListFilters()

	/**
	 * One page of search hits, serialised for the user with their tags.
	 *
	 * @param Secret[]     $matched Every hit, in order
	 * @param SecretSearch $search  The search, for its user and page
	 *
	 * @return array{items: array<int,array<string,mixed>>, total: int, page: int, limit: int}
	 */
	private function searchPage(array $matched, SecretSearch $search): array {
		$items = $this->serialiseAllFor(secrets: $search->pageOf(matched: $matched), userId: $search->userId);

		return [
			'items' => $this->withTags(items: $items, userId: $search->userId),
			'total' => count($matched),
			'page' => $search->page,
			'limit' => $search->limit,
		];
	}//end searchPage()

	/**
	 * Narrow search hits to the list filters the vault list shows as active
	 * (folder, type, the holder's star and tag). The allowed rows come from
	 * the same SQL list() runs, so the filters mean the same in both: the
	 * Passkey type also keeps logins that carry a passkey, a tag is the
	 * holder's own.
	 *
	 * @param Secret[]        $secrets The search hits
	 * @param string          $userId  The holder
	 * @param SecretListQuery $query   The folder, type and star filters
	 * @param string          $tag     Only rows carrying this tag, normalised ('' = any)
	 *
	 * @return Secret[]
	 *
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
	 * @spec openspec/specs/login-one-time-codes/spec.md#requirement-the-passkey-type-filter-also-finds-logins-with-passkeys
	 */
	private function keepListFilters(array $secrets, string $userId, SecretListQuery $query, string $tag): array {
		if ($secrets === []) {
			return [];
		}

		$tagFilter = null;
		if ($tag !== '') {
			$tagFilter = $tag;
		}

		$live  = SecretMapper::STATE_LIVE;
		$filter = $query->filterFor(userId: $userId)->inStateTagged(state: $live, tag: $tagFilter);
		$total  = $this->mapper->countByOwner($filter);
		if ($total === 0) {
			return [];
		}

		$allowed = [];
		foreach ($this->mapper->findByOwner(filter: $filter, window: new SecretRowWindow(limit: $total)) as $row) {
			$allowed[(string)$row->getId()] = true;
		}

		return array_values(
			array_filter(
				$secrets,
				static fn (Secret $secret): bool => isset($allowed[(string)$secret->getId()])
			)
		);
	}//end keepListFilters()

	/**
	 * Resolve the matching secrets for a fuzzy search term: a bounded SQL
	 * substring pre-filter merged with a PAGED PHP Levenshtein scan,
	 * deduplicated by ID (bound-fuzzy-secret-search §1.2).
	 *
	 * The scan reads fixed-size pages (FUZZY_SCAN_PAGE_SIZE) and stops when
	 * (a) the requested result window is filled with margin, (b) the hard
	 * candidate ceiling (FUZZY_SCAN_MAX_CANDIDATES) is reached, or (c) the
	 * vault is exhausted. It never derives a load size from countByOwner.
	 *
	 * @param string $userId The Nextcloud user ID
	 * @param string $term The search term
	 * @param int $targetCount The requested result-window size (0 = no
	 *                         early stop; scan to the ceiling)
	 *
	 * @return Secret[]
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-archiving-a-secret
	 */
	public function fuzzyMatch(string $userId, string $term, int $targetCount = 0): array {
		$matched = [];

		// Stage 1: SQL substring pre-filter, bounded to the same ceiling.
		foreach ($this->mapper->searchByNameOrUrl('user', $userId, $term, self::FUZZY_SCAN_MAX_CANDIDATES) as $secret) {
			$matched[$secret->getId()] = $secret;
		}

		// Stage 2: paged Levenshtein scan, bounded by the candidate ceiling.
		$matched = $this->fuzzyPagedScan(
			scan: ['userId' => $userId, 'term' => $term, 'targetCount' => $targetCount],
			matched: $matched
		);

		return array_values($matched);
	}//end fuzzyMatch()

	/**
	 * Page through the owner's live secrets and union every Levenshtein hit into
	 * the already matched set, bounded by the candidate ceiling.
	 *
	 * @param array{userId: string, term: string, targetCount: int} $scan The owner whose vault is scanned, the
	 *        search term (tolerance 1 up to five characters, else 2) and the requested window size (0: no early stop)
	 * @param array<string,Secret> $matched The rows already matched
	 *
	 * @return array<string,Secret>
	 */
	private function fuzzyPagedScan(array $scan, array $matched): array {
		$offset = 0;
		while ($offset < self::FUZZY_SCAN_MAX_CANDIDATES) {
			$pageRows = $this->fuzzyScanPage(userId: $scan['userId'], offset: $offset);
			if ($pageRows === []) {
				break;
			}

			$matched += $this->fuzzyTermHits(page: ['rows' => $pageRows, 'matched' => $matched], term: $scan['term']);
			$offset += self::FUZZY_SCAN_PAGE_SIZE;
			if ($this->fuzzyScanDone(pageSize: count($pageRows), progress: [count($matched), $scan['targetCount']]) === true) {
				break;
			}
		}//end while

		return $matched;
	}//end fuzzyPagedScan()

	/**
	 * The rows on one scan page that fuzzy-match the term and are not already matched.
	 *
	 * @param array{rows: array<int,Secret>, matched: array<string,Secret>} $page One page of the owner's secrets and the rows already matched
	 * @param string $term The search term
	 *
	 * @return array<string,Secret>
	 */
	private function fuzzyTermHits(array $page, string $term): array {
		return $this->fuzzyPageHits(
			pageRows: $page['rows'],
			matched: $page['matched'],
			termLower: mb_strtolower($term),
			tolerance: $this->fuzzyTolerance(term: $term)
		);
	}//end fuzzyTermHits()

	/**
	 * The Levenshtein tolerance for a term: 1 up to five characters, else 2.
	 *
	 * @param string $term The search term
	 *
	 * @return int
	 */
	private function fuzzyTolerance(string $term): int {
		if (mb_strlen($term) <= 5) {
			return 1;
		}

		return 2;
	}//end fuzzyTolerance()

	/**
	 * One page of the owner's live secrets, sorted by name.
	 *
	 * @param string $userId The owner whose vault is scanned
	 * @param int $offset The first row of the page
	 *
	 * @return array<int,Secret>
	 */
	private function fuzzyScanPage(string $userId, int $offset): array {
		return $this->mapper->findByOwner(
			filter: new SecretListFilter(ownerType: 'user', ownerId: $userId, state: SecretMapper::STATE_LIVE),
			window: new SecretRowWindow(sort: 'name', limit: self::FUZZY_SCAN_PAGE_SIZE, offset: $offset)
		);
	}//end fuzzyScanPage()

	/**
	 * Whether the scan can stop after a page: the result window is filled with margin (§1.2a; the factor-2 margin
	 * keeps ranking stable for the requested page without scanning the remainder of the vault), or the page was
	 * short, so the vault is exhausted.
	 *
	 * @param int $pageSize The rows on the page just scanned
	 * @param array{0: int, 1: int} $progress The rows matched so far and the requested window size (0 for no early stop)
	 *
	 * @return bool
	 */
	private function fuzzyScanDone(int $pageSize, array $progress): bool {
		[$matchedCount, $targetCount] = $progress;
		if ($targetCount > 0 && $matchedCount >= ($targetCount * 2)) {
			return true;
		}

		return $pageSize < self::FUZZY_SCAN_PAGE_SIZE;
	}//end fuzzyScanDone()

	/**
	 * The rows on one scan page that fuzzy-match the term and are not already
	 * matched, keyed by secret id so the caller can union them in.
	 *
	 * @param array<int,Secret> $pageRows One page of the owner's secrets
	 * @param array<string,Secret> $matched The rows already matched
	 * @param string $termLower The lower-cased search term
	 * @param int $tolerance The Levenshtein tolerance
	 *
	 * @return array<string,Secret>
	 */
	private function fuzzyPageHits(array $pageRows, array $matched, string $termLower, int $tolerance): array {
		$hits = [];
		foreach ($pageRows as $secret) {
			if (isset($matched[$secret->getId()]) === true) {
				continue;
			}

			if ($this->isFuzzyHit(secret: $secret, termLower: $termLower, tolerance: $tolerance) === true) {
				$hits[$secret->getId()] = $secret;
			}
		}

		return $hits;
	}//end fuzzyPageHits()

	/**
	 * Decide whether a secret's name or url is within Levenshtein tolerance of
	 * the term. Also checks per-word distance so a typo in one token of a
	 * longer name still matches.
	 *
	 * @param Secret $secret The secret to test
	 * @param string $termLower The lowercase search term
	 * @param int $tolerance The maximum Levenshtein distance
	 *
	 * @return bool
	 */
	private function isFuzzyHit(Secret $secret, string $termLower, int $tolerance): bool {
		foreach ($this->fuzzyCandidates(secret: $secret) as $candidate) {
			if ($this->fuzzyDistance(candidate: $candidate, termLower: $termLower) <= $tolerance) {
				return true;
			}
		}

		return false;
	}//end isFuzzyHit()

	/**
	 * The lowercased texts a search term is matched against: the name, and the
	 * url when the secret has one.
	 *
	 * @param Secret $secret The secret to test
	 *
	 * @return list<string>
	 */
	private function fuzzyCandidates(Secret $secret): array {
		$candidates = [mb_strtolower($secret->getName())];
		if ($secret->getUrl() !== null && $secret->getUrl() !== '') {
			$candidates[] = mb_strtolower((string)$secret->getUrl());
		}

		return $candidates;
	}//end fuzzyCandidates()

	/**
	 * The Levenshtein distance of the term to the whole candidate or to its closest word, whichever is smaller.
	 *
	 * @param string $candidate The lowercased name or url
	 * @param string $termLower The lowercase search term
	 *
	 * @return int
	 */
	private function fuzzyDistance(string $candidate, string $termLower): int {
		return min(
			levenshtein($termLower, $candidate),
			$this->closestWordDistance(candidate: $candidate, termLower: $termLower)
		);
	}//end fuzzyDistance()

	/**
	 * The smallest edit distance between the term and any word of the candidate.
	 *
	 * @param string $candidate The lowercased name or URL.
	 * @param string $termLower The lowercased search term.
	 *
	 * @return int The distance, or PHP_INT_MAX when the candidate has no word.
	 */
	private function closestWordDistance(string $candidate, string $termLower): int {
		$words = preg_split('/[\s\/\.\-_]+/', $candidate);
		$closest = PHP_INT_MAX;
		if ($words === false) {
			return $closest;
		}

		foreach ($words as $word) {
			if ($word !== '') {
				$closest = min($closest, levenshtein($termLower, $word));
			}
		}

		return $closest;
	}//end closestWordDistance()

	/**
	 * Add the holder's tags to serialised secrets (vault-favourites-tags-and-last-used).
	 * Every item gets a `tags` list, empty when it has none or no tag mapper is wired.
	 *
	 * @param array<int,array<string,mixed>> $items  Serialised secrets of the user
	 * @param string                         $userId The holder
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
	 */
	public function withTags(array $items, string $userId): array {
		$tags = [];
		if ($this->tagMapper !== null && $items !== []) {
			$tags = $this->tagMapper->findTagsBySecretIds($userId, array_map(static fn (array $item): string => (string)$item['id'], $items));
		}

		foreach ($items as $index => $item) {
			$items[$index]['tags'] = ($tags[(string)$item['id']] ?? []);
		}

		return $items;
	}//end withTags()

	/**
	 * Serialise listed secrets for their holder, withholding encrypted blobs
	 * when its suite blocks, or when it is a recipient's copy of a privileged
	 * login outside an approved window (capability-requirements-from-the-matrix 3.1).
	 *
	 * @param Secret[] $secrets The secrets
	 * @param string   $userId  The holder they are listed for
	 *
	 * @return list<array<string,mixed>>
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-use-of-a-privileged-login-needs-an-approved-time-window
	 */
	private function serialiseAllFor(array $secrets, string $userId): array {
		return array_map(fn (Secret $secret): array => $this->serialiseFor(secret: $secret, userId: $userId), $secrets);
	}//end serialiseAllFor()

	/**
	 * Serialise one listed secret for its holder (see serialiseAllFor()).
	 *
	 * @param Secret $secret The secret
	 * @param string $userId The holder it is listed for
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-use-of-a-privileged-login-needs-an-approved-time-window
	 */
	private function serialiseFor(Secret $secret, string $userId): array {
		$data = $this->serialiseWithBlocking(secret: $secret);
		if ($this->privilegedGate === null || ($data['blocked'] ?? false) === true) {
			return $data;
		}

		return $this->privilegedGate->servable(secret: $secret, data: $data, to: new ServedTo(userId: $userId, channel: 'web'));
	}//end serialiseFor()

	/**
	 * Serialise one listed row, without its ciphertext when its suite blocks it.
	 *
	 * @param Secret $secret The row
	 *
	 * @return array<string,mixed>
	 */
	private function serialiseWithBlocking(Secret $secret): array {
		$reason = $this->suiteBlockReason(secret: $secret);
		if ($reason !== null) {
			return $secret->jsonSerializeBlocked($reason);
		}

		return $secret->jsonSerialize();
	}//end serialiseWithBlocking()

	/**
	 * Determine whether a secret's encryption suite blocks access, returning
	 * the human-readable reason or null when accessible.
	 *
	 * @param Secret $secret The secret
	 *
	 * @return string|null The block reason, or null if accessible
	 */
	private function suiteBlockReason(Secret $secret): ?string {
		try {
			$suite = $this->suiteMapper->findById($secret->getEncryptionSuiteId());
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return 'Encryption suite not found';
		}

		if (in_array($suite->getStatus(), self::BLOCKING_STATUSES, true) === true) {
			// A secret carrying a migration failure on a now-compromised suite is
			// not merely "behind a blocked suite" — it is a secret compromise
			// recovery could not carry across, and the user needs to be told
			// that specifically rather than being shown the generic suite
			// message. The ciphertext is retained; only access is blocked, so an
			// older master password could still recover it.
			if ($secret->getMigrationError() !== null) {
				return 'Could not be decrypted with the previous key during compromise recovery, '
					. 'so it did not migrate. The stored value is retained but cannot be opened.';
			}

			return 'Encryption suite is ' . $suite->getStatus();
		}

		return null;
	}//end suiteBlockReason()

	/**
	 * Load a secret and verify the requester owns it.
	 *
	 * @param string $id The secret ID
	 * @param string $userId The requesting Nextcloud user ID
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist
	 * @throws ForbiddenException When the secret belongs to another user
	 */
	private function loadOwned(string $id, string $userId): Secret {
		$secret = $this->findOrNotFound(id: $id);
		if ($secret->getOwnerType() !== 'user' || $secret->getOwnerId() !== $userId) {
			throw new ForbiddenException(message: 'Secret belongs to another user');
		}

		// A copy whose access ended answers as an unknown secret
		// (sharing-use-only-and-expiring-shares D5).
		if ($this->accessHasEnded(secret: $secret) === true) {
			throw new NotFoundException(message: 'Secret not found');
		}

		return $secret;
	}//end loadOwned()

	/**
	 * A secret the user may open, read without an audit event or a use mark.
	 *
	 * For a link preview: it checks ownership and ended access like get(), but
	 * reads no value, writes no secret.read event and does not mark the secret
	 * used. It skips get()'s suite-block and privileged-window checks, so use
	 * it only for the name and type, never to serve a secret field.
	 *
	 * @param string $id The secret ID
	 * @param string $userId The requesting Nextcloud user ID
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist or its access ended
	 * @throws ForbiddenException When the secret belongs to another user
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function findReadable(string $id, string $userId): Secret {
		return $this->loadOwned(id: $id, userId: $userId);
	}//end findReadable()

	/**
	 * Load a secret by id.
	 *
	 * @param string $id The secret ID
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist
	 */
	private function findOrNotFound(string $id): Secret {
		try {
			return $this->mapper->findById($id);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			throw new NotFoundException(message: 'Secret not found');
		}
	}//end findOrNotFound()

	/**
	 * Whether a copy's access has ended.
	 *
	 * @param Secret $secret The secret
	 *
	 * @return bool
	 */
	private function accessHasEnded(Secret $secret): bool {
		$accessEnds = $secret->getAccessExpiresAt();
		return $accessEnds !== null && $accessEnds <= new DateTime();
	}//end accessHasEnded()

	/**
	 * The user's own row, refused as update() refuses it: a write lock, a
	 * missing or ended copy, another user's row, a use-only or read-only copy.
	 *
	 * @param string $id The secret ID
	 * @param string[] $fields The fields the edit changes
	 * @param string $userId The requesting Nextcloud user ID
	 *
	 * @return Secret
	 *
	 * @throws WriteLockedException When a compromise-recovery migration is in progress
	 * @throws NotFoundException When the secret does not exist or its access ended
	 * @throws ForbiddenException When the row is not the user's or the copy may not be edited
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	public function loadForUpdate(string $id, array $fields, string $userId): Secret {
		$this->assertNotWriteLocked(userId: $userId);

		return $this->loadOwned(id: $id, userId: $userId)->assertEditableByHolder(fields: $fields);
	}//end loadForUpdate()

	/**
	 * The value fields an update writes with a value other than the stored
	 * one, compared as update() stores them. Resending the stored ciphertext
	 * changes nothing, so it does not count.
	 *
	 * @param Secret $secret The row as loaded
	 * @param array<string,mixed> $data The update data
	 *
	 * @return string[]
	 */
	private function changedValueFields(Secret $secret, array $data): array {
		$stored = [
			'key' => $secret->getKey(),
			'login' => $secret->getLogin(),
			'additionalFields' => $secret->getAdditionalFields(),
			'totp' => $secret->getTotp(),
			'passkeys' => $secret->getPasskeys(),
		];

		$changed = [];
		foreach ($stored as $field => $value) {
			if (array_key_exists($field, $data) === false) {
				continue;
			}

			$new = $this->nullableString(value: $data[$field]);
			if ($field === 'key') {
				$new = (string)$data[$field];
			}

			if ($new !== $value) {
				$changed[] = $field;
			}
		}

		return $changed;
	}//end changedValueFields()

	/**
	 * Assert the user has an active encryption suite, or block.
	 *
	 * Public probe used by the batch-import commit (ImportService) so a whole
	 * chunk fails fast with a 412 when the user cannot create secrets, rather
	 * than each item throwing the same block independently. Reuses the same
	 * suite resolution as create() — no duplicated suite logic.
	 *
	 * @param string $userId The Nextcloud user ID
	 *
	 * @return void
	 *
	 * @throws SuiteBlockedException When no active suite exists
	 *
	 * @spec openspec/specs/secret-import/spec.md#requirement-chunked-batch-commit
	 */
	public function assertActiveSuite(string $userId): void {
		$this->getActiveSuiteOrBlock(userId: $userId);
	}//end assertActiveSuite()

	/**
	 * Resolve the user's active encryption suite or block with a 403.
	 *
	 * @param string $userId The Nextcloud user ID
	 *
	 * @return EncryptionSuite
	 *
	 * @throws SuiteBlockedException When no active suite exists
	 */
	private function getActiveSuiteOrBlock(string $userId): EncryptionSuite {
		try {
			return $this->suiteMapper->findActiveByOwner('user', $userId);
			// See the note above: findActiveByOwner() bounds the query with
			// maxResults(1), so MultipleObjectsReturnedException is unreachable.
		} catch (DoesNotExistException) {
			throw new SuiteBlockedException(message: 'No active encryption suite — it may be revoked or not yet created');
		}
	}//end getActiveSuiteOrBlock()

	/**
	 * Throw a WriteLockedException when the owner has an in-progress migration.
	 *
	 * @param string $userId The Nextcloud user ID
	 *
	 * @return void
	 *
	 * @throws WriteLockedException When the owner is write-locked
	 */
	private function assertNotWriteLocked(string $userId): void {
		if ($this->migrationService->isWriteLocked('user', $userId) === true) {
			throw new WriteLockedException(message: 'A compromise-recovery migration is in progress');
		}
	}//end assertNotWriteLocked()

	/**
	 * Clamp a requested limit into the allowed range.
	 *
	 * @param int $limit The requested limit
	 *
	 * @return int
	 */
	private function clampLimit(int $limit): int {
		if ($limit <= 0) {
			return self::DEFAULT_LIMIT;
		}

		return min($limit, self::MAX_LIMIT);
	}//end clampLimit()

	/**
	 * Load an owned secret WITHOUT dispatching a secret.read audit event
	 * (rotation-expiry-policies §5.1) — for metadata-only lookups such as
	 * effective-expiry resolution; no encrypted blob leaves this path.
	 *
	 * @param string $id The secret UUID
	 * @param string $userId The caller (must own the secret)
	 * @param string|null $baseUpdatedAt The version an offline change was made from; a
	 *                                   secret changed since is refused (offline-edit-queue)
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist
	 * @throws ForbiddenException When the secret belongs to another user
	 * @throws \OCA\Keepiq\Exception\StaleWriteException When it changed since `baseUpdatedAt`
	 *
	 * @spec openspec/specs/rotation-expiry-policies/spec.md#requirement-per-secret-expiry-without-ciphertext-change
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function findOwned(string $id, string $userId, ?string $baseUpdatedAt=null): Secret {
		$secret = $this->loadOwned(id: $id, userId: $userId);
		$this->editGuard->assertUnchangedSince(secret: $secret, baseUpdatedAt: $baseUpdatedAt);

		return $secret;
	}//end findOwned()

	/**
	 * Set or clear a secret's per-secret expiry (rotation-expiry-policies
	 * §2.3) — owner-only; NEVER touches ciphertext or `key_updated_at`.
	 *
	 * The row is moved off the version it was read at, as an update is, so
	 * its new version always follows the stored one. The expiry is not part
	 * of the value, so a save that lands between the read and the write is
	 * kept and the expiry is set once more on the row as it is now.
	 *
	 * @param string $id The secret UUID
	 * @param DateTime|null $expiresAt The expiry instant (null = clear)
	 * @param string $userId The caller (must own the secret)
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret does not exist
	 * @throws ForbiddenException When the secret belongs to another user
	 * @throws StaleWriteException When the row moved on twice during the write
	 *
	 * @spec openspec/changes/rotation-expiry-policies/specs/rotation-expiry-policies/spec.md#requirement-per-secret-expiry
	 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-concurrent-server-changes-are-never-overwritten-silently
	 */
	public function setExpiry(string $id, ?DateTime $expiresAt, string $userId): Secret {
		$write = function (Secret $secret) use ($expiresAt, $userId): Secret {
			$run = new SecretUpdateRun(secret: $secret, data: [], userId: $userId, savedAt: null, restoring: false);
			$secret->setExpiresAt($expiresAt);
			$this->store(run: $run);

			return $secret;
		};

		try {
			$secret = $write($this->loadOwned(id: $id, userId: $userId));
		} catch (StaleWriteException $e) {
			$secret = $write($e->getCurrent());
		}

		$this->dispatchAudit(
			event: $this->auditEvents->forUser(
				actorId: $userId,
				eventType: AuditEventTypes::SECRET_EXPIRY_SET,
				objectType: 'secret',
				objectId: $id,
				objectName: $secret->getName(),
				metadata: ['expiresAt' => $expiresAt?->format('c')],
			)
		);

		return $secret;
	}//end setExpiry()

	/**
	 * Refuse a `totp` or `passkeys` value on an application-owned write: that
	 * surface does not store them, and dropping them would answer success for
	 * a value that was never kept. `''` means "not set" and passes.
	 *
	 * @param array<string,mixed> $data The submitted fields
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When either field carries a value
	 */
	private function refuseApplicationValueFields(array $data): void {
		foreach (['totp', 'passkeys'] as $field) {
			if ($this->nullableString(value: $data[$field] ?? null) !== null) {
				throw new InvalidArgumentException('totp and passkeys are not supported on an application-owned secret');
			}
		}
	}//end refuseApplicationValueFields()

	/**
	 * Normalise a value to a non-empty string or null.
	 *
	 * @param mixed $value The raw value
	 *
	 * @return string|null
	 */
	private function nullableString($value): ?string {
		if ($value === null) {
			return null;
		}

		$value = (string)$value;
		if ($value === '') {
			return null;
		}

		return $value;
	}//end nullableString()
}//end class
