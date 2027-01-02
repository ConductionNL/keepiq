<?php

/**
 * Keepiq Application Controller
 *
 * Authenticated API controller for application registration + admin
 * approval queue. The #[PublicPage] anonymous-registration endpoint and
 * the JWT-Bearer secret-write path land with the dedicated
 * implement-application-mgmt build cycle.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCA\Keepiq\Kernel\Contracts\ApplicationServiceInterface;
use OCA\Keepiq\Service\NewApplication;
use OCA\Keepiq\Settings\ApplicationAdminSettings;
use OCA\Keepiq\Support\MessageResponse;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Authenticated API controller for application management.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The request, session, areas and service collaborators plus the NewApplication it hands the service.
 */
class ApplicationController extends OCSController {
	/**
	 * Constructor for ApplicationController.
	 *
	 * @param IRequest $request The request object
	 * @param ApplicationServiceInterface $service The application service
	 * @param IUserSession $session The user session
	 * @param AdminAreaAuthorizerInterface $areas Whether the caller holds the Applications admin area
	 * @param IAppConfig $appConfig The app config
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private ApplicationServiceInterface $service,
		private IUserSession $session,
		private AdminAreaAuthorizerInterface $areas,
		private IAppConfig $appConfig,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * List applications visible to the current user.
	 *
	 * @param string $search Keeps the applications whose name contains it, ignoring case.
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-6.1
	 */
	#[NoAdminRequired]
	public function index(string $search = ''): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$uid = $user->getUID();
		$isAdmin = $this->areas->holds(userId: $uid, areaClass: ApplicationAdminSettings::class);

		$apps = $this->namedLike(apps: $this->service->listForUser($uid, $isAdmin), search: $search);

		return new JSONResponse(
			data: array_map(static fn (Application $a) => $a->jsonSerialize(), $apps)
		);
	}//end index()

	/**
	 * Keep the applications whose name contains the search term, ignoring case.
	 *
	 * @param array<int, Application> $apps   The applications.
	 * @param string                  $search The term; empty keeps every application.
	 *
	 * @return array<int, Application>
	 */
	private function namedLike(array $apps, string $search): array {
		$term = mb_strtolower(trim($search));
		if ($term === '') {
			return $apps;
		}

		return array_values(array_filter($apps, static fn (Application $a): bool => str_contains(mb_strtolower($a->getName()), $term)));
	}//end namedLike()

	/**
	 * List pending applications (admin-only).
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-6.1
	 */
	#[NoAdminRequired]
	public function pending(): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$isAdmin = $this->areas->holds(userId: $user->getUID(), areaClass: ApplicationAdminSettings::class);

		try {
			$pending = $this->service->listPending($isAdmin);
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_FORBIDDEN);
		}

		return new JSONResponse(
			data: array_map(static fn (Application $a) => $a->jsonSerialize(), $pending)
		);
	}//end pending()

	/**
	 * Get a single application.
	 *
	 * @param string $id The application ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-6.1
	 */
	#[NoAdminRequired]
	public function show(string $id): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$uid = $user->getUID();
		$isAdmin = $this->areas->holds(userId: $uid, areaClass: ApplicationAdminSettings::class);

		try {
			$entity = $this->service->get($id, $uid, $isAdmin);
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(data: $entity->jsonSerialize());
	}//end show()

	/**
	 * Register a new application.
	 *
	 * Three authorization branches:
	 *  1. Admin caller: auto-approve (status=active).
	 *  2. Authenticated non-admin: create a pending row, admin queue.
	 *  3. Anonymous (no NC session): ONLY accepted when the admin has
	 *     explicitly opted in via the app-config flag
	 *     `anonymous_application_registration_enabled` = "1". The row is
	 *     created with registeredBy='anonymous' and goes through the
	 *     standard pending queue — the admin-notification dispatch in
	 *     ApplicationService::register is the audit trail.
	 *
	 * The route is declared PublicPage so the NC framework lets
	 * anonymous traffic through; the opt-in check runs at the top of
	 * the controller body so a non-opted-in instance still 401s.
	 *
	 * @param string $name The application name
	 * @param string|null $description Optional description
	 * @param string $type Application type (internal|external)
	 * @param string|null $csr Optional PKCS#10 CSR
	 *
	 * @NoAdminRequired
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 201 400 401
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-6.1
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-6.2
	 */
	#[NoAdminRequired]
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 10, period: 60)]
	public function create(
		?string $name = null,
		?string $description = null,
		string $type = Application::TYPE_EXTERNAL,
		?string $csr = null,
	): JSONResponse {
		$user = $this->session->getUser();

		$refusal = $this->registrationRefusal(name: $name, user: $user);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->registered(
			application: new NewApplication(name: (string)$name, description: $description, type: $type, csr: $csr),
			user: $user
		);
	}//end create()

	/**
	 * Why a registration is refused, or null when it may go ahead. A missing or
	 * blank name is a client validation error (400), checked first: without a
	 * nullable default, NC's dispatcher passes null for an omitted `name` and
	 * PHP raises a TypeError before the method body runs. Then an anonymous
	 * caller is refused unless the admin opted in (401).
	 *
	 * @param string|null $name The requested application name
	 * @param IUser|null  $user The signed-in user, null when anonymous
	 *
	 * @return JSONResponse|null
	 */
	private function registrationRefusal(?string $name, ?IUser $user): ?JSONResponse
	{
		if ($this->isBlank(value: $name) === true) {
			return new JSONResponse(
				data: ['message' => 'name is required'],
				statusCode: Http::STATUS_BAD_REQUEST
			);
		}

		return $this->anonymousRefusal(user: $user);
	}//end registrationRefusal()

	/**
	 * Whether a text is missing or only whitespace.
	 *
	 * @param string|null $value The text
	 *
	 * @return bool
	 */
	private function isBlank(?string $value): bool
	{
		return trim((string)$value) === '';
	}//end isBlank()

	/**
	 * Register the application and answer 201, or 400 when the service refuses it.
	 * An administrator's registration is approved at once; anonymous registrations
	 * carry no uid and are never admin.
	 *
	 * @param NewApplication $application The application to register
	 * @param IUser|null     $user        The signed-in user, null when anonymous
	 *
	 * @return JSONResponse
	 */
	private function registered(NewApplication $application, ?IUser $user): JSONResponse
	{
		$uid     = $user?->getUID();
		$isAdmin = $uid !== null && $this->areas->holds(userId: $uid, areaClass: ApplicationAdminSettings::class);

		try {
			$entity = $this->service->register(application: $application, userId: $uid, isAdmin: $isAdmin);
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse(data: $entity->jsonSerialize(), statusCode: Http::STATUS_CREATED);
	}//end registered()

	/**
	 * Refuse an anonymous caller unless the admin opted in via app-config.
	 *
	 * The flag is read on every call (cheap key lookup) so toggling it takes
	 * effect immediately.
	 *
	 * @param IUser|null $user The signed-in user, null when anonymous
	 *
	 * @return JSONResponse|null The 401 response, or null when the caller may register
	 */
	private function anonymousRefusal(?IUser $user): ?JSONResponse
	{
		if ($user !== null) {
			return null;
		}

		$anonEnabled = $this->appConfig->getValueString(AppIdentity::APP_ID, 'anonymous_application_registration_enabled', '0');
		if ($anonEnabled === '1') {
			return null;
		}

		return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
	}//end anonymousRefusal()

	/**
	 * Approve a pending application (admin-only).
	 *
	 * @param string $id The application ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-6.1
	 */
	#[NoAdminRequired]
	public function approve(string $id): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$uid = $user->getUID();
		$isAdmin = $this->areas->holds(userId: $uid, areaClass: ApplicationAdminSettings::class);

		try {
			$entity = $this->service->approve(applicationId: $id, adminUserId: $uid, isAdmin: $isAdmin);
		} catch (InvalidArgumentException $e) {
			return $this->adminRefusal(error: $e, isAdmin: $isAdmin);
		}

		return new JSONResponse(data: $entity->jsonSerialize());
	}//end approve()

	/**
	 * Reject a pending application (admin-only).
	 *
	 * @param string $id The application ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-6.1
	 */
	#[NoAdminRequired]
	public function reject(string $id): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$uid = $user->getUID();
		$isAdmin = $this->areas->holds(userId: $uid, areaClass: ApplicationAdminSettings::class);

		try {
			$this->service->reject(applicationId: $id, adminUserId: $uid, isAdmin: $isAdmin);
		} catch (InvalidArgumentException $e) {
			return $this->adminRefusal(error: $e, isAdmin: $isAdmin);
		}

		return new JSONResponse(data: ['status' => 'rejected', 'id' => $id]);
	}//end reject()

	/**
	 * Delete an application (admin-only).
	 *
	 * @param string $id The application ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 403
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-6.1
	 */
	#[NoAdminRequired]
	public function destroy(string $id): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$isAdmin = $this->areas->holds(userId: $user->getUID(), areaClass: ApplicationAdminSettings::class);

		try {
			$this->service->delete(applicationId: $id, isAdmin: $isAdmin);
		} catch (InvalidArgumentException $e) {
			return $this->adminRefusal(error: $e, isAdmin: $isAdmin);
		}

		return new JSONResponse(data: ['status' => 'deleted', 'id' => $id]);
	}//end destroy()

	/**
	 * Get the active EncryptionSuite certificate for an application.
	 *
	 * Used by the write-secret-for-app flow: the caller imports the
	 * embedded public key client-side, encrypts the plaintext, and
	 * POSTs the ciphertext to /api/v1/secrets with owner_type=application.
	 * Authenticated NC users only; the certificate is non-secret but the
	 * existence/status leak is gated to active applications.
	 *
	 * @param string $id The application ID
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-9.4
	 *
	 * @no-admin-idor-exempt public-key distribution, same shape as
	 * ShareController::recipientCertificate(). Returns the application's
	 * certificate — the PUBLIC half of its EncryptionSuite — and no private
	 * material. A caller needs it to encrypt to that application, so it is
	 * meant to be readable by any authenticated user.
	 */
	#[NoAdminRequired]
	public function certificate(string $id): JSONResponse {
		$user = $this->session->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['message' => 'Unauthorized'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		try {
			$certificate = $this->service->getCertificate(applicationId: $id);
		} catch (InvalidArgumentException $e) {
			return new MessageResponse(error: $e, status: Http::STATUS_BAD_REQUEST);
		}

		if ($certificate === null) {
			return new JSONResponse(
				data: ['message' => 'No active EncryptionSuite for this application'],
				statusCode: Http::STATUS_NOT_FOUND
			);
		}

		return new JSONResponse(data: ['id' => $id, 'certificate' => $certificate]);
	}//end certificate()

	/**
	 * The answer to a refused admin action: 403 for a caller without the
	 * Applications admin area, 400 (the service's message) for one with it.
	 *
	 * @param InvalidArgumentException $error   The service's refusal
	 * @param bool                     $isAdmin Whether the caller holds the area
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/implement-application-mgmt/tasks.md#task-6.1
	 */
	private function adminRefusal(InvalidArgumentException $error, bool $isAdmin): JSONResponse {
		$status = Http::STATUS_FORBIDDEN;
		if ($isAdmin === true) {
			$status = Http::STATUS_BAD_REQUEST;
		}

		return new JSONResponse(data: ['message' => $error->getMessage()], statusCode: $status);
	}//end adminRefusal()
}//end class
