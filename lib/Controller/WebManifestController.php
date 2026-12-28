<?php

/**
 * Keepiq Web App Manifest Controller
 *
 * Serves the Keepiq PWA web app manifest (mobile-pwa §1) with the
 * correct `application/manifest+json` MIME type. This is distinct from
 * the internal `src/manifest.json` page/router manifest — different
 * consumer, different schema (W3C Web App Manifest). Public + CSRF-free
 * because the browser fetches a `<link rel="manifest">` target without
 * app cookies/token. Registers no service worker; installability relies
 * on Nextcloud's instance service worker (§D2).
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
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\Defaults;
use OCP\IRequest;
use OCP\IURLGenerator;

/**
 * Serves the PWA web app manifest.
 */
class WebManifestController extends Controller {
	/**
	 * The Keepiq brand colour, used only when the instance theme yields no
	 * usable colour (theming off or misconfigured).
	 */
	public const FALLBACK_THEME_COLOR = '#21468B';

	/**
	 * Constructor for WebManifestController.
	 *
	 * @param IRequest $request The HTTP request
	 * @param IURLGenerator $urlGenerator Builds absolute asset + scope URLs
	 * @param Defaults $defaults The instance theming, for the browser chrome colour
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private IURLGenerator $urlGenerator,
		private Defaults $defaults,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The Keepiq web app manifest.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @return DataDisplayResponse
	 *
	 * @spec openspec/specs/mobile-pwa/spec.md#requirement-installable-web-app-manifest
	 * @spec openspec/specs/mobile-pwa/spec.md#requirement-maskable-and-themed-app-icons
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 240, period: 60)]
	public function manifest(): DataDisplayResponse {
		// A path, not the retired '#/secrets' hash form — the SPA's
		// createWebHistory router never reads the fragment.
		$startUrl = $this->urlGenerator->linkToRouteAbsolute('keepiq.dashboard.page');

		return $this->respond(
			manifest: [
				...$this->identity(),
				'start_url' => $startUrl,
				'scope' => $this->urlGenerator->linkToRoute('keepiq.dashboard.page'),
				'orientation' => 'portrait-primary',
				'icons' => [...$this->svgIcons(), ...$this->pngIcons()],
				'shortcuts' => $this->shortcuts(vaultUrl: $startUrl . 'secrets'),
			]
		);
	}//end manifest()

	/**
	 * The app name, description, display mode and colours.
	 *
	 * The colours are the instance theme colour (nldesign or the admin's theming), so an organisation theme
	 * reaches the browser chrome too.
	 *
	 * @return array<string,string>
	 */
	private function identity(): array {
		$themeColor = self::themeColor(defaults: $this->defaults);

		return [
			'name' => 'Keepiq',
			'short_name' => 'Keepiq',
			'description' => 'Encrypted secrets manager and zero-knowledge vault.',
			'display' => 'standalone',
			'theme_color' => $themeColor,
			'background_color' => $themeColor,
		];
	}//end identity()

	/**
	 * The vector icons, any-purpose and maskable, at 192 and 512 pixels.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function svgIcons(): array {
		$any = $this->imageUrl(name: 'pwa-icon.svg');
		$maskable = $this->imageUrl(name: 'pwa-icon-maskable.svg');

		return [
			['src' => $any, 'sizes' => '192x192', 'type' => 'image/svg+xml', 'purpose' => 'any'],
			['src' => $any, 'sizes' => '512x512', 'type' => 'image/svg+xml', 'purpose' => 'any'],
			['src' => $maskable, 'sizes' => '192x192', 'type' => 'image/svg+xml', 'purpose' => 'maskable'],
			['src' => $maskable, 'sizes' => '512x512', 'type' => 'image/svg+xml', 'purpose' => 'maskable'],
		];
	}//end svgIcons()

	/**
	 * The raster copies: some mobile browsers only offer to install with PNG icons at 192 and 512 pixels.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function pngIcons(): array {
		return [
			['src' => $this->imageUrl(name: 'pwa-icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
			['src' => $this->imageUrl(name: 'pwa-icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
			['src' => $this->imageUrl(name: 'pwa-icon-maskable-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'],
			['src' => $this->imageUrl(name: 'pwa-icon-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
		];
	}//end pngIcons()

	/**
	 * The launcher shortcuts: the vault.
	 *
	 * @param string $vaultUrl The vault's absolute URL
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function shortcuts(string $vaultUrl): array {
		return [
			[
				'name' => 'Open vault',
				'url' => $vaultUrl,
				'icons' => [['src' => $this->imageUrl(name: 'pwa-icon.svg'), 'sizes' => '192x192', 'type' => 'image/svg+xml']],
			],
		];
	}//end shortcuts()

	/**
	 * The absolute URL of one of the app's images.
	 *
	 * @param string $name The image file name
	 *
	 * @return string The absolute URL
	 */
	private function imageUrl(string $name): string {
		return $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(AppIdentity::APP_ID, $name));
	}//end imageUrl()

	/**
	 * The manifest as a cacheable `application/manifest+json` response.
	 *
	 * @param array<string,mixed> $manifest The manifest
	 *
	 * @return DataDisplayResponse
	 */
	private function respond(array $manifest): DataDisplayResponse {
		return new DataDisplayResponse(
			data: (string)json_encode($manifest, JSON_UNESCAPED_SLASHES),
			statusCode: Http::STATUS_OK,
			headers: [
				'Content-Type' => 'application/manifest+json',
				'Cache-Control' => 'public, max-age=3600',
			]
		);
	}//end respond()

	/**
	 * The browser chrome colour: the instance's primary theme colour, or the
	 * Keepiq brand colour when theming yields no valid hex colour.
	 *
	 * Shared with templates/index.php so the theme-color meta and the web
	 * app manifest always agree.
	 *
	 * @param Defaults $defaults The instance theming
	 *
	 * @return string A hex colour
	 *
	 * @spec openspec/specs/platform-properties/spec.md#requirement-the-look-comes-from-the-nextcloud-theme
	 */
	public static function themeColor(Defaults $defaults): string {
		$primary = trim($defaults->getColorPrimary());
		if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $primary) === 1) {
			return $primary;
		}

		return self::FALLBACK_THEME_COLOR;
	}//end themeColor()
}//end class
