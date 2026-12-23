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
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Controller for the main Keepiq dashboard page.
 */
class DashboardController extends Controller {
	/**
	 * Constructor for the DashboardController.
	 *
	 * @param IRequest                         $request        The request object
	 * @param DashboardPage                    $dashboardPage  Renders the SPA shell of the page
	 * @param DashboardSummaryServiceInterface $summaryService The dashboard summary aggregator
	 * @param IUserSession                     $userSession    The user session
	 * @param AdminAreaAuthorizerInterface     $areas          Whether the caller holds the Applications admin area
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private DashboardPage $dashboardPage,
		private DashboardSummaryServiceInterface $summaryService,
		private IUserSession $userSession,
		private AdminAreaAuthorizerInterface $areas,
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
		return $this->dashboardPage->render();
	}//end page()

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
