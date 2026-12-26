<?php

/**
 * Keepiq Vault Key Proof Middleware
 *
 * Enforces the #[VaultKeyProofRequired] attribute. Before a guarded controller
 * method runs, it resolves the subject suite, collects the bound request
 * parameters, reads the proof headers, and delegates verification to
 * VaultKeyProofService. A method without the attribute is passed straight
 * through, so the guard is opt-in per route and cannot be satisfied by
 * controller code that forgets to call it.
 *
 * Deliberately unlike PasswordConfirmationMiddleware: it consults no
 * authentication backend and honours no token scope, so it behaves identically
 * on SSO, app-password and ordinary sessions. Its authority is the suite's key
 * material, not how the session was established — a destructive operation must
 * not be waived merely because of the login method.
 *
 * @category Middleware
 * @package  OCA\Keepiq\Middleware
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

namespace OCA\Keepiq\Middleware;

use OCA\Keepiq\Attribute\VaultKeyProofRequired;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\SuiteMigrationMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\KeyProofRequiredException;
use OCA\Keepiq\Kernel\Contracts\EncryptionSuiteServiceInterface;
use OCA\Keepiq\Kernel\Contracts\VaultKeyProofServiceInterface;
use OCA\Keepiq\Service\KeyProof;
use OCA\Keepiq\Service\VaultKeyProofExemption;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Middleware;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Throwable;

/**
 * Enforce #[VaultKeyProofRequired] on the annotated controller methods.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The guard is one place that
 *   has to see the attribute, the request, the session, the three ways a
 *   subject suite is resolved (active suite, route parameter, migration end),
 *   the proof service, its exception and now the logger that records every
 *   refusal (#804 review). Splitting it would scatter the one check that must
 *   stay in a single middleware so it cannot be skipped.
 */
class VaultKeyProofMiddleware extends Middleware {
	/**
	 * The header carrying the base64 signature.
	 */
	private const HEADER_PROOF = 'X-Keepiq-Key-Proof';

	/**
	 * The header echoing the challenge the proof was made over.
	 */
	private const HEADER_NONCE = 'X-Keepiq-Key-Proof-Nonce';

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The HTTP request
	 * @param IUserSession $userSession The session, for the acting user
	 * @param EncryptionSuiteServiceInterface $suiteService Resolves the subject suite
	 * @param VaultKeyProofServiceInterface $proofService Verifies the proof
	 * @param SuiteMigrationMapper $migrationMapper Resolves a migration's old suite
	 * @param LoggerInterface $logger Records every refused proof
	 * @param IEventDispatcher|null $eventDispatcher Carries the refusal to the audit trail
	 * @param AuditEventFactory $auditEvents Builds the refusal's audit event
	 * @param ContainerInterface|null $container Resolves an attribute's exemption;
	 *                                           without it no exemption applies
	 *
	 * @return void
	 */
	public function __construct(
		private IRequest $request,
		private IUserSession $userSession,
		private EncryptionSuiteServiceInterface $suiteService,
		private VaultKeyProofServiceInterface $proofService,
		private SuiteMigrationMapper $migrationMapper,
		private LoggerInterface $logger,
		private ?IEventDispatcher $eventDispatcher = null,
		private AuditEventFactory $auditEvents = new AuditEventFactory(),
		private ?ContainerInterface $container = null,
	) {
	}//end __construct()

	/**
	 * Verify the proof before a guarded method runs.
	 *
	 * @param Controller $controller The controller about to run
	 * @param string $methodName The method about to run
	 *
	 * @return void
	 *
	 * @throws KeyProofRequiredException When the guard is not satisfied
	 */
	public function beforeController($controller, $methodName): void {
		$attribute = $this->attributeFor(controller: $controller, methodName: $methodName);
		if ($attribute === null) {
			return;
		}

		$user = $this->userSession->getUser();
		if ($user === null) {
			// No session at all is an authentication problem, not a proof one;
			// the framework's own auth handling has already refused, but guard
			// against a null here rather than dereferencing it.
			throw new KeyProofRequiredException(message: 'Not authenticated');
		}

		$userId = $user->getUID();
		if ($this->isExempt(attribute: $attribute, userId: $userId) === true) {
			return;
		}

		$certificate = $this->subjectCertificate(attribute: $attribute, userId: $userId);

		$boundValues = [];
		foreach ($attribute->getBinds() as $name) {
			$boundValues[] = (string)$this->request->getParam($name, '');
		}

		$this->proofService->verify(
			proof: $this->presentedProof(certificate: $certificate),
			userId: $userId,
			purpose: $attribute->getPurpose(),
			boundValues: $boundValues,
		);
	}//end beforeController()

	/**
	 * The proof the request carries in its headers, for the given certificate.
	 *
	 * @param string $certificate The PEM certificate of the suite that must have signed
	 *
	 * @return KeyProof
	 */
	private function presentedProof(string $certificate): KeyProof {
		return new KeyProof(
			nonce: $this->request->getHeader(self::HEADER_NONCE),
			signatureB64: $this->request->getHeader(self::HEADER_PROOF),
			certificatePem: $certificate,
		);
	}//end presentedProof()

	/**
	 * Translate a failed guard into a 428 the client can act on.
	 *
	 * 428 Precondition Required, not 403: Nextcloud's OCSMiddleware rewrites a
	 * 403 of an OCSController into an HTTP 200 OCS envelope without the
	 * `error`, and most guarded routes are on one (measured live, 4 Oct 2026).
	 *
	 * @param Controller $controller The controller
	 * @param string $methodName The method
	 * @param Throwable $exception The raised exception
	 *
	 * @return JSONResponse
	 *
	 * @throws Throwable When the exception is not the guard's own (re-thrown)
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) $controller and $methodName
	 *   are mandated by OCP\AppFramework\Middleware::afterException(), which this
	 *   overrides; only the exception is acted on.
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-sharing-with-a-new-party-requires-a-verified-key-proof
	 * @spec openspec/changes/archive/2026-10-04-harden-vault-key-material-guards/tasks.md#task-6.5
	 */
	public function afterException($controller, $methodName, Throwable $exception): JSONResponse {
		if (($exception instanceof KeyProofRequiredException) === false) {
			throw $exception;
		}

		// A refusal is exactly what a session-only attacker produces, so it must
		// leave a record rather than only a refusal (#804 review): in nextcloud.log,
		// and in the audit trail the SIEM export reads (keepiq#870).
		$userId = $this->userSession->getUser()?->getUID();
		$route = $controller::class . '::' . $methodName;
		$purpose = $this->attributeFor(controller: $controller, methodName: $methodName)?->getPurpose();
		$this->logger->warning(
			'Keepiq: vault key proof refused on {route}: {reason}',
			[
				'app' => 'keepiq',
				'userId' => $userId,
				'route' => $route,
				'purpose' => $purpose,
				'reason' => $exception->getMessage(),
			]
		);
		$this->auditRefusal(userId: $userId, route: $route, purpose: $purpose, reason: $exception->getMessage());

		return new JSONResponse(
			data: [
				'error' => 'key_proof_required',
				'message' => $exception->getMessage(),
			],
			statusCode: OcsRefusalMiddleware::REFUSAL_STATUS
		);
	}//end afterException()

	/**
	 * Record a refused proof in the audit trail.
	 *
	 * The reason is one of the fixed messages KeyProofRequiredException is
	 * thrown with, never request data; the proof, nonce and signature are not
	 * recorded. Without a session user (the framework's own auth refused
	 * first) there is nobody to attribute it to, and no record is written.
	 *
	 * @param string|null $userId  The acting user
	 * @param string      $route   Controller::method of the guarded route
	 * @param string|null $purpose The guarded operation's purpose
	 * @param string      $reason  Why the proof was refused
	 *
	 * @return void
	 *
	 * @spec openspec/specs/vault-key-proof/spec.md#requirement-challenges-are-stateless-and-expiring
	 */
	private function auditRefusal(?string $userId, string $route, ?string $purpose, string $reason): void {
		if ($userId === null) {
			return;
		}

		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $userId,
				eventType: AuditEventTypes::KEY_PROOF_REFUSED,
				objectType: 'key_proof',
				objectId: $purpose,
				metadata: [
					'route' => $route,
					'purpose' => $purpose,
					'reason' => $reason,
				],
			)
		);
	}//end auditRefusal()

	/**
	 * The #[VaultKeyProofRequired] attribute on the method, or null.
	 *
	 * @param Controller $controller The controller
	 * @param string $methodName The method
	 *
	 * @return VaultKeyProofRequired|null
	 */
	private function attributeFor($controller, string $methodName): ?VaultKeyProofRequired {
		$reflection = new ReflectionMethod($controller, $methodName);
		$attributes = $reflection->getAttributes(VaultKeyProofRequired::class);
		if ($attributes === []) {
			return null;
		}

		return $attributes[0]->newInstance();
	}//end attributeFor()

	/**
	 * Whether the attribute's exemption waives the proof for this request
	 * (keepiq#818). Fails closed: no exemption declared, no container, a class
	 * that is not a VaultKeyProofExemption, or any error means a proof is needed.
	 *
	 * @param VaultKeyProofRequired $attribute The guard declaration
	 * @param string $userId The acting user
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-sharing-with-a-new-party-requires-a-verified-key-proof
	 */
	private function isExempt(VaultKeyProofRequired $attribute, string $userId): bool {
		$class = $attribute->getExemption();
		if ($class === '' || $this->container === null) {
			return false;
		}

		try {
			$exemption = $this->container->get($class);
			if (($exemption instanceof VaultKeyProofExemption) === false) {
				return false;
			}

			return $exemption->exempts(request: $this->request, userId: $userId) === true;
		} catch (Throwable $e) {
			$this->logger->warning(
				'Keepiq: vault key proof exemption {class} failed; requiring a proof',
				['app' => 'keepiq', 'class' => $class, 'exception' => $e]
			);
			return false;
		}
	}//end isExempt()

	/**
	 * Resolve the certificate whose public key verifies the proof.
	 *
	 * @param VaultKeyProofRequired $attribute The guard declaration
	 * @param string $userId The acting user
	 *
	 * @return string The subject suite's certificate PEM
	 *
	 * @throws KeyProofRequiredException When the subject suite cannot be resolved
	 */
	private function subjectCertificate(VaultKeyProofRequired $attribute, string $userId): string {
		$subject = $attribute->getSubject();

		try {
			$suite = $this->resolveSubjectSuite(subject: $subject, userId: $userId);
		} catch (KeyProofRequiredException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw new KeyProofRequiredException(message: 'No subject suite to verify against');
		}

		$certificate = $suite->getCertificate();
		if ($certificate === null || $certificate === '') {
			throw new KeyProofRequiredException(message: 'Subject suite has no certificate');
		}

		return $certificate;
	}//end subjectCertificate()

	/**
	 * Resolve the subject suite from the attribute's declaration.
	 *
	 * @param string $subject The subject declaration ('active' or 'routeParam:<name>')
	 * @param string $userId The acting user
	 *
	 * @return EncryptionSuite
	 *
	 * @throws KeyProofRequiredException When a named suite is not the caller's own
	 *
	 * @spec openspec/specs/vault-key-proof/spec.md#requirement-irreversible-operations-require-a-verified-key-proof
	 */
	private function resolveSubjectSuite(string $subject, string $userId): EncryptionSuite {
		if ($subject === 'migrationNewSuite') {
			// The NEW end: during a compromise recovery the old password may be
			// the leaked one, so a route that must not be usable by whoever holds
			// it proves the new key, held by whoever started the migration
			// (#804 review; see MigrationController::reEnvelopeEmergencyContact).
			$migration = $this->migrationMapper->findById((string)$this->request->getParam('id', ''));
			return $this->assertOwned(
				suite: $this->suiteService->getSuite($migration->getNewSuiteId()),
				userId: $userId
			);
		}

		if ($subject === 'migrationOldSuite') {
			// Completion proves the OLD key, not the new one: at completion both
			// suites are active so 'active' is ambiguous, and the old key is the
			// one both the initiate and resume clients already hold the password
			// for. Resolve it from the migration named by the route's `id`.
			$migration = $this->migrationMapper->findById((string)$this->request->getParam('id', ''));
			return $this->assertOwned(
				suite: $this->suiteService->getSuite($migration->getOldSuiteId()),
				userId: $userId
			);
		}

		if (str_starts_with($subject, 'routeParam:') === true) {
			$paramName = substr($subject, strlen('routeParam:'));
			return $this->assertOwned(
				suite: $this->suiteService->getSuite((string)$this->request->getParam($paramName, '')),
				userId: $userId
			);
		}

		return $this->assertOwned(
			suite: $this->suiteService->getActiveSuite(ownerType: 'user', ownerId: $userId),
			userId: $userId
		);
	}//end resolveSubjectSuite()

	/**
	 * Assert the resolved suite is the caller's own; a proof is always over the
	 * owner's key, never another user's or an application's.
	 *
	 * @param EncryptionSuite $suite The resolved suite
	 * @param string $userId The acting user
	 *
	 * @return EncryptionSuite
	 *
	 * @throws KeyProofRequiredException When the suite is not the caller's
	 */
	private function assertOwned(EncryptionSuite $suite, string $userId): EncryptionSuite {
		if ($suite->getOwnerType() !== 'user' || $suite->getOwnerId() !== $userId) {
			throw new KeyProofRequiredException(message: 'Subject suite is not yours');
		}

		return $suite;
	}//end assertOwned()
}//end class
