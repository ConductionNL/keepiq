<?php

/**
 * Unit tests for EnvironmentLoginRequestController.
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

use InvalidArgumentException;
use OCA\Keepiq\Controller\EnvironmentLoginRequestController;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\EnvironmentLoginRequest;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Staff ask for a client environment login: refusals carry their own status.
 */
#[AllowMockObjectsWithoutExpectations]
class EnvironmentLoginRequestControllerTest extends TestCase {
	/**
	 * @var EnvironmentLoginRequest&MockObject
	 */
	private $requests;

	/**
	 * Build the controller for a signed-in user or nobody.
	 *
	 * @param boolean $signedIn Whether a user is signed in
	 *
	 * @return EnvironmentLoginRequestController
	 */
	private function controller(bool $signedIn = true): EnvironmentLoginRequestController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn === true ? $user : null);
		$this->requests = $this->createMock(EnvironmentLoginRequest::class);
		return new EnvironmentLoginRequestController($this->createStub(IRequest::class), $session, $this->requests);
	}//end controller()

	/**
	 * Nobody signed in gets a not-found.
	 *
	 * @return void
	 */
	public function testNobodySignedInGetsNotFound(): void {
		$response = $this->controller(false)->create('org-1');

		$this->assertSame(404, $response->getStatus());
		$this->assertSame('staff', $response->getData()['check']);
	}//end testNobodySignedInGetsNotFound()

	/**
	 * A created request is answered with 201 and its JSON.
	 *
	 * @return void
	 */
	public function testACreatedRequestIsAnswered(): void {
		$controller = $this->controller();
		$created = new SecretRequest();
		$created->setId('q-1');
		$this->requests->method('create')->willReturnMap([['alice', 'org-1', 'env-1', $created]]);

		$response = $controller->create('org-1', 'env-1');
		$this->assertSame(201, $response->getStatus());
		$this->assertSame('q-1', $response->getData()['id']);
	}//end testACreatedRequestIsAnswered()

	/**
	 * A handover refusal and an argument refusal answer with their own statuses.
	 *
	 * @return void
	 */
	public function testRefusalsKeepTheirStatus(): void {
		$controller = $this->controller();
		$this->requests->method('create')->willReturnCallback(
			function (string $staffUid, string $clientOrganisationId): never {
				match ($clientOrganisationId) {
					'handover' => throw new HandoverException(message: 'No', status: 409, check: 'dup'),
					'locked' => throw new InvalidArgumentException('Locked', 423),
					default => throw new InvalidArgumentException('Odd', 7),
				};
			}
		);

		$handover = $controller->create('handover');
		$this->assertSame(409, $handover->getStatus());
		$this->assertSame('dup', $handover->getData()['check']);
		$this->assertSame(423, $controller->create('locked')->getStatus());
		$this->assertSame(400, $controller->create('odd')->getStatus());
	}//end testRefusalsKeepTheirStatus()
}//end class
