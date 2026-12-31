<?php

/**
 * Unit tests for HandoverRotationController.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\HandoverRotationController;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverPermission;
use OCA\Keepiq\Service\Handover\RotationApprovalService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The staff rotation endpoints.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverRotationControllerTest extends TestCase {
	/**
	 * @var RotationApprovalService&MockObject
	 */
	private $approval;

	/**
	 * Build the controller for a signed-in user, staff or not.
	 *
	 * @param boolean $staff Whether the user is handover staff
	 *
	 * @return HandoverRotationController
	 */
	private function controller(bool $staff = true): HandoverRotationController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('getDisplayName')->willReturn('Alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$permission = $this->createMock(HandoverPermission::class);
		$permission->method('isHandoverStaff')->willReturn($staff);
		$this->approval = $this->createMock(RotationApprovalService::class);
		return new HandoverRotationController($this->createStub(IRequest::class), $session, $permission, $this->approval);
	}//end controller()

	/**
	 * Non-staff get a not-found.
	 *
	 * @return void
	 */
	public function testNonStaffGetsNotFound(): void {
		$controller = $this->controller(false);
		$this->approval->expects($this->never())->method('listOpen');

		$this->assertSame(404, $controller->index()->getStatus());
		$this->assertSame('staff', $controller->show('r-1')->getData()['check']);
	}//end testNonStaffGetsNotFound()

	/**
	 * Staff see the open list and the detail.
	 *
	 * @return void
	 */
	public function testIndexAndShow(): void {
		$controller = $this->controller();
		$this->approval->method('listOpen')->willReturn([['id' => 'r-1']]);
		$this->approval->method('detail')->willReturn(['id' => 'r-1']);

		$this->assertSame(['results' => [['id' => 'r-1']]], $controller->index()->getData());
		$this->assertSame(['id' => 'r-1'], $controller->show('r-1')->getData());
	}//end testIndexAndShow()

	/**
	 * Each step marks the request as the acting user and answers with the fresh detail.
	 *
	 * @return void
	 */
	public function testStepsActAsTheUser(): void {
		$controller = $this->controller();
		$this->approval->expects($this->once())->method('markVault')->with('r-1', 'alice');
		$this->approval->expects($this->once())->method('markTarget')->with('r-1', 'alice');
		$this->approval->expects($this->once())->method('skipSteps')->with('r-1', 'alice');
		$this->approval->expects($this->once())->method('decline')->with('r-1', 'alice', 'Alice', 'no');
		$this->approval->method('detail')->willReturn(['state' => 'x']);

		foreach ([$controller->vault('r-1'), $controller->target('r-1'), $controller->skip('r-1'), $controller->decline('r-1', 'no')] as $response) {
			$this->assertSame(200, $response->getStatus());
			$this->assertSame(['state' => 'x'], $response->getData());
		}
	}//end testStepsActAsTheUser()

	/**
	 * A refused step answers with the refusal.
	 *
	 * @return void
	 */
	public function testARefusedStepAnswersWithTheRefusal(): void {
		$controller = $this->controller();
		$this->approval->method('markVault')->willThrowException(new HandoverException(message: 'Write a new version first', status: 409, check: 'vault_step'));

		$response = $controller->vault('r-1');
		$this->assertSame(409, $response->getStatus());
		$this->assertSame('vault_step', $response->getData()['check']);
	}//end testARefusedStepAnswersWithTheRefusal()
}//end class
