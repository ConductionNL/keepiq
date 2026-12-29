<?php

/**
 * Keepiq Apple app site association Controller
 *
 * Serves the file Apple fetches to learn which links the Keepiq iOS app opens. The
 * web server maps `/.well-known/apple-app-site-association` to this route with the
 * rewrite rule in docs/mobile/using.md. No Team ID set means 404, so iOS keeps
 * opening Send links in the browser.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
 */

declare(strict_types=1);

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\AppLinkSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;

/**
 * Public association file for the iOS universal links.
 *
 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
 */
class AppSiteAssociationController extends Controller {

	/**
	 * Reads the Apple Team ID.
	 *
	 * @var AppLinkSettings
	 */
	private readonly AppLinkSettings $settings;

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The HTTP request
	 * @param IAppConfig $appConfig The app config that holds the Team ID
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		IRequest $request,
		IAppConfig $appConfig,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
		$this->settings = new AppLinkSettings(appConfig: $appConfig);
	}//end __construct()

	/**
	 * Return the association file, or 404 when no Team ID is set.
	 *
	 * Public by design: Apple fetches it without a session, and it holds only the
	 * app identifier and the Send link path, nothing instance-private.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function document(): JSONResponse {
		$teamId = $this->settings->teamId();
		if ($teamId === '') {
			return new JSONResponse(data: [], statusCode: Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(data: self::association(teamId: $teamId));
	}//end document()

	/**
	 * The association for one Team ID.
	 *
	 * @param string $teamId The Apple Team ID
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
	 */
	private static function association(string $teamId): array {
		$detail = [
			'appIDs'     => [$teamId . '.' . AppLinkSettings::BUNDLE_ID],
			'components' => [['/' => AppLinkSettings::SEND_LINK_PATH]],
		];

		return ['applinks' => ['details' => [$detail]]];
	}//end association()
}//end class
