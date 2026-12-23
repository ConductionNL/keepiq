<?php

/**
 * Keepiq Dashboard Setup Status
 *
 * Reads the setup status document for an administrator's dashboard page.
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

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * The setup status a page carries for an administrator.
 *
 * @spec exclude SPA-shell render: carries the setup status document the endpoint answers; no domain logic.
 */
final class DashboardSetupStatus {
	/**
	 * Constructor.
	 *
	 * @param IUserSession            $userSession The user session
	 * @param ContainerInterface|null $container   Resolves the setup controller and the group manager only when the page renders
	 *
	 * @return void
	 */
	public function __construct(
		private IUserSession $userSession,
		private ?ContainerInterface $container = null,
	) {
	}//end __construct()

	/**
	 * Whether the status can be read at all (a container is present).
	 *
	 * @return bool
	 *
	 * @spec exclude SPA-shell render: framework plumbing.
	 */
	public function available(): bool {
		return $this->container !== null;
	}//end available()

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
	public function payload(): ?array {
		try {
			$response = $this->statusFor(user: $this->userSession->getUser());
		} catch (Throwable) {
			return null;
		}

		if ($response === null) {
			return null;
		}

		return $this->document(response: $response);
	}//end payload()

	/**
	 * The endpoint's answer for a full administrator, or null for anyone else.
	 *
	 * @param IUser|null $user The signed-in user.
	 *
	 * @return JSONResponse|null
	 *
	 * @spec exclude SPA-shell render: framework plumbing.
	 */
	private function statusFor(?IUser $user): ?JSONResponse {
		if ($user === null || $this->container?->get(IGroupManager::class)->isAdmin($user->getUID()) !== true) {
			return null;
		}

		return $this->container->get(SetupController::class)->status();
	}//end statusFor()

	/**
	 * The status document of a successful answer, or null.
	 *
	 * @param JSONResponse $response The endpoint's answer.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec exclude SPA-shell render: framework plumbing.
	 */
	private function document(JSONResponse $response): ?array {
		$data = $response->getData();
		if ($response->getStatus() !== Http::STATUS_OK || is_array($data) === false) {
			return null;
		}

		return $data;
	}//end document()
}//end class
