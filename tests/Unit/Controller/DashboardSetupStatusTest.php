<?php

/**
 * DashboardSetupStatus: the setup status document a page carries for a full administrator.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\DashboardSetupStatus;
use OCA\Keepiq\Controller\SetupController;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Only a full administrator gets the document; everyone else, and any failure, gets null.
 */
class DashboardSetupStatusTest extends TestCase {

	/**
	 * A session whose user has the given id, or no user.
	 *
	 * @param string|null $uid The user id, or null for no user
	 *
	 * @return IUserSession
	 */
	private function session(?string $uid): IUserSession {
		$session = $this->createMock(originalClassName: IUserSession::class);
		if ($uid === null) {
			$session->method('getUser')->willReturn(null);
			return $session;
		}

		$user = $this->createMock(originalClassName: IUser::class);
		$user->method('getUID')->willReturn($uid);
		$session->method('getUser')->willReturn($user);

		return $session;
	}//end session()

	/**
	 * A container that resolves the group manager and the setup controller.
	 *
	 * @param bool         $isAdmin  Whether the group manager calls the user an admin
	 * @param JSONResponse $response The setup controller's answer
	 *
	 * @return ContainerInterface
	 */
	private function container(bool $isAdmin, JSONResponse $response): ContainerInterface {
		$groups = $this->createMock(originalClassName: IGroupManager::class);
		$groups->method('isAdmin')->willReturn($isAdmin);
		$setup = $this->createMock(originalClassName: SetupController::class);
		$setup->method('status')->willReturn($response);

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturnMap(
			[
				[IGroupManager::class, $groups],
				[SetupController::class, $setup],
			]
		);

		return $container;
	}//end container()

	/**
	 * Without a container the status is not available and the payload is null.
	 *
	 * @return void
	 */
	public function testWithoutAContainerNothingIsAvailable(): void {
		$status = new DashboardSetupStatus(userSession: $this->session(uid: 'admin'));

		self::assertFalse(condition: $status->available());
		self::assertNull(actual: $status->payload());
	}//end testWithoutAContainerNothingIsAvailable()

	/**
	 * A container makes the status available.
	 *
	 * @return void
	 */
	public function testAContainerMakesTheStatusAvailable(): void {
		$status = new DashboardSetupStatus(
			userSession: $this->session(uid: 'admin'),
			container: $this->container(isAdmin: true, response: new JSONResponse(data: ['ready' => true]))
		);

		self::assertTrue(condition: $status->available());
	}//end testAContainerMakesTheStatusAvailable()

	/**
	 * A full administrator gets the document the endpoint answers.
	 *
	 * @return void
	 */
	public function testAnAdministratorGetsTheDocument(): void {
		$status = new DashboardSetupStatus(
			userSession: $this->session(uid: 'admin'),
			container: $this->container(isAdmin: true, response: new JSONResponse(data: ['ready' => true, 'steps' => ['ca']]))
		);

		self::assertSame(expected: ['ready' => true, 'steps' => ['ca']], actual: $status->payload());
	}//end testAnAdministratorGetsTheDocument()

	/**
	 * Anyone who is not a full administrator is left to ask the endpoint.
	 *
	 * @return void
	 */
	public function testANonAdministratorGetsNull(): void {
		$status = new DashboardSetupStatus(
			userSession: $this->session(uid: 'alice'),
			container: $this->container(isAdmin: false, response: new JSONResponse(data: ['ready' => true]))
		);

		self::assertNull(actual: $status->payload());
	}//end testANonAdministratorGetsNull()

	/**
	 * A page with no signed-in user gets null.
	 *
	 * @return void
	 */
	public function testNoUserGetsNull(): void {
		$status = new DashboardSetupStatus(
			userSession: $this->session(uid: null),
			container: $this->container(isAdmin: true, response: new JSONResponse(data: ['ready' => true]))
		);

		self::assertNull(actual: $status->payload());
	}//end testNoUserGetsNull()

	/**
	 * An answer that is not a 200 yields null, not the error body.
	 *
	 * @return void
	 */
	public function testAnErrorAnswerGetsNull(): void {
		$status = new DashboardSetupStatus(
			userSession: $this->session(uid: 'admin'),
			container: $this->container(isAdmin: true, response: new JSONResponse(data: ['message' => 'no'], statusCode: Http::STATUS_FORBIDDEN))
		);

		self::assertNull(actual: $status->payload());
	}//end testAnErrorAnswerGetsNull()

	/**
	 * A failure while reading the status yields null so the page never fails on it.
	 *
	 * @return void
	 */
	public function testAFailureGetsNull(): void {
		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException(message: 'unavailable'));
		$status = new DashboardSetupStatus(userSession: $this->session(uid: 'admin'), container: $container);

		self::assertNull(actual: $status->payload());
	}//end testAFailureGetsNull()
}//end class
