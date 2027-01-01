<?php

/**
 * Tests for PassworkSyncAdminController.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\PassworkSyncAdminController;
use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Service\Passwork\PassworkSyncSettings;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A refused save answers its status and check; stop passes the acting admin.
 */
#[CoversClass(PassworkSyncAdminController::class)]
#[UsesClass(PassworkSyncException::class)]
#[AllowMockObjectsWithoutExpectations]
class PassworkSyncAdminControllerTest extends TestCase {
	/**
	 * The controller over a mocked settings service, acting as admin.
	 *
	 * @param PassworkSyncSettings $settings The settings
	 *
	 * @return PassworkSyncAdminController
	 */
	private function controller(PassworkSyncSettings $settings): PassworkSyncAdminController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new PassworkSyncAdminController(request: $this->createStub(IRequest::class), userSession: $session, settings: $settings);
	}//end controller()

	/**
	 * A refused owner list answers 400 with the check, and no state.
	 *
	 * @return void
	 */
	public function testARefusedSaveAnswersItsStatus(): void {
		$settings = $this->createMock(PassworkSyncSettings::class);
		$settings->method('updateOwners')->willThrowException(new PassworkSyncException(message: 'Unknown user: mallory', check: 'owners'));
		$settings->expects($this->never())->method('state');

		$response = $this->controller(settings: $settings)->update(owners: ['mallory']);

		$this->assertSame(400, $response->getStatus());
		$this->assertSame(['message' => 'Unknown user: mallory', 'check' => 'owners'], $response->getData());
	}//end testARefusedSaveAnswersItsStatus()

	/**
	 * A save and a stop answer the new state; stop names the acting admin.
	 *
	 * @return void
	 */
	public function testSaveAndStopAnswerTheState(): void {
		$state = ['owners' => ['alice'], 'stopped' => true, 'stoppedAt' => 'x', 'stoppedBy' => 'admin'];
		$settings = $this->createMock(PassworkSyncSettings::class);
		$settings->method('state')->willReturn($state);
		$settings->expects($this->once())->method('updateOwners')->with(['alice']);
		$settings->expects($this->once())->method('stop')->with('admin');
		$controller = $this->controller(settings: $settings);

		$this->assertSame($state, $controller->update(owners: ['alice'])->getData());
		$this->assertSame($state, $controller->stop()->getData());
		$this->assertSame($state, $controller->show()->getData());
	}//end testSaveAndStopAnswerTheState()
}//end class
