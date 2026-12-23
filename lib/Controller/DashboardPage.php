<?php

/**
 * Keepiq Dashboard Page
 *
 * Renders the SPA shell of the main dashboard: its initial state, the setup
 * status an administrator's page carries, and the content security policy.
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
use OCP\App\IAppManager;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;

/**
 * The dashboard's SPA shell.
 *
 * @spec exclude SPA-shell render: framework plumbing with no domain logic.
 */
final class DashboardPage {
	/**
	 * Constructor.
	 *
	 * @param IInitialState           $initialState The initial state service
	 * @param IAppConfig              $appConfig    The app config interface
	 * @param IAppManager             $appManager   The app manager (version source)
	 * @param DashboardSetupStatus    $setupStatus  The setup status an administrator's page carries
	 *
	 * @return void
	 */
	public function __construct(
		private IInitialState $initialState,
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private DashboardSetupStatus $setupStatus,
	) {
	}//end __construct()

	/**
	 * Render the main dashboard page.
	 *
	 * @return TemplateResponse
	 *
	 * @spec exclude SPA-shell render: returns the index TemplateResponse with no domain logic; framework plumbing.
	 */
	public function render(): TemplateResponse {
		$this->provideSettings();
		$this->provideVersions();

		$response = new TemplateResponse(appName: AppIdentity::APP_ID, templateName: 'index');
		$response->setContentSecurityPolicy($this->policy());

		return $response;
	}//end render()

	/**
	 * The admin-set switches the shell reads.
	 *
	 * @return void
	 *
	 * @spec exclude SPA-shell render: framework plumbing.
	 */
	private function provideSettings(): void {
		// Privacy-respecting default: favicons disabled unless an admin opts in.
		$faviconServiceUrl = $this->appConfig->getValueString(AppIdentity::APP_ID, 'favicon_service_url', '');
		$this->initialState->provideInitialState(key: 'faviconServiceUrl', data: $faviconServiceUrl);
		// Site previews (vault-website-addresses D4): off unless an admin sets a template with {url}.
		$this->initialState->provideInitialState(
			key: 'sitePreviewServiceUrl',
			data: $this->appConfig->getValueString(AppIdentity::APP_ID, 'site_preview_service_url', ''),
		);

		// Password-health breach-check admin gate (password-health §1.4). The
		// per-user opt-in lives in user prefs; the breach UI shows only when
		// BOTH gates are on. This is the boolean instance-wide gate only.
		$this->initialState->provideInitialState(
			key: 'breachCheckEnabled',
			data: $this->appConfig->getValueBool(AppIdentity::APP_ID, 'breach_check_enabled', false),
		);
	}//end provideSettings()

	/**
	 * The version facts and the setup status the shell reads.
	 *
	 * @return void
	 *
	 * @spec exclude SPA-shell render: framework plumbing.
	 */
	private function provideVersions(): void {
		// The user-settings dialog renders this as its version footer.
		// IAppManager reads appinfo/info.xml — the version truth; the
		// package.json version is stale and must not be used.
		$this->initialState->provideInitialState(
			key: 'appVersion',
			data: $this->appManager->getAppVersion(AppIdentity::APP_ID),
		);

		// A login's `totp` and `passkeys` are stored by this server; the web app reads the release
		// that first stored them from here, so it keeps no version number of its own (keepiq#1326).
		$this->initialState->provideInitialState(
			key: 'loginValueFields',
			data: ['since' => AppIdentity::TOTP_PASSKEYS_FIELDS_SINCE],
		);

		// Speed: an administrator's page carries the setup status, so the shell skips GET /api/setup/status.
		if ($this->setupStatus->available() === true) {
			$this->initialState->provideLazyInitialState(key: 'setup_status', closure: fn (): ?array => $this->setupStatus->payload());
		}
	}//end provideVersions()

	/**
	 * The content security policy of the SPA page.
	 *
	 * @return ContentSecurityPolicy
	 *
	 * @spec exclude SPA-shell render: framework plumbing.
	 */
	private function policy(): ContentSecurityPolicy {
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
	}//end policy()
}//end class
