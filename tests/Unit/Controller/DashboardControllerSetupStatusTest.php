<?php

/**
 * Keepiq DashboardController setup status initial state test.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\DashboardController;
use OCA\Keepiq\Controller\DashboardPage;
use OCA\Keepiq\Controller\DashboardSetupStatus;
use OCA\Keepiq\Controller\SetupController;
use OCP\AppFramework\Http\JSONResponse;
use OCA\Keepiq\Kernel\Contracts\AdminAreaAuthorizerInterface;
use OCA\Keepiq\Kernel\Contracts\DashboardSummaryServiceInterface;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * An administrator's page carries the setup status the shell would otherwise request.
 *
 * @covers \OCA\Keepiq\Controller\DashboardController
 * @covers \OCA\Keepiq\Controller\DashboardPage
 * @covers \OCA\Keepiq\Controller\DashboardSetupStatus
 *
 * @spec exclude SPA-shell render: carries the setup status document the endpoint answers; no domain logic.
 */
final class DashboardControllerSetupStatusTest extends TestCase {

	/**
	 * Render the page and return what the lazy `setup_status` state answers.
	 *
	 * @param bool              $isAdmin Whether the signed-in user is an administrator.
	 * @param JSONResponse|null $status  What the setup controller answers.
	 * @param boolean           $signedIn Whether anybody is signed in.
	 * @param boolean           $throws   Whether the setup controller fails.
	 *
	 * @return array{state: mixed, keys: array<int, string>} The state and the lazy keys provided.
	 */
	private function render(bool $isAdmin, ?JSONResponse $status, bool $signedIn=true, bool $throws=false): array {
		$user = null;
		if ($signedIn === true) {
			$user = $this->createMock(originalClassName: IUser::class);
			$user->method('getUID')->willReturn('sanne');
		}

		$session = $this->createMock(originalClassName: IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(originalClassName: IGroupManager::class);
		$groups->method('isAdmin')->willReturn($isAdmin);
		$setup = $this->createMock(originalClassName: SetupController::class);
		if ($status !== null) {
			$setup->method('status')->willReturn($status);
		}
		if ($throws === true) {
			$setup->method('status')->willThrowException(new \RuntimeException('down'));
		}

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnMap([[IGroupManager::class, $groups], [SetupController::class, $setup]]);

		$closures     = [];
		$initialState = $this->createMock(originalClassName: IInitialState::class);
		$initialState->method('provideLazyInitialState')->willReturnCallback(
			static function (string $key, \Closure $fn) use (&$closures): void {
				$closures[$key] = $fn;
			}
		);

		$controller = new DashboardController(
			request: $this->createMock(originalClassName: IRequest::class),
			dashboardPage: new DashboardPage(
				initialState: $initialState,
				appConfig: $this->createMock(originalClassName: IAppConfig::class),
				appManager: $this->createMock(originalClassName: IAppManager::class),
				setupStatus: new DashboardSetupStatus(userSession: $session, container: $container)
			),
			summaryService: $this->createMock(originalClassName: DashboardSummaryServiceInterface::class),
			userSession: $session,
			areas: $this->createMock(originalClassName: AdminAreaAuthorizerInterface::class)
		);
		$controller->page();

		return ['state' => $closures['setup_status'](), 'keys' => array_keys($closures)];

	}//end render()

	/**
	 * An administrator's page carries the status document.
	 *
	 * @return void
	 */
	public function testAnAdministratorsPageCarriesTheSetupStatus(): void {
		$document = ['version' => 1, 'completed' => true, 'steps' => ['welcome' => ['done' => true]]];
		$rendered = $this->render(isAdmin: true, status: new JSONResponse($document));

		$this->assertSame(expected: $document, actual: $rendered['state']);

	}//end testAnAdministratorsPageCarriesTheSetupStatus()

	/**
	 * Anyone else, and a page nobody is signed in on, carries null so the shell asks the endpoint.
	 *
	 * @return void
	 */
	public function testAnyoneElseCarriesNothing(): void {
		$this->assertNull(actual: $this->render(isAdmin: false, status: new JSONResponse(['version' => 1]))['state']);
		$this->assertNull(actual: $this->render(isAdmin: true, status: new JSONResponse(['version' => 1]), signedIn: false)['state']);

	}//end testAnyoneElseCarriesNothing()

	/**
	 * A failing status read never fails the page.
	 *
	 * @return void
	 */
	public function testAFailedReadCarriesNothing(): void {
		$this->assertNull(actual: $this->render(isAdmin: true, status: new JSONResponse(['message' => 'no'], 500))['state']);

	}//end testAFailedReadCarriesNothing()

	/**
	 * A setup controller that throws never fails the page either.
	 *
	 * @return void
	 */
	public function testAThrowingReadCarriesNothing(): void {
		$this->assertNull(actual: $this->render(isAdmin: true, status: null, throws: true)['state']);

	}//end testAThrowingReadCarriesNothing()
}//end class
