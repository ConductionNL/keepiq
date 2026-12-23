<?php

/**
 * Keepiq Dashboard Controller
 *
 * Controller for the main Keepiq dashboard page.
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

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCA\Keepiq\Kernel\Contracts\DashboardSummaryServiceInterface;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Controller for the main Keepiq dashboard page.
 */
class DashboardController extends Controller {
	/**
	 * Constructor for the DashboardController.
	 *
	 * @param IRequest $request The request object
	 * @param IInitialState $initialState The initial state service
	 * @param IAppConfig $appConfig The app config interface
	 * @param IAppManager $appManager The app manager (version source)
	 * @param DashboardSummaryServiceInterface $summaryService The dashboard summary aggregator
	 * @param IUserSession $userSession The user session
	 * @param AdminAreaAuthorizerInterface $areas Whether the caller holds the Applications admin area
	 * @param ContainerInterface|null $container Resolves the setup controller and the group manager only when the page renders
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private IInitialState $initialState,
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private DashboardSummaryServiceInterface $summaryService,
		private IUserSession $userSession,
		private AdminAreaAuthorizerInterface $areas,
		private ?ContainerInterface $container = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Return the dashboard summary payload for the current user.
	 *
	 * @NoAdminRequired
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/dashboard/spec.md#requirement-vault-summary-cards-mvp
	 * @spec openspec/specs/dashboard/spec.md#requirement-pending-applications-counter-admin-mvp
	 */
	public function summary(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(data: ['error' => 'unauthenticated'], statusCode: Http::STATUS_UNAUTHORIZED);
		}

		$userId = $user->getUID();
		$isAdmin = $this->areas->holds(userId: $userId, areaClass: AdminAreaAuthorizerInterface::APPLICATIONS);

		return new JSONResponse(data: $this->summaryService->fetchSummary(userId: $userId, isAdmin: $isAdmin));
	}//end summary()

	/**
	 * Render the main dashboard page.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @return TemplateResponse
	 *
	 * @spec exclude SPA-shell render — returns the index TemplateResponse with no domain logic; framework plumbing.
	 */
	public function page(): TemplateResponse {
		$this->provideInitialState();

		$response = new TemplateResponse(appName: AppIdentity::APP_ID, templateName: 'index');
		$response->setContentSecurityPolicy($this->contentSecurityPolicy());

		return $response;
	}//end page()

	/**
	 * Hand the web app its instance settings and facts.
	 *
	 * @return void
	 */
	private function provideInitialState(): void {
		$this->provideInstanceSettings();
		$this->provideAppFacts();
		$this->provideSetupStatus();
	}//end provideInitialState()

	/**
	 * The admin's choices: the favicon and preview services and the breach-check gate.
	 *
	 * @return void
	 */
	private function provideInstanceSettings(): void {
		// Privacy-respecting default: favicons disabled unless an admin opts in.
		$faviconServiceUrl = $this->appConfig->getValueString(AppIdentity::APP_ID, 'favicon_service_url', '');
		$this->initialState->provideInitialState(key: 'faviconServiceUrl', data: $faviconServiceUrl);
		// Site previews (vault-website-addresses D4): off unless an admin sets a template with {url}.
		$previewServiceUrl = $this->appConfig->getValueString(AppIdentity::APP_ID, 'site_preview_service_url', '');
		$this->initialState->provideInitialState(key: 'sitePreviewServiceUrl', data: $previewServiceUrl);

		// Password-health breach-check admin gate (password-health §1.4). The
		// per-user opt-in lives in user prefs; the breach UI shows only when
		// BOTH gates are on. This is the boolean instance-wide gate only.
		$breachCheck = $this->appConfig->getValueBool(AppIdentity::APP_ID, 'breach_check_enabled', false);
		$this->initialState->provideInitialState(key: 'breachCheckEnabled', data: $breachCheck);
	}//end provideInstanceSettings()

	/**
	 * What the app knows about itself: its version and the release that first stored a login's `totp` and `passkeys`.
	 *
	 * @return void
	 */
	private function provideAppFacts(): void {
		// The user-settings dialog renders this as its version footer.
		// IAppManager reads appinfo/info.xml — the version truth; the
		// package.json version is stale and must not be used.
		$version = $this->appManager->getAppVersion(AppIdentity::APP_ID);
		$this->initialState->provideInitialState(key: 'appVersion', data: $version);

		// A login's `totp` and `passkeys` are stored by this server; the web app reads the release
		// that first stored them from here, so it keeps no version number of its own (keepiq#1326).
		$since = ['since' => AppIdentity::TOTP_PASSKEYS_FIELDS_SINCE];
		$this->initialState->provideInitialState(key: 'loginValueFields', data: $since);
	}//end provideAppFacts()

	/**
	 * An administrator's page carries the setup status, so the shell skips GET /api/setup/status.
	 *
	 * @return void
	 */
	private function provideSetupStatus(): void {
		if ($this->container === null) {
			return;
		}

		$this->initialState->provideLazyInitialState(key: 'setup_status', closure: fn (): ?array => $this->setupStatusPayload());
	}//end provideSetupStatus()

	/**
	 * The page's content security policy: WebAssembly for the link-share key derivation and same-origin workers.
	 *
	 * @return ContentSecurityPolicy
	 */
	private function contentSecurityPolicy(): ContentSecurityPolicy {
		// Link-share encryption derives its AES key client-side via the Argon2id
		// WASM module (argon2-browser). Nextcloud's default CSP forbids
		// WebAssembly compilation, so opt in to `'wasm-unsafe-eval'` for this SPA
		// page. No external script/connect domains are added — the WASM is
		// app-local (served from custom_apps/keepiq/js/argon2.wasm).
		$csp = new ContentSecurityPolicy();
		$csp->allowEvalWasm(true);
		// The password-health analysis runs in a dedicated same-origin web worker
		// (src/health/worker.js, bundled to custom_apps/keepiq/js). NC's default
		// CSP has no `worker-src`, so it falls back to the nonce-only `script-src`
		// and blocks the dynamically-created worker. Allow workers from 'self'.
		$csp->addAllowedWorkerSrcDomain("'self'");
		return $csp;
	}//end contentSecurityPolicy()

	/**
	 * The document `GET /api/setup/status` answers an administrator, or null for anyone else or on failure.
	 *
	 * Only a full administrator gets it; anyone else, a delegated admin included, is left to ask the endpoint,
	 * which decides. Null also means the shell asks, so a page never fails on it.
	 *
	 * @return array<string, mixed>|null The status document, or null.
	 *
	 * @spec exclude SPA-shell render: carries the setup status document the endpoint answers; no domain logic.
	 */
	private function setupStatusPayload(): ?array {
		try {
			$user = $this->userSession->getUser();
			if ($user === null || $this->container?->get(IGroupManager::class)->isAdmin($user->getUID()) !== true) {
				return null;
			}

			$response = $this->container->get(SetupController::class)->status();
		} catch (Throwable) {
			return null;
		}

		$data = $response->getData();
		if ($response->getStatus() !== Http::STATUS_OK || is_array($data) === false) {
			return null;
		}

		return $data;
	}//end setupStatusPayload()

	/**
	 * Serve the SPA for deep links (Vue history mode). Delegates to {@see page()}.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @return TemplateResponse
	 *
	 * @spec exclude Vue history-mode fallback — delegates to page(); pure framework plumbing, no domain logic.
	 * @contract exclude renders the SPA page, not an API response; pinned by RoutesWithoutOpenRegisterTest.
	 */
	public function catchAll(): TemplateResponse {
		return $this->page();
	}//end catchAll()
}//end class
