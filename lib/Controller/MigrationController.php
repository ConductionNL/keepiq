<?php

/**
 * Keepiq Migration Controller
 *
 * Controller for suite migration tracking.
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
use OCA\Keepiq\Db\SuiteMigration;
use OCA\Keepiq\Exception\FieldsNotReencryptedException;
use OCA\Keepiq\Exception\ForbiddenException;
use OCA\Keepiq\Exception\MigrationAbortRefusedException;
use OCA\Keepiq\Exception\MigrationIncompleteException;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\EmergencyEnvelopeInvalidationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\EncryptionSuiteServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MigrationServiceInterface;
use OCA\Keepiq\Kernel\Contracts\MigrationWorkServiceInterface;
use OCA\Keepiq\Kernel\Contracts\VaultKeyProofServiceInterface;
use OCA\Keepiq\Service\EnvelopeCarry;
use OCA\Keepiq\Service\MigrationRecordRef;
use OCA\Keepiq\Service\ResealedFields;
use OCA\Keepiq\Support\MessageResponse;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Controller for suite migration tracking.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The migration-work endpoints
 *   share one guard shell and one exception-to-status mapping, so the controller
 *   references the migration entity, the guard exceptions and the work services.
 *   Splitting the stores across controllers would duplicate the ownership guard
 *   once per store.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) Same cause: one controller
 *   deliberately holds every per-record migration-work endpoint (secrets,
 *   versions, attachment grants, emergency contacts) plus status/complete/abort,
 *   because they all authorise through the same private requireOwnMigration
 *   guard. The aggregate complexity is the sum of small, uniform endpoints, not a
 *   single tangled method; dispersing them to satisfy the threshold would copy
 *   the guard into each new controller — the very IDOR risk the shared shell
 *   exists to prevent.
 */
class MigrationController extends OCSController {
	/**
	 * The request parameters a re-envelope proof commits to, in signing order
	 * (reEnvelopeEmergencyContact). A constant so the attribute fits one line.
	 *
	 * @var string[]
	 */
	private const ENVELOPE_BINDS = ['id', 'contactId', 'recoveryEnvelope', 'granteeSuiteId'];

	/**
	 * Constructor for MigrationController.
	 *
	 * @param IRequest $request The request object
	 * @param MigrationServiceInterface $migrationService The migration service
	 * @param MigrationWorkServiceInterface $workService The per-record migration work service
	 * @param EncryptionSuiteServiceInterface $suiteService The suite service (ownership check)
	 * @param EmergencyEnvelopeInvalidationServiceInterface $envelopeService The emergency-envelope re-point service
	 * @param IUserSession $userSession The user session
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private MigrationServiceInterface $migrationService,
		private MigrationWorkServiceInterface $workService,
		private EncryptionSuiteServiceInterface $suiteService,
		private EmergencyEnvelopeInvalidationServiceInterface $envelopeService,
		private IUserSession $userSession,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Get in-progress migration status for the current user.
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-4
	 */
	#[NoAdminRequired]
	public function getStatus(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$userId = $user->getUID();

		try {
			$migration = $this->migrationService->getInProgressMigration(ownerType: 'user', ownerId: $userId);
			return new JSONResponse(data: $migration->jsonSerialize());
		} catch (DoesNotExistException) {
			return new JSONResponse(data: ['status' => 'none']);
		}
	}//end getStatus()

	#[NoAdminRequired]
	#[VaultKeyProofRequired(
		binds: ['id', 'hasErrors', 'acceptUnrecoverable'],
		subject: 'migrationOldSuite',
		purpose: VaultKeyProofServiceInterface::PURPOSE_COMPLETE_MIGRATION
	)]
	/**
	 * Complete a migration.
	 *
	 * @param string $id The migration ID
	 * @param bool $hasErrors Whether the migration had errors
	 * @param int|null $acceptUnrecoverable Acknowledged count of secrets that will lose access
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) $hasErrors is outcome DATA carried
	 *   in the POST body and bound by name by the Nextcloud router, not a mode switch
	 *   the caller picks: it only selects which terminal status string is recorded.
	 *   Splitting the method would split the route and change the HTTP contract.
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-4
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-migration-always-has-a-way-to-terminate
	 */
	public function complete(string $id, bool $hasErrors = false, ?int $acceptUnrecoverable = null): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			// Enforce ownership: verify the migration's old suite belongs to the
			// current user before allowing them to mark it complete.
			$this->requireOwnMigration(migrationId: $id, userId: $user->getUID());

			$result = $this->migrationService->completeMigration(
				migrationId: $id,
				hasErrors: $hasErrors,
				acceptUnrecoverable: $acceptUnrecoverable
			);
			return new JSONResponse(data: $result);
		} catch (Exception $e) {
			return $this->completionFailure(error: $e);
		}//end try
	}//end complete()

	/**
	 * The response a refused or failed completion answers with.
	 *
	 * @param Exception $error What the completion threw
	 *
	 * @return JSONResponse
	 */
	private function completionFailure(Exception $error): JSONResponse {
		if ($error instanceof ForbiddenException) {
			return new JSONResponse(data: ['message' => $error->getMessage()], statusCode: Http::STATUS_FORBIDDEN);
		}

		if ($error instanceof MigrationIncompleteException) {
			return $this->incompleteResponse(error: $error);
		}

		if ($error instanceof NotFoundException) {
			// Was falling through to the generic arm and returning 400, while
			// getWork and all three re-encryption endpoints return 404 for the
			// same condition. A client could not tell "no such migration" from
			// "malformed request" on the one endpoint where it matters most.
			return new MessageResponse(error: $error, status: Http::STATUS_NOT_FOUND);
		}

		return new MessageResponse(error: $error, status: Http::STATUS_BAD_REQUEST);
	}//end completionFailure()

	/**
	 * The 409 answer for a migration that is intact, still in progress and resumable.
	 *
	 * Distinct from a generic fault: the client must not treat this as "rotation finished".
	 * `requiredAcknowledgement` is the authoritative number of unrecoverable records. The
	 * client echoes it back rather than counting its own failure list, which counts a
	 * different thing: one entry per failed record per pass, versus distinct records
	 * currently failed. Absent when the refusal is about rows nobody has attempted yet,
	 * which resuming fixes rather than acknowledging.
	 *
	 * @param MigrationIncompleteException $error The refusal
	 *
	 * @return JSONResponse
	 */
	private function incompleteResponse(MigrationIncompleteException $error): JSONResponse {
		$body = [
			'error' => 'migration_incomplete',
			'message' => $error->getMessage(),
		];

		$required = $error->getRequiredAcknowledgement();
		if ($required !== null) {
			$body['requiredAcknowledgement'] = $required;
		}

		return new JSONResponse(data: $body, statusCode: Http::STATUS_CONFLICT);
	}//end incompleteResponse()

	/**
	 * Abort a migration, returning the vault to the old suite.
	 *
	 * The endpoint the `compromiseRecovery` refusal already tells users to use.
	 * Non-destructive: it discards the unused successor and leaves the old suite
	 * active. Permitted only while no record has been committed to the new suite;
	 * once records have moved the server refuses and points at resuming.
	 *
	 * Guarded by a proof over the NEW suite's key (keepiq#859). Undoing a
	 * containment step must not be possible with the credential the step
	 * contains: a stolen session could otherwise poll the migration status and
	 * abort the owner's recovery every time it started, and a leaked old
	 * password must not be enough either. Only whoever holds the key the
	 * rotation is moving to can call it off.
	 *
	 * @param string $id The migration ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-migration-can-be-aborted-before-any-record-moves
	 */
	#[NoAdminRequired]
	#[VaultKeyProofRequired(binds: ['id'], subject: 'migrationNewSuite', purpose: VaultKeyProofServiceInterface::PURPOSE_ABORT_MIGRATION)]
	public function abort(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->requireOwnMigration(migrationId: $id, userId: $user->getUID());

			$result = $this->migrationService->abortMigration(migrationId: $id, actorId: $user->getUID());
			return new JSONResponse(data: $result);
		} catch (Exception $e) {
			return $this->abortFailure(error: $e);
		}//end try
	}//end abort()

	/**
	 * The response a refused or failed abort answers with.
	 *
	 * @param Exception $error What the abort threw
	 *
	 * @return JSONResponse
	 */
	private function abortFailure(Exception $error): JSONResponse {
		if ($error instanceof MigrationAbortRefusedException) {
			return $this->abortRefused(error: $error);
		}

		$status = match (true) {
			$error instanceof ForbiddenException => Http::STATUS_FORBIDDEN,
			$error instanceof NotFoundException => Http::STATUS_NOT_FOUND,
			default => Http::STATUS_BAD_REQUEST,
		};

		return new JSONResponse(data: ['message' => $error->getMessage()], statusCode: $status);
	}//end abortFailure()

	/**
	 * The response a refused abort answers with.
	 *
	 * The migration is intact and resumable: a record has already moved, so
	 * abort would lose data. Distinct from a generic fault so the client offers
	 * "resume", not "try abort again".
	 *
	 * @param MigrationAbortRefusedException $error The refusal
	 *
	 * @return JSONResponse
	 */
	private function abortRefused(MigrationAbortRefusedException $error): JSONResponse {
		return new JSONResponse(
			data: [
				'error' => 'migration_abort_refused',
				'message' => $error->getMessage(),
				'committed' => $error->getCommitted(),
			],
			statusCode: Http::STATUS_CONFLICT
		);
	}//end abortRefused()

	/**
	 * List the records still bound to the migration's old suite.
	 *
	 * This is the migration's work list and its progress denominator, derived
	 * by query from the rows themselves rather than from a client-reported
	 * count — so a resumed migration asks again and gets exactly what is left.
	 * Read-only: the version rows beyond the re-encryption window are reported
	 * as a count here and dropped when the migration terminates.
	 *
	 * @param string $id The migration ID
	 * @param int $limit Page size per store
	 * @param int $offset Page offset per store
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 403 404
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	#[NoAdminRequired]
	public function getWork(string $id, int $limit = 25, int $offset = 0): JSONResponse {
		$owned = $this->requireGuardedMigration(id: $id);
		if ($owned instanceof JSONResponse) {
			return $owned;
		}

		try {
			return new JSONResponse(
				data: $this->workService->listWork(
					migration: $owned->migration,
					ownerId: $owned->userId,
					limit: $limit,
					offset: $offset
				)
			);
		} catch (NotFoundException | ForbiddenException $e) {
			return $this->refusal(exception: $e);
		}
	}//end getWork()

	/**
	 * Commit one re-encrypted secret, or record its failure.
	 *
	 * The browser sends the outcome for exactly one record: ciphertext it has
	 * already decrypted back and byte-compared under the new private key, or
	 * an `error` describing why that verification failed. A failure is recorded
	 * and the run continues; the original ciphertext is left untouched.
	 *
	 * @param string $id The migration ID
	 * @param string $secretId The secret ID
	 * @param string|null $key The re-encrypted key ciphertext
	 * @param string|null $login The re-encrypted login ciphertext
	 * @param string|null $additionalFields The re-encrypted additional-fields ciphertext
	 * @param string|null $error A per-record failure to record instead
	 * @param string|null $totp The re-encrypted TOTP ciphertext
	 * @param string|null $passkeys The re-encrypted passkeys ciphertext
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	#[NoAdminRequired]
	public function reEncryptSecret(
		string $id,
		string $secretId,
		?string $key = null,
		?string $login = null,
		?string $additionalFields = null,
		?string $error = null,
		?string $totp = null,
		?string $passkeys = null,
	): JSONResponse {
		$owned = $this->requireGuardedMigration(id: $id);
		if ($owned instanceof JSONResponse) {
			return $owned;
		}

		$fields = new ReEncryptedFields(
			key: $key,
			login: $login,
			additionalFields: $additionalFields,
			totp: $totp,
			passkeys: $passkeys
		);

		$outcome = new RecordOutcome(owned: $owned, store: 'secrets', recordId: $secretId, error: $error);

		return $this->commitRecord(
			outcome: $outcome,
			commit: fn (): array => $this->committedSecret(outcome: $outcome, fields: $fields)
		);
	}//end reEncryptSecret()

	/**
	 * Commit one re-encrypted secret version, or record its failure.
	 *
	 * @param string $id The migration ID
	 * @param string $versionId The version ID
	 * @param string|null $key The re-encrypted key ciphertext
	 * @param string|null $login The re-encrypted login ciphertext
	 * @param string|null $additionalFields The re-encrypted additional-fields ciphertext
	 * @param string|null $error A per-record failure to record instead
	 * @param string|null $totp The re-encrypted TOTP ciphertext
	 * @param string|null $passkeys The re-encrypted passkeys ciphertext
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	#[NoAdminRequired]
	public function reEncryptVersion(
		string $id,
		string $versionId,
		?string $key = null,
		?string $login = null,
		?string $additionalFields = null,
		?string $error = null,
		?string $totp = null,
		?string $passkeys = null,
	): JSONResponse {
		$owned = $this->requireGuardedMigration(id: $id);
		if ($owned instanceof JSONResponse) {
			return $owned;
		}

		$fields = new ReEncryptedFields(
			key: $key,
			login: $login,
			additionalFields: $additionalFields,
			totp: $totp,
			passkeys: $passkeys
		);

		$outcome = new RecordOutcome(owned: $owned, store: 'versions', recordId: $versionId, error: $error);

		return $this->commitRecord(
			outcome: $outcome,
			commit: fn (): array => $this->committedVersion(outcome: $outcome, fields: $fields)
		);
	}//end reEncryptVersion()

	/**
	 * Commit one re-wrapped attachment grant, or record its failure.
	 *
	 * @param string $id The migration ID
	 * @param string $grantId The attachment grant ID
	 * @param string|null $wrappedFileKey The file key re-wrapped under the new suite
	 * @param string|null $error A per-record failure to record instead
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	#[NoAdminRequired]
	public function reEncryptAttachmentGrant(
		string $id,
		string $grantId,
		?string $wrappedFileKey = null,
		?string $error = null,
	): JSONResponse {
		$owned = $this->requireGuardedMigration(id: $id);
		if ($owned instanceof JSONResponse) {
			return $owned;
		}

		$outcome = new RecordOutcome(owned: $owned, store: 'attachmentGrants', recordId: $grantId, error: $error);

		return $this->commitRecord(
			outcome: $outcome,
			commit: fn (): array => $this->committedGrant(outcome: $outcome, wrappedFileKey: $wrappedFileKey)
		);
	}//end reEncryptAttachmentGrant()

	/**
	 * Re-point one emergency-access recovery envelope onto the new suite.
	 *
	 * Emergency contacts are the one migrated store not produced by
	 * decrypt-then-re-encrypt: the browser builds a fresh envelope escrowing the
	 * NEW private key, sealed to the grantee's current certificate, and posts it
	 * here. Deliberately NOT routed through commitRecord: emergency contacts are
	 * outside the completion gate (design D2), so there is no per-record failure
	 * to account and a contact the browser could not carry is simply left on the
	 * old suite for the completion sweep to invalidate — never recorded as a
	 * migration failure that would block the gate.
	 *
	 * Guarded by a vault-key proof over the migration's NEW key (keepiq#801,
	 * #804 review): it overwrites a contact's envelope, so with a session alone
	 * it could destroy break-glass the same way an unguarded destroy() could.
	 * It is the new key, not the old one, because every migration is a
	 * compromise recovery and the old password may be the leaked one. The new
	 * key is held by the party who started the migration. That closes the case
	 * of a leaked password used against a rotation the owner started, but not a
	 * rotation the attacker started: starting one (compromiseRecovery) is proven
	 * with the ACTIVE key, so a holder of the session and the old password can
	 * start it with a key pair of their own and pass this proof too.
	 *
	 * @param string $id The migration ID
	 * @param string $contactId The emergency-contact ID
	 * @param string|null $recoveryEnvelope The fresh envelope escrowing the new private key
	 * @param string|null $granteeSuiteId The grantee suite the envelope was sealed to
	 *
	 * @NoAdminRequired
	 *
	 * @openapi-status 400 403 404 409
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/migrate-emergency-access-on-rotation/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	#[NoAdminRequired]
	#[VaultKeyProofRequired(
		purpose: VaultKeyProofServiceInterface::PURPOSE_EMERGENCY_RE_ENVELOPE,
		binds: self::ENVELOPE_BINDS,
		subject: 'migrationNewSuite'
	)]
	public function reEnvelopeEmergencyContact(
		string $id,
		string $contactId,
		?string $recoveryEnvelope = null,
		?string $granteeSuiteId = null,
	): JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		if ($recoveryEnvelope === null || $granteeSuiteId === null) {
			return new JSONResponse(
				data: ['message' => 'A recovery envelope and grantee suite are required'],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		try {
			return $this->reEnvelopedContact(
				userId: $userId,
				input: ['id' => $id, 'contactId' => $contactId, 'envelope' => $recoveryEnvelope, 'suite' => $granteeSuiteId]
			);
		} catch (NotFoundException | ForbiddenException $e) {
			return $this->refusal(exception: $e);
		} catch (InvalidArgumentException $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}//end try
	}//end reEnvelopeEmergencyContact()

	/**
	 * Re-point one emergency contact at the new suite and answer with it.
	 *
	 * Re-pointing only makes sense while the migration owns the write lock;
	 * once terminated the sweep has already run, so that answers 409.
	 *
	 * @param string $userId The acting user
	 * @param array<string,string> $input The migration id, contact id, envelope and grantee suite
	 *
	 * @return JSONResponse
	 *
	 * @throws NotFoundException When the migration or contact is missing
	 * @throws ForbiddenException When the migration is not the user's
	 * @throws InvalidArgumentException When the envelope is refused
	 */
	private function reEnvelopedContact(string $userId, array $input): JSONResponse {
		$migration = $this->requireOwnMigration(migrationId: $input['id'], userId: $userId);
		if ($migration->getStatus() !== 'in_progress') {
			return new JSONResponse(data: ['message' => 'Migration is no longer in progress'], statusCode: Http::STATUS_CONFLICT);
		}

		$contact = $this->envelopeService->reEnvelopeForRotation(carry: new EnvelopeCarry(
			ownerId: $userId, oldSuiteId: $migration->getOldSuiteId(), newSuiteId: $migration->getNewSuiteId(),
			contactId: $input['contactId'], recoveryEnvelope: $input['envelope'], sealedSuiteId: $input['suite']
		));

		return new JSONResponse(data: ['id' => $contact->getId(), 'grantorSuiteId' => $contact->getGrantorSuiteId(), 'state' => $contact->getState()]);
	}//end reEnvelopedContact()

	/**
	 * The acting user's id, or null when unauthenticated.
	 *
	 * @return string|null
	 */
	private function uid(): ?string {
		return $this->userSession->getUser()?->getUID();
	}//end uid()

	/**
	 * The migration behind a per-record endpoint, once the acting user is
	 * signed in and proven to own it.
	 *
	 * The ownership guard runs here, before anything is read or written, and
	 * deliberately NOT inside commitRecord: each endpoint calls this first and
	 * returns its refusal itself, so the authorization stays one visible call
	 * away from the endpoint it protects.
	 *
	 * @param string $id The migration ID
	 *
	 * @return OwnedMigration|JSONResponse The guarded migration, or the 401/403/404 refusal
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	private function requireGuardedMigration(string $id): OwnedMigration|JSONResponse {
		$userId = $this->uid();
		if ($userId === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$migration = $this->requireOwnMigration(migrationId: $id, userId: $userId);
		} catch (NotFoundException | ForbiddenException $e) {
			return $this->refusal(exception: $e);
		}

		return new OwnedMigration(migration: $migration, userId: $userId);
	}//end requireGuardedMigration()

	/**
	 * The 404 or 403 response for a missing or refused record.
	 *
	 * @param NotFoundException|ForbiddenException $exception The refusal
	 *
	 * @return JSONResponse
	 */
	private function refusal(NotFoundException|ForbiddenException $exception): JSONResponse {
		$status = Http::STATUS_FORBIDDEN;
		if ($exception instanceof NotFoundException) {
			$status = Http::STATUS_NOT_FOUND;
		}

		return new JSONResponse(data: ['message' => $exception->getMessage()], statusCode: $status);
	}//end refusal()

	/**
	 * Commit one re-encrypted secret and answer with its identifiers.
	 *
	 * @param RecordOutcome $outcome The record being committed
	 * @param ReEncryptedFields $fields The re-encrypted ciphertexts
	 *
	 * @return array<string,mixed>
	 *
	 * @throws ForbiddenException When the key ciphertext is missing
	 */
	private function committedSecret(RecordOutcome $outcome, ReEncryptedFields $fields): array {
		$this->requireKey(fields: $fields);

		$secret = $this->workService->commitResealedSecret(
			record: $this->recordRef(outcome: $outcome),
			fields: $this->resealed(fields: $fields)
		);

		return [
			'id' => $secret->getId(),
			'encryptionSuiteId' => $secret->getEncryptionSuiteId(),
			'possiblyCompromisedAt' => $secret->getPossiblyCompromisedAt()?->format('c'),
		];
	}//end committedSecret()

	/**
	 * Commit one re-encrypted secret version and answer with its identifiers.
	 *
	 * @param RecordOutcome $outcome The record being committed
	 * @param ReEncryptedFields $fields The re-encrypted ciphertexts
	 *
	 * @return array<string,mixed>
	 *
	 * @throws ForbiddenException When the key ciphertext is missing
	 */
	private function committedVersion(RecordOutcome $outcome, ReEncryptedFields $fields): array {
		$this->requireKey(fields: $fields);

		$version = $this->workService->commitResealedVersion(
			record: $this->recordRef(outcome: $outcome),
			fields: $this->resealed(fields: $fields)
		);

		return [
			'id' => $version->getId(),
			'secretId' => $version->getSecretId(),
			'encryptionSuiteId' => $version->getEncryptionSuiteId(),
		];
	}//end committedVersion()

	/**
	 * The migration record a commit re-points.
	 *
	 * @param RecordOutcome $outcome The record being committed
	 *
	 * @return MigrationRecordRef
	 */
	private function recordRef(RecordOutcome $outcome): MigrationRecordRef {
		return new MigrationRecordRef(
			migration: $outcome->owned->migration,
			ownerId: $outcome->owned->userId,
			recordId: $outcome->recordId
		);
	}//end recordRef()

	/**
	 * The re-encrypted value fields of a secret or version commit.
	 *
	 * @param ReEncryptedFields $fields The re-encrypted ciphertexts, key already required
	 *
	 * @return ResealedFields
	 */
	private function resealed(ReEncryptedFields $fields): ResealedFields {
		return new ResealedFields(
			key: (string)$fields->key,
			login: $fields->login,
			additionalFields: $fields->additionalFields,
			totp: $fields->totp,
			passkeys: $fields->passkeys
		);
	}//end resealed()

	/**
	 * Refuse a secret or version commit that carries no key ciphertext.
	 *
	 * @param ReEncryptedFields $fields The re-encrypted ciphertexts
	 *
	 * @return void
	 *
	 * @throws ForbiddenException When the key ciphertext is missing
	 *
	 * @psalm-assert !null $fields->key
	 */
	private function requireKey(ReEncryptedFields $fields): void {
		if ($fields->key === null) {
			throw new ForbiddenException(message: 'A re-encrypted key ciphertext is required');
		}
	}//end requireKey()

	/**
	 * Commit one re-wrapped attachment grant and answer with its identifiers.
	 *
	 * @param RecordOutcome $outcome The record being committed
	 * @param string|null $wrappedFileKey The file key re-wrapped under the new suite
	 *
	 * @return array<string,mixed>
	 *
	 * @throws ForbiddenException When the wrapped file key is missing
	 */
	private function committedGrant(RecordOutcome $outcome, ?string $wrappedFileKey): array {
		if ($wrappedFileKey === null) {
			throw new ForbiddenException(message: 'A re-wrapped file key is required');
		}

		$grant = $this->workService->commitAttachmentGrant(
			migration: $outcome->owned->migration,
			ownerId: $outcome->owned->userId,
			grantId: $outcome->recordId,
			wrappedFileKey: $wrappedFileKey
		);

		return [
			'id' => $grant->getId(),
			'secretId' => $grant->getSecretId(),
			'encryptionSuiteId' => $grant->getEncryptionSuiteId(),
		];
	}//end committedGrant()

	/**
	 * Shared tail for the three per-record endpoints.
	 *
	 * Holds the parts that MUST be identical across all three — the in-progress
	 * check, the error-vs-commit branch and the exception mapping — so a future
	 * fourth store cannot ship with weaker handling than the other three.
	 *
	 * The ownership guard deliberately does NOT live here: each endpoint calls
	 * `requireGuardedMigration` first and passes the guarded migration in, so
	 * the authorization is visible at the endpoint it protects rather than
	 * buried in the commit path (hydra-gate-no-admin-idor reads method bodies,
	 * and so do people).
	 *
	 * @param RecordOutcome $outcome The record and what the browser reported for it
	 * @param callable $commit Performs the guarded commit, returning the response body
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	private function commitRecord(RecordOutcome $outcome, callable $commit): JSONResponse {
		try {
			// A terminated migration has already released the write lock and
			// marked the old suite compromised. Accepting more re-encryptions
			// against it would re-point rows to a suite whose migration is
			// closed, with no gate left to notice.
			if ($outcome->owned->migration->getStatus() !== 'in_progress') {
				return new JSONResponse(
					data: ['message' => 'Migration is no longer in progress'],
					statusCode: Http::STATUS_CONFLICT
				);
			}

			if ($outcome->error !== null) {
				return $this->recordedFailure(outcome: $outcome);
			}

			return new JSONResponse(data: $commit());
		} catch (FieldsNotReencryptedException $e) {
			// Nothing was written; the client resends the record with every listed field re-encrypted.
			return new JSONResponse(
				data: [
					'error' => 'fields_not_reencrypted',
					'message' => $e->getMessage(),
					'fields' => $e->getFields(),
				],
				statusCode: Http::STATUS_CONFLICT
			);
		} catch (NotFoundException | ForbiddenException $e) {
			return $this->refusal(exception: $e);
		} catch (Exception $e) {
			return new JSONResponse(data: ['message' => $e->getMessage()], statusCode: Http::STATUS_BAD_REQUEST);
		}//end try
	}//end commitRecord()

	/**
	 * Record a per-record failure reported by the browser and echo it back.
	 *
	 * @param RecordOutcome $outcome The record and the failure reported for it
	 *
	 * @return JSONResponse
	 */
	private function recordedFailure(RecordOutcome $outcome): JSONResponse {
		$record = new MigrationRecordRef(migration: $outcome->owned->migration, ownerId: $outcome->owned->userId, recordId: $outcome->recordId);
		$secretId = $this->workService->recordFailure(record: $record, store: $outcome->store, message: (string) $outcome->error);

		return new JSONResponse(
			data: [
				'recorded' => true,
				'store' => $outcome->store,
				'recordId' => $outcome->recordId,
				'secretId' => $secretId,
			]
		);
	}//end recordedFailure()

	/**
	 * Resolve a migration and insist it belongs to the acting user.
	 *
	 * A migration row records only suite ids, so ownership is established
	 * through the old suite. Without this every migration id would be a
	 * cross-user handle onto somebody else's re-encryption endpoints.
	 *
	 * @param string $migrationId The migration ID
	 * @param string $userId The acting user's ID
	 *
	 * @return SuiteMigration
	 *
	 * @throws NotFoundException When no such migration or suite exists
	 * @throws ForbiddenException When the migration belongs to another user
	 *
	 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-migration-covers-every-suite-bound-store
	 */
	private function requireOwnMigration(string $migrationId, string $userId): SuiteMigration {
		try {
			$migration = $this->migrationService->getMigration(migrationId: $migrationId);
			$oldSuite = $this->suiteService->getSuite($migration->getOldSuiteId());
		} catch (DoesNotExistException) {
			throw new NotFoundException(message: 'Migration not found');
		}

		if ($oldSuite->getOwnerType() !== 'user' || $oldSuite->getOwnerId() !== $userId) {
			throw new ForbiddenException(message: 'Forbidden: migration does not belong to you');
		}

		return $migration;
	}//end requireOwnMigration()
}//end class
