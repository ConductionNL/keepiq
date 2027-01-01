<?php

/**
 * Keepiq Encryption Suite Controller
 *
 * API controller for EncryptionSuite CRUD operations.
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

use Exception;
use InvalidArgumentException;
use OCA\Keepiq\Attribute\VaultKeyProofRequired;
use OCA\Keepiq\Exception\ConflictException;
use OCA\Keepiq\Exception\ReinstateRefusedException;
use OCA\Keepiq\Exception\SuiteMigrationInProgressException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\AdminSuiteRevocationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\EmergencyEnvelopeInvalidationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\EncryptionSuiteServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MigrationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\VaultKeyProofServiceInterface;
use OCA\Keepiq\Service\SuiteRevocation;
use OCA\Keepiq\Settings\PeopleAdminSettings;
use OCA\Keepiq\Support\MessageResponse;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;
use RuntimeException;
use Throwable;

/**
 * API controller for EncryptionSuite CRUD operations.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The suite lifecycle this
 *   controller owns — create, show, revoke, reinstate, routine re-key,
 *   compromise recovery and now vault-key-proof challenge issuance — legitimately
 *   coordinates several services and the guard attribute. Adding
 *   VaultKeyProofService for the challenge endpoint pushed it to 13; splitting
 *   the challenge onto its own controller would add a route surface for one
 *   trivial method without reducing the domain coupling that the rest carries.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) Same cause: the aggregate
 *   is the sum of small endpoints that each map their own exceptions to a
 *   status. It reached the threshold when both revoke paths gained the 409 for
 *   a suite that is part of an in-progress migration (keepiq#803). Splitting
 *   the two revoke endpoints off would duplicate validateOwnership() and the
 *   emergency-access safeguard, not remove any branch.
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) 11 against a threshold of 10.
 *   The eleventh is reenrol(): the same enrolment as create(), but it carries
 *   #[PasswordConfirmationRequired] for a user whose suites were all revoked
 *   (keepiq#860). Nextcloud reads that attribute per action, so the stricter
 *   path needs its own method; a separate controller would have to duplicate
 *   the private enrol() body it shares with create().
 */
class EncryptionSuiteController extends OCSController {
	/**
	 * Why enrol() refuses a suite, by reason: the status and the body it answers.
	 * The two-factor refusal carries its code (admin-vault-policies D3).
	 *
	 * @var array<string,array{0: int, 1: array<string,string>}>
	 */
	private const ENROL_REFUSALS = [
		'missingKeys' => [
			Http::STATUS_BAD_REQUEST,
			['message' => 'Missing required parameters: publicKey and encryptedPrivateKey are required'],
		],
		'twoFactor'   => [
			Http::STATUS_FORBIDDEN,
			[
				'message' => 'Your organisation requires two-factor login before you can open your vault',
				'code'    => \OCA\Keepiq\Service\TwoFactorGate::CODE,
			],
		],
		'writeLocked' => [
			Http::STATUS_FORBIDDEN,
			['message' => 'Write locked: an active key migration is in progress'],
		],
	];

	/**
	 * Constructor for EncryptionSuiteController.
	 *
	 * @param IRequest $request The request object
	 * @param EncryptionSuiteServiceInterface $suiteService The suite service
	 * @param MigrationServiceInterface $migrationService The migration service
	 * @param IUserSession $userSession The user session
	 * @param VaultKeyProofServiceInterface $proofService The vault-key-proof service (issues challenges)
	 * @param EmergencyEnvelopeInvalidationServiceInterface $emergencyService The emergency-envelope service (revoke safeguard)
	 * @param \OCA\Keepiq\Service\TwoFactorGate $twoFactor The two-factor vault policy (admin-vault-policies D3)
	 * @param AdminSuiteRevocationServiceInterface $adminRevocation The administrator force-revoke, plain and compromise
	 * @param \OCA\Keepiq\Service\PasskeyService|null $passkeyService The passkey service (passkey vault login; null when unwired)
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private EncryptionSuiteServiceInterface $suiteService,
		private MigrationServiceInterface $migrationService,
		private IUserSession $userSession,
		private VaultKeyProofServiceInterface $proofService,
		private EmergencyEnvelopeInvalidationServiceInterface $emergencyService,
		private \OCA\Keepiq\Service\TwoFactorGate $twoFactor,
		private AdminSuiteRevocationServiceInterface $adminRevocation,
		private ?\OCA\Keepiq\Service\PasskeyService $passkeyService = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * List suites for the current user.
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 * @spec openspec/specs/vault-policies/spec.md#requirement-vault-unlock-requires-nextcloud-two-factor-login
	 */
	#[NoAdminRequired]
	public function index(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$userId = $user->getUID();
		$suites = $this->suiteService->getSuitesByOwner(ownerType: 'user', ownerId: $userId);

		// The two-factor policy withholds the wrapped private key, and only
		// that: other screens still read status and certificates here
		// (admin-vault-policies D3).
		$blocked = $this->twoFactor->blocks(userId: $userId);

		return new JSONResponse(
			data: array_map(
				static fn ($suite) => self::withholdKey(suite: $suite->jsonSerialize(), blocked: $blocked),
				$suites
			)
		);
	}//end index()

	/**
	 * Get a specific suite.
	 *
	 * @param string $id The suite ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 * @spec openspec/specs/vault-policies/spec.md#requirement-vault-unlock-requires-nextcloud-two-factor-login
	 */
	#[NoAdminRequired]
	public function show(string $id): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$suite = $this->suiteService->getSuite($id);
			$this->validateOwnership(suite: $suite);
			$blocked = $this->twoFactor->blocks(userId: (string)$this->userSession->getUser()?->getUID());
			return new JSONResponse(data: self::withholdKey(suite: $suite->jsonSerialize(), blocked: $blocked));
		} catch (Exception $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_NOT_FOUND);
		}
	}//end show()

	/**
	 * Drop the wrapped private key from a serialized suite when the
	 * two-factor policy blocks the owner, and say why.
	 *
	 * @param array<string,mixed> $suite The serialized suite
	 * @param bool $blocked Whether the policy blocks the owner
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/vault-policies/spec.md#requirement-vault-unlock-requires-nextcloud-two-factor-login
	 */
	private static function withholdKey(array $suite, bool $blocked): array {
		if ($blocked === false) {
			return $suite;
		}

		unset($suite['privateKey']);
		$suite['unlockBlocked'] = \OCA\Keepiq\Service\TwoFactorGate::CODE;

		return $suite;
	}//end withholdKey()

	/**
	 * Whether both halves of the submitted key material are present.
	 *
	 * Extracted from create() because these four comparisons were three of that
	 * method's ten branches, and an endpoint's parameter contract reads better as a
	 * named question than as a chain inside the flow it guards.
	 *
	 * @param string|null $publicKey The submitted public key
	 * @param string|null $encryptedPrivateKey The submitted private-key envelope
	 *
	 * @return bool True when both are present and non-empty
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-suite-creation-on-first-login
	 */
	private function hasKeyMaterial(string|null $publicKey, string|null $encryptedPrivateKey): bool {
		return $this->isFilled(value: $publicKey) && $this->isFilled(value: $encryptedPrivateKey);
	}//end hasKeyMaterial()

	/**
	 * Whether a submitted value is present and non-empty.
	 *
	 * @param string|null $value The submitted value
	 *
	 * @return bool True when it is neither null nor ''
	 */
	private function isFilled(string|null $value): bool {
		return $value !== null && $value !== '';
	}//end isFilled()

	/**
	 * Create a new EncryptionSuite for the current user.
	 *
	 * Refused for a user whose earlier suite was revoked or replaced and who has
	 * no active suite now: that is exactly the state a force-revoke leaves, and
	 * a stolen session could otherwise enrol a key pair it owns and become the
	 * user's identity for every new share (keepiq#860). Such a user enrols
	 * through reenrol(), which asks for their Nextcloud password first.
	 *
	 * @param string $publicKey The PEM-encoded public key
	 * @param string $encryptedPrivateKey The encrypted private key
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 201 400 403 409 503
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 * @spec openspec/specs/vault-policies/spec.md#requirement-vault-unlock-requires-nextcloud-two-factor-login
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-re-enrolment-after-a-revocation-requires-a-fresh-password-confirmation
	 */
	#[NoAdminRequired]
	public function create(
		?string $publicKey = null,
		?string $encryptedPrivateKey = null,
	): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		if ($this->needsFreshConfirmation(userId: $user->getUID()) === true) {
			return new JSONResponse(
				data: [
					'error' => 'reauthentication_required',
					'message' => 'Your previous vault key was revoked. Confirm your password to set up a new one.',
				],
				statusCode: Http::STATUS_FORBIDDEN
			);
		}

		return $this->enrol(userId: $user->getUID(), publicKey: $publicKey, encryptedPrivateKey: $encryptedPrivateKey);
	}//end create()

	/**
	 * Create a new EncryptionSuite after a revocation, behind a fresh password confirmation.
	 *
	 * The same enrolment as create(), guarded by Nextcloud sudo so that a
	 * session alone cannot replace a revoked identity (keepiq#860). Single
	 * sign-on accounts that cannot confirm a password pass the guard; ending the
	 * user's sessions on a compromise force-revoke is what covers them.
	 *
	 * @param string $publicKey The PEM-encoded public key
	 * @param string $encryptedPrivateKey The encrypted private key
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 201 400 403 409 503
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-re-enrolment-after-a-revocation-requires-a-fresh-password-confirmation
	 */
	#[NoAdminRequired]
	#[PasswordConfirmationRequired]
	public function reenrol(
		?string $publicKey = null,
		?string $encryptedPrivateKey = null,
	): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		return $this->enrol(userId: $user->getUID(), publicKey: $publicKey, encryptedPrivateKey: $encryptedPrivateKey);
	}//end reenrol()

	/**
	 * Whether the user has only retired suites: revoked or replaced, none active.
	 *
	 * @param string $userId The Nextcloud user
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-re-enrolment-after-a-revocation-requires-a-fresh-password-confirmation
	 */
	private function needsFreshConfirmation(string $userId): bool {
		$retired = false;
		foreach ($this->suiteService->getSuitesByOwner(ownerType: 'user', ownerId: $userId) as $suite) {
			if ($suite->getStatus() === 'active') {
				return false;
			}

			if (in_array($suite->getStatus(), ['revoked', 'compromised'], true) === true) {
				$retired = true;
			}
		}

		return $retired;
	}//end needsFreshConfirmation()

	/**
	 * Enrol a new suite for a user: the body create() and reenrol() share.
	 *
	 * @param string      $userId              The Nextcloud user
	 * @param string|null $publicKey           The PEM-encoded public key
	 * @param string|null $encryptedPrivateKey The encrypted private key
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-suite-creation-on-first-login
	 */
	private function enrol(string $userId, ?string $publicKey, ?string $encryptedPrivateKey): JSONResponse {
		$refusal = $this->enrolRefusal(
			userId: $userId,
			hasKeyMaterial: $this->hasKeyMaterial(publicKey: $publicKey, encryptedPrivateKey: $encryptedPrivateKey)
		);
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$suite = $this->suiteService->createSuite(
				ownerType: 'user',
				ownerId: $userId,
				publicKeyPem: (string)$publicKey,
				encryptedPrivateKey: (string)$encryptedPrivateKey
			);
		} catch (InvalidArgumentException|RuntimeException $e) {
			return $this->enrolFailure(error: $e);
		}

		return new JSONResponse(data: $suite->jsonSerialize(), statusCode: Http::STATUS_CREATED);
	}//end enrol()

	/**
	 * Why a user may not enrol a suite now, or null when they may. The checks
	 * run in order and stop at the first refusal:
	 *  - both keys present, checked here so a missing body answers 400 and not a
	 *    500 from the dispatcher failing to bind non-nullable arguments;
	 *  - no first suite without a second factor when the policy applies
	 *    (admin-vault-policies D3);
	 *  - no new suite while a key-compromise migration runs: the old suite must
	 *    finish re-encrypting data first.
	 *
	 * @param string $userId         The Nextcloud user
	 * @param bool   $hasKeyMaterial Whether the body carries both keys
	 *
	 * @return JSONResponse|null
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-suite-creation-on-first-login
	 */
	private function enrolRefusal(string $userId, bool $hasKeyMaterial): ?JSONResponse {
		$reason = match (true) {
			$hasKeyMaterial === false => 'missingKeys',
			$this->twoFactor->blocks(userId: $userId) === true => 'twoFactor',
			$this->migrationService->isWriteLocked(ownerType: 'user', ownerId: $userId) === true => 'writeLocked',
			default => null,
		};

		if ($reason === null) {
			return null;
		}

		[$status, $body] = self::ENROL_REFUSALS[$reason];
		return new JSONResponse(data: $body, statusCode: $status);
	}//end enrolRefusal()

	/**
	 * The answer to a suite the service refused to create. A duplicate suite is a
	 * 409, tested before the RuntimeException it extends: answered as 503 "service
	 * unavailable" it would read as a server fault the client should retry, and it
	 * is neither. Malformed key material (e.g. a non-PEM publicKey) is a client
	 * error, so a 400. Anything else is a 503.
	 *
	 * @param InvalidArgumentException|RuntimeException $error The refusal
	 *
	 * @return JSONResponse
	 */
	private function enrolFailure(InvalidArgumentException|RuntimeException $error): JSONResponse {
		if ($error instanceof ConflictException) {
			return new JSONResponse(
				data: ['error' => 'suite_already_exists', 'message' => $error->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		}

		if ($error instanceof InvalidArgumentException) {
			return new MessageResponse(error: $error, status: Http::STATUS_BAD_REQUEST);
		}

		return new MessageResponse(error: $error, status: Http::STATUS_SERVICE_UNAVAILABLE);
	}//end enrolFailure()

	#[NoAdminRequired]
	#[VaultKeyProofRequired(
		binds: ['encryptedPrivateKey'],
		subject: 'routeParam:id',
		purpose: VaultKeyProofServiceInterface::PURPOSE_UPDATE_PRIVATE_KEY
	)]
	/**
	 * Update the encrypted private key (routine password change).
	 *
	 * @param string $id The suite ID
	 * @param string $encryptedPrivateKey The new encrypted private key
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-master-password-change-routine
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-master-password-change-routine
	 */
	public function updatePrivateKey(string $id, string $encryptedPrivateKey): JSONResponse {
		try {
			$suite = $this->suiteService->getSuite($id);
			$this->validateOwnership(suite: $suite);

			// Only an active suite, and never one that is either end of an open
			// migration (keepiq#869). During compromise recovery whoever holds the
			// leaked old password can sign this proof with the old key; a re-wrap
			// of the old envelope under a password only they know would strand
			// every record the owner has not migrated yet. On a revoked suite a
			// re-wrap followed by a reinstate hands the suite back under that
			// password. The routine password change runs on the active suite
			// outside any migration, so it is untouched by both checks.
			if ($suite->getStatus() !== 'active') {
				return new JSONResponse(
					data: [
						'error' => 'suite_not_active',
						'message' => 'Only an active suite can have its private key re-wrapped.',
					],
					statusCode: Http::STATUS_CONFLICT
				);
			}

			$this->migrationService->assertNoMigrationInProgress(suiteId: $id);

			$suite->setPrivateKey($encryptedPrivateKey);
			// A routine master-password change re-wraps the private key under a
			// new AES key, so every stored passkey unlock envelope now wraps a
			// dead key. Advance the epoch and mark those envelopes stale
			// (passkey-vault-login §D4).
			$suite->setUnlockKeyEpoch($suite->getUnlockKeyEpoch() + 1);
			$this->suiteService->updateSuite($suite);
			$this->passkeyService?->markStaleOnPasswordChange($suite->getOwnerId());

			return new JSONResponse(data: $suite->jsonSerialize());
		} catch (SuiteMigrationInProgressException $e) {
			return new JSONResponse(
				data: ['error' => 'migration_in_progress', 'message' => $e->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		} catch (Exception $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_FORBIDDEN);
		}//end try
	}//end updatePrivateKey()

	/**
	 * Revoke an EncryptionSuite.
	 *
	 * Guarded by a vault-key proof: revocation is irreversible for the owner
	 * (reinstate is admin-only), hard-deletes ShareTargets, promotes delegations
	 * and blocks every secret read — the #395 session-only lockout shape. Requiring
	 * a proof signed with the suite's own private key means a stolen session, leaked
	 * app password or XSS in an unlocked tab cannot revoke the vault; only the owner,
	 * with their master password, can. An owner who has LOST that password revokes
	 * via the (separate, admin-only) recovery path, never this one.
	 *
	 * Revocation also deletes the owner's emergency-access recovery envelopes
	 * outright (the revocation listener runs clearForGrantorRevocation), so while a
	 * usable (non-invalidated) emergency contact exists it is refused unless the
	 * caller passes $acceptEmergencyLoss; the refusal surfaces the COUNT of usable
	 * contacts (never their identities) so the choice is made knowingly. An
	 * emergency accessor must retrieve the secrets first, while the suite is still
	 * active.
	 *
	 * @param string $id The suite ID
	 * @param string $reason The revocation reason
	 * @param bool $acceptEmergencyLoss Proceed even though emergency access will be deleted
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $acceptEmergencyLoss is a
	 *   knowing-consent flag carried in the POST body and bound by name by the
	 *   Nextcloud router, not a mode switch the caller toggles between two
	 *   behaviours: it only lifts the safeguard refusal. Splitting the method
	 *   would split the route and change the HTTP contract.
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 * @spec openspec/specs/vault-key-proof/spec.md#requirement-irreversible-operations-require-a-verified-key-proof
	 * @spec openspec/changes/migrate-emergency-access-on-rotation/specs/emergency-access/spec.md#requirement-envelope-invalidation-on-key-change
	 */
	#[NoAdminRequired]
	#[VaultKeyProofRequired(
		binds: ['reason', 'acceptEmergencyLoss'],
		subject: 'routeParam:id',
		purpose: VaultKeyProofServiceInterface::PURPOSE_REVOKE_SUITE
	)]
	public function revoke(string $id, string $reason, bool $acceptEmergencyLoss = false): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			return $this->revokeOwnedSuite(id: $id, reason: $reason, acceptEmergencyLoss: $acceptEmergencyLoss, userId: $user->getUID());
		} catch (SuiteMigrationInProgressException $e) {
			return new JSONResponse(
				data: ['error' => 'migration_in_progress', 'message' => $e->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		} catch (RuntimeException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_FORBIDDEN);
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_BAD_REQUEST);
		}//end try
	}//end revoke()

	/**
	 * Revoke a suite after the ownership, migration and emergency-access
	 * safeguards; the caller maps the exceptions they throw.
	 *
	 * @param string $id                  The suite ID
	 * @param string $reason              The revocation reason
	 * @param bool   $acceptEmergencyLoss Proceed even though emergency access will be deleted
	 * @param string $userId              The revoking user
	 *
	 * @return JSONResponse
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) Carries the caller's knowing
	 *   consent from revoke(); it only lifts the safeguard refusal.
	 *
	 * @spec openspec/specs/vault-key-proof/spec.md#requirement-irreversible-operations-require-a-verified-key-proof
	 */
	private function revokeOwnedSuite(string $id, string $reason, bool $acceptEmergencyLoss, string $userId): JSONResponse {
		// AUTHORISATION, not authentication. The `$user === null` check
		// above only asks whether ANYONE is logged in; it does not ask
		// whether THIS user owns THIS suite. `revokeSuite()` records
		// `$revokedBy` as the audit actor and never compares it to the
		// suite's owner, so without the line below any authenticated user
		// could revoke any other user's suite by id — and revocation is
		// destructive: EncryptionSuiteRevokedListener hard-deletes every
		// ShareTarget where the owner is the recipient and promotes their
		// delegations to permanent. `show()` and `updatePrivateKey()`
		// already call this same helper; revoke() did not.
		$this->validateOwnership(suite: $this->suiteService->getSuite($id));

		// Not while the suite is part of an in-progress migration: revoking
		// either end strands it (keepiq#803).
		$this->migrationService->assertNoMigrationInProgress(suiteId: $id);

		// Refuse to silently destroy a still-usable break-glass path. The
		// envelope clear runs asynchronously in EmergencyAccessSuiteRevocation-
		// Listener, downstream of the event revokeSuite dispatches, so the
		// safeguard must gate HERE, before that call. Only the count crosses
		// the wire — the contacts' identities stay grantor-private.
		if ($acceptEmergencyLoss === false) {
			$usableContacts = $this->emergencyService->countUsableForGrantorSuite($id);
			if ($usableContacts > 0) {
				return new JSONResponse(
					data: [
						'error' => 'emergency_access_present',
						'usableEmergencyContacts' => $usableContacts,
						'message' => 'Revoking this suite permanently deletes its emergency access. '
							. 'Any emergency accessor must retrieve the secrets first, while the suite is still active. '
							. 'Confirm to proceed.',
					],
					statusCode: Http::STATUS_CONFLICT
				);
			}
		}

		$suite = $this->suiteService->revokeSuite(id: $id, revocation: new SuiteRevocation(reason: $reason, revokedBy: $userId));
		return new JSONResponse(data: $suite->jsonSerialize());
	}//end revokeOwnedSuite()

	/**
	 * Reinstate a revoked EncryptionSuite (admin only).
	 *
	 * Reinstating re-opens every secret under the key, so it carries the same
	 * Nextcloud sudo as force-revoke: sudo used to guard only the safe direction
	 * (keepiq#865). A suite revoked as compromised, or whose owner already has
	 * another active suite, is refused with 409 (see reinstateSuite()).
	 *
	 * @param string $id The suite ID
	 *
	 * @AuthorizedAdminSetting(PeopleAdminSettings::class)
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-suite-revoked-as-compromised-cannot-be-reinstated
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	#[PasswordConfirmationRequired]
	public function reinstate(string $id): JSONResponse {
		$userId = $this->userSession->getUser()->getUID();

		try {
			$suite = $this->suiteService->reinstateSuite(id: $id, reinstatedBy: $userId);
			return new JSONResponse(data: $suite->jsonSerialize());
		} catch (ReinstateRefusedException $e) {
			return new JSONResponse(
				data: ['error' => $e->getError(), 'message' => $e->getMessage()],
				statusCode: Http::STATUS_CONFLICT
			);
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_BAD_REQUEST);
		}
	}//end reinstate()

	/**
	 * Force-revoke any EncryptionSuite by id (administrator only).
	 *
	 * The administrator counterpart to the owner's proof-gated revoke(): the
	 * vault is zero-knowledge, so an administrator holds no vault key to sign the
	 * revoke challenge (ADR-003/ADR-005). Authorisation is the admin guard plus
	 * Nextcloud sudo (re-confirm the administrator's OWN password), NOT a
	 * vault-key proof; this is the only revocation path for a locked-out owner, a
	 * de-authorised departure, a compromise, or an application-owned suite with no
	 * human owner. It deliberately does NOT call validateOwnership() — cross-owner
	 * revocation is the whole point, and the AuthorizedAdminSetting guard (which
	 * reinstate() also relies on) is the authorization, so no-admin-idor must read
	 * this as an admin-guarded method, not an unguarded NoAdminRequired one.
	 *
	 * The usable-emergency-contact count is read BEFORE revokeSuite() because the
	 * revoke event cascade clears those envelopes; it is threaded into the audit
	 * metadata and surfaced as an informational warning, never as a gate (unlike
	 * the owner path's acceptEmergencyLoss). Only the count crosses the wire — the
	 * contacts' identities stay grantor-private.
	 *
	 * The administrator also types the suite id, echoed as `confirmSuiteId`, and
	 * the request is refused with 400 before anything else when it is missing or
	 * differs (keepiq#871). Unlike sudo mode, this holds on every user backend:
	 * Nextcloud skips #[PasswordConfirmationRequired] for SSO logins and accepts
	 * a confirmation from the last 30 minutes.
	 *
	 * @param string $id The suite ID
	 * @param string $reason The required, free-form revocation reason
	 * @param bool $markCompromised Treat the suite's secrets as compromised (default false)
	 * @param string $confirmSuiteId The suite id the administrator typed to confirm;
	 *                               must equal $id (keepiq#871)
	 *
	 * @AuthorizedAdminSetting(PeopleAdminSettings::class)
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 403 409 500
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $markCompromised is the
	 *   administrator's explicit, transient compromise decision carried in the
	 *   POST body and bound by name by the router (ADR-005), not a mode switch:
	 *   it only drives the compromise cascade branch on the revoke event.
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	#[PasswordConfirmationRequired]
	public function forceRevoke(
		string $id,
		string $reason,
		bool $markCompromised = false,
		string $confirmSuiteId = '',
	): JSONResponse {
		$admin = $this->userSession->getUser();
		if ($admin === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$adminUid = $admin->getUID();

		// The typed suite id is the backend-independent confirmation: sudo mode
		// is skipped on SSO backends (keepiq#871). Checked before anything else.
		if ($confirmSuiteId === '' || hash_equals(known_string: $id, user_string: $confirmSuiteId) === false) {
			$this->suiteService->recordRevokeRefused(suiteId: $id, actorId: $adminUid, reasonCode: 'confirmation_mismatch', markCompromised: $markCompromised);
			return new JSONResponse(
				data: [
					'error'   => 'confirmation_mismatch',
					'message' => 'Type the suite id to confirm the force-revoke',
				],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		if (trim($reason) === '') {
			$this->suiteService->recordRevokeRefused(suiteId: $id, actorId: $adminUid, reasonCode: 'empty_reason', markCompromised: $markCompromised);
			return new JSONResponse(
				data: ['message' => 'A non-empty reason is required'],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		return $this->revokeResponse(
			revocation: ['suiteId' => $id, 'reason' => $reason, 'markCompromised' => $markCompromised, 'adminUid' => $adminUid]
		);
	}//end forceRevoke()

	/**
	 * Run a confirmed force-revoke and answer it, recording every refusal.
	 *
	 * @param array{suiteId: string, reason: string, markCompromised: bool, adminUid: string} $revocation The suite ID, the non-empty
	 *        revocation reason, whether to treat the suite's secrets as compromised, and the administrator's user id
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-administrator-force-revocation
	 */
	private function revokeResponse(array $revocation): JSONResponse {
		try {
			return $this->revoked(revocation: $revocation);
		} catch (SuiteMigrationInProgressException | RuntimeException | InvalidArgumentException $e) {
			return $this->refusedRevoke(revocation: $revocation, error: $e);
		}
	}//end revokeResponse()

	/**
	 * Run the force-revoke the administrator confirmed.
	 *
	 * @param array{suiteId: string, reason: string, markCompromised: bool, adminUid: string} $revocation The confirmed revocation
	 *
	 * @return JSONResponse
	 *
	 * @throws SuiteMigrationInProgressException When a migration is in progress
	 * @throws RuntimeException When the revocation is refused
	 * @throws InvalidArgumentException When the revocation is invalid
	 */
	private function revoked(array $revocation): JSONResponse {
		$ids = ['suiteId' => $revocation['suiteId'], 'reason' => $revocation['reason'], 'adminUid' => $revocation['adminUid']];
		if ($revocation['markCompromised'] === false) {
			return new JSONResponse(data: $this->adminRevocation->revoke(...$ids));
		}

		return $this->compromiseResponse(data: $this->adminRevocation->revokeAsCompromise(...$ids));
	}//end revoked()

	/**
	 * Record a refused force-revoke and answer it.
	 *
	 * @param array{suiteId: string, reason: string, markCompromised: bool, adminUid: string} $revocation The refused revocation
	 * @param Throwable                                                                       $error      Why it was refused
	 *
	 * @return JSONResponse
	 */
	private function refusedRevoke(array $revocation, Throwable $error): JSONResponse {
		[$code, $response] = $this->revokeRefusal(error: $error);
		$this->suiteService->recordRevokeRefused(
			suiteId: $revocation['suiteId'],
			actorId: $revocation['adminUid'],
			reasonCode: $code,
			markCompromised: $revocation['markCompromised']
		);
		return $response;
	}//end refusedRevoke()

	/**
	 * The reason code and the response for a refused force-revoke.
	 *
	 * @param Throwable $error Why the revocation was refused
	 *
	 * @return array{0: string, 1: JSONResponse}
	 */
	private function revokeRefusal(Throwable $error): array {
		if ($error instanceof SuiteMigrationInProgressException) {
			$body = ['error' => 'migration_in_progress', 'message' => $error->getMessage()];
			return ['migration_in_progress', new JSONResponse(data: $body, statusCode: Http::STATUS_CONFLICT)];
		}

		if ($error instanceof RuntimeException) {
			return ['forbidden', new MessageResponse(error: $error, status: Http::STATUS_FORBIDDEN)];
		}

		return ['invalid_argument', new MessageResponse(error: $error, status: Http::STATUS_BAD_REQUEST)];
	}//end revokeRefusal()

	/**
	 * The response to a compromise force-revoke.
	 *
	 * A failed migration end is a 500, not a refusal: the named suite is
	 * revoked and its containment ran (see `cascade`), only ending its
	 * migration failed (keepiq#1189).
	 *
	 * @param array<string,mixed> $data The body from AdminSuiteRevocationService::revokeAsCompromise()
	 *
	 * @return JSONResponse
	 */
	private function compromiseResponse(array $data): JSONResponse {
		if (($data['error'] ?? null) === AdminSuiteRevocationServiceInterface::MIGRATION_END_FAILED) {
			return new JSONResponse(data: $data, statusCode: Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse(data: $data);
	}//end compromiseResponse()

	#[NoAdminRequired]
	#[VaultKeyProofRequired(
		binds: ['publicKey', 'encryptedPrivateKey'],
		subject: 'active',
		purpose: VaultKeyProofServiceInterface::PURPOSE_COMPROMISE_RECOVERY
	)]
	/**
	 * Initiate compromise recovery: create new suite and migration record.
	 *
	 * @param string $publicKey The PEM-encoded public key
	 * @param string $encryptedPrivateKey The encrypted private key
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 201 409 500
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-2
	 * @spec openspec/changes/implement-link-sharing/tasks.md#5.2
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-master-password-change-compromise-recovery
	 *
	 * @no-admin-idor-exempt Reads no object by a caller-chosen id: recovery acts on the session user's own
	 *   suite only, and #[VaultKeyProofRequired] binds the request to that user's vault key.
	 */
	public function compromiseRecovery(
		string $publicKey,
		string $encryptedPrivateKey,
	): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$userId = $user->getUID();
		if ($this->migrationService->isWriteLocked(ownerType: 'user', ownerId: $userId) === true) {
			return $this->rotationInProgress();
		}

		return $this->startCompromiseRecovery(
			recovery: ['userId' => $userId, 'publicKey' => $publicKey, 'encryptedPrivateKey' => $encryptedPrivateKey]
		);
	}//end compromiseRecovery()

	/**
	 * The refusal for a rotation started while another is still running.
	 *
	 * @return JSONResponse
	 */
	private function rotationInProgress(): JSONResponse {
		// Refuse a second rotation while one is still running. `create()` has
		// always had this guard; this method did not, and the gap is how a vault
		// ends up with secrets stranded on a suite that is neither endpoint of
		// the current migration: rotation 1 leaves A→B in progress, rotation 2
		// starts B→C, and whatever was still on A is now unreachable by any
		// resume, because resuming only ever walks the migration's own suite
		// pair. Those secrets cannot be recovered without the master password
		// of a generation the UI no longer asks for.
		return new JSONResponse(
			data: [
				'error' => 'migration_in_progress',
				'message' => 'A key rotation is already in progress. Resume or abort that migration '
					. 'before starting another — starting a second rotation now would leave the '
					. 'secrets it has not reached yet unrecoverable.',
			],
			statusCode: Http::STATUS_CONFLICT
		);
	}//end rotationInProgress()

	/**
	 * Create the successor suite and the migration for a compromise recovery.
	 *
	 * @param array{userId: string, publicKey: string, encryptedPrivateKey: string} $recovery The caller, the PEM-encoded public key and
	 *        the encrypted private key
	 *
	 * @return JSONResponse
	 */
	private function startCompromiseRecovery(array $recovery): JSONResponse {
		try {
			return $this->successorRecovery(recovery: $recovery);
		} catch (RuntimeException $e) {
			return $this->recoveryFailure(error: $e);
		} catch (Exception $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_INTERNAL_SERVER_ERROR);
		}//end try
	}//end startCompromiseRecovery()

	/**
	 * Create the successor suite and the migration, and answer with both.
	 *
	 * @param array{userId: string, publicKey: string, encryptedPrivateKey: string} $recovery The caller, the PEM-encoded public key and
	 *        the encrypted private key
	 *
	 * @return JSONResponse
	 */
	private function successorRecovery(array $recovery): JSONResponse {
		$oldSuite = $this->suiteService->getActiveSuite(ownerType: 'user', ownerId: $recovery['userId']);

		// The old suite stays ACTIVE for the duration of the migration.
		// Marking it compromised here — as this method used to — made every
		// subsequent read of every secret throw SuiteBlockedException, which
		// locked the user out of the whole vault at exactly the moment they
		// needed to open it and change every password, and left the browser
		// unable to read the ciphertext it has to migrate. The terminal work
		// (markCompromised, link-share revocation, passkey deletion) now runs
		// in MigrationService::completeMigration once every store is migrated.
		//
		// createSuite() signs the certificate BEFORE inserting the suite row,
		// and signPublicKey() asserts the issued certificate carries the
		// submitted public key. So a certificate that does not carry the
		// browser's key aborts here with nothing written: no new suite, no
		// migration, and the old suite still active.
		$newSuite = $this->suiteService->createSuccessorSuite(
			ownerType: 'user', ownerId: $recovery['userId'], publicKeyPem: $recovery['publicKey'], encryptedPrivateKey: $recovery['encryptedPrivateKey']
		);

		// Creating the migration IS the write lock: isWriteLocked() derives
		// from an in-progress migration. It also dispatches
		// SuiteMigrationStartedEvent, which locks pending SecretRequests via
		// SuiteMigrationStartedListener.
		$migration = $this->migrationService->initiateCompromiseRecovery(oldSuiteId: $oldSuite->getId(), newSuiteId: $newSuite->getId());

		return new JSONResponse(
			data: [
				'newSuite' => $newSuite->jsonSerialize(),
				'migration' => $migration->jsonSerialize(),
				'oldEncryptedPrivateKey' => $oldSuite->getPrivateKey(),
			],
			statusCode: Http::STATUS_CREATED
		);
	}//end successorRecovery()

	/**
	 * The response for a RuntimeException while starting a compromise recovery.
	 *
	 * @param RuntimeException $error The failure
	 *
	 * @return JSONResponse
	 */
	private function recoveryFailure(RuntimeException $error): JSONResponse {
		// Certificate precondition failure. Distinct from a generic fault
		// because the vault is provably untouched — nothing was written, so
		// the client can safely retry — and because proceeding would have
		// sealed every migrated record to a key nobody holds.
		if (str_contains($error->getMessage(), 'does not carry the submitted public key') === true) {
			return new JSONResponse(
				data: [
					'error' => 'certificate_key_mismatch',
					'message' => 'The issued certificate does not carry your public key. '
						. 'Key rotation was aborted and your vault is unchanged.',
				],
				statusCode: Http::STATUS_CONFLICT
			);
		}

		return new MessageResponse(error: $error, status: Http::STATUS_INTERNAL_SERVER_ERROR);
	}//end recoveryFailure()

	/**
	 * Issue a vault-key-proof challenge for one of the guarded operations.
	 *
	 * Returns a stateless, expiring nonce the client signs with its suite
	 * private key to authorise a destructive operation. Requires only a session
	 * and that the caller own the named suite; it is NOT itself guarded, since a
	 * challenge grants nothing on its own.
	 *
	 * @param string $id The caller's suite the proof will be made with
	 * @param string|null $purpose The operation the challenge authorises
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/vault-key-proof/spec.md#requirement-challenges-are-stateless-and-expiring
	 */
	#[NoAdminRequired]
	public function proofChallenge(string $id, ?string $purpose = null): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		if ($purpose === null || in_array($purpose, VaultKeyProofServiceInterface::ALLOWED_PURPOSES, true) === false) {
			return new JSONResponse(
				data: ['message' => 'Unknown or missing proof purpose'],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		try {
			$suite = $this->suiteService->getSuite($id);
			$this->validateOwnership(suite: $suite);
		} catch (Exception $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(
			data: $this->proofService->issueChallenge(userId: $user->getUID(), purpose: $purpose)
		);
	}//end proofChallenge()

	/**
	 * Validate that the current user owns the suite.
	 *
	 * These are user self-service endpoints (show/updatePrivateKey/revoke): the
	 * only suite a session may act on here is its own. The previous form guarded
	 * `ownerType === 'user' && ownerId !== $userId`, which silently PASSED for
	 * every non-user suite — an APPLICATION suite has `ownerType === 'application'`,
	 * so the `=== 'user'` clause is false and the whole condition is false. Any
	 * authenticated non-admin could therefore revoke an application's suite by id
	 * and lock that application out of its own vault (a revoked suite blocks every
	 * read). CertificateLifecycleService::reissueSuite already expresses the same
	 * intent the correct way round (`ownsIt = ownerType==='user' && ownerId===uid`);
	 * this brings the check into line. Application suites are managed through the
	 * admin application-lifecycle endpoints, never here.
	 *
	 * @param mixed $suite The encryption suite entity
	 *
	 * @return void
	 */
	private function validateOwnership($suite): void {
		$userId = $this->userSession->getUser()->getUID();
		if ($suite->getOwnerType() !== 'user' || $suite->getOwnerId() !== $userId) {
			throw new RuntimeException('Access denied: suite belongs to another owner');
		}
	}//end validateOwnership()
}//end class
