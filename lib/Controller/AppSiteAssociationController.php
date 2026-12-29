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
 * @spec openspec/changes/clients-mobile-apps/tasks.md#3.6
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
 * @spec openspec/changes/clients-mobile-apps/tasks.md#3.6
 */
class AppSiteAssociationController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The HTTP request
	 * @param IAppConfig $appConfig The app config that holds the Team ID
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private IAppConfig $appConfig,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Return the association file, or 404 when no Team ID is set.
	 *
	 * Public by design: Apple fetches it without a session, and it holds only the
	 * app identifier and the Send link path, nothing instance-private.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/clients-mobile-apps/tasks.md#3.6
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function document(): JSONResponse {
		$teamId = (new AppLinkSettings(appConfig: $this->appConfig))->teamId();
		if ($teamId === '') {
			return new JSONResponse(data: [], statusCode: Http::STATUS_NOT_FOUND);
		}

		return new JSONResponse(
			data: [
				'applinks' => [
					'details' => [
						[
							'appIDs' => [$teamId . '.' . AppLinkSettings::BUNDLE_ID],
							'components' => [
								['/' => AppLinkSettings::SEND_LINK_PATH],
							],
						],
					],
				],
			]
		);
	}//end document()
}//end class
