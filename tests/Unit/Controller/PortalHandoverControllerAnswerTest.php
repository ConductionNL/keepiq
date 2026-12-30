<?php

/**
 * Unit tests for how PortalHandoverController answers and refuses.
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

use DateTime;
use OCA\Keepiq\Controller\PortalHandoverController;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalRequestGate;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\PortalHandoverList;
use OCA\Keepiq\Service\Handover\PortalHandoverService;
use OCA\Keepiq\Service\Handover\RotationRequestService;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Answers are hardened, and refusals reveal as little as possible.
 */
#[AllowMockObjectsWithoutExpectations]
class PortalHandoverControllerAnswerTest extends TestCase {
	/**
	 * @var PortalRequestGate&MockObject
	 */
	private $gate;

	/**
	 * @var PortalHandoverList&MockObject
	 */
	private $list;

	/**
	 * @var PortalHandoverService&MockObject
	 */
	private $service;

	/**
	 * @var RotationRequestService&MockObject
	 */
	private $rotation;

	/**
	 * Build the controller over a gate that admits one subject.
	 *
	 * @return PortalHandoverController
	 */
	private function controller(): PortalHandoverController {
		$this->gate = $this->createMock(PortalRequestGate::class);
		$this->gate->method('admit')->willReturn(new PortalSubject('portal:a', 'org-1', 'high', 'Anna'));
		$this->list = $this->createMock(PortalHandoverList::class);
		$this->service = $this->createMock(PortalHandoverService::class);
		$this->rotation = $this->createMock(RotationRequestService::class);
		return new PortalHandoverController(
			$this->createStub(IRequest::class),
			$this->gate,
			$this->list,
			$this->service,
			$this->rotation,
			$this->createStub(LoggerInterface::class)
		);
	}//end controller()

	/**
	 * The list, the log and a confirm answer with the service result and no-store headers.
	 *
	 * @return void
	 */
	public function testAnswersAreHardened(): void {
		$controller = $this->controller();
		$this->list->method('list')->willReturn(['results' => []]);
		$this->list->method('log')->willReturn([['text' => 'x']]);
		$this->service->expects($this->once())->method('confirm')->with($this->anything(), 'i-1', true)->willReturn(['status' => 'confirmed']);

		$index = $controller->index('env-1');
		$this->assertSame(['results' => []], $index->getData());
		if (class_exists('OC') === true) {
			$this->assertSame('no-store, max-age=0', $index->getHeaders()['Cache-Control']);
			$this->assertSame('nosniff', $index->getHeaders()['X-Content-Type-Options']);
			$this->assertArrayNotHasKey('X-Keepiq-Sensitive', $index->getHeaders());
		}

		$this->assertSame(['results' => [['text' => 'x']]], $controller->log('i-1')->getData());
		$this->assertSame(['status' => 'confirmed'], $controller->confirm('i-1', 'true')->getData());
	}//end testAnswersAreHardened()

	/**
	 * A reveal is marked sensitive.
	 *
	 * @return void
	 */
	public function testARevealIsMarkedSensitive(): void {
		$controller = $this->controller();
		$this->service->method('reveal')->willReturn(['fields' => []]);

		$response = $controller->reveal('i-1');
		$this->assertSame(200, $response->getStatus());
		if (class_exists('OC') === true) {
			$this->assertSame('1', $response->getHeaders()['X-Keepiq-Sensitive']);
		}
	}//end testARevealIsMarkedSensitive()

	/**
	 * A rotation request answers with its reference and deadline.
	 *
	 * @return void
	 */
	public function testRotationAnswersWithTheReference(): void {
		$controller = $this->controller();
		$request = new RotationRequest();
		$request->setId('r-1');
		$request->setReference('RV-1');
		$request->setState('open');
		$request->setDeadlineAt(new DateTime('2026-12-20 10:00:00'));
		$this->rotation->expects($this->once())->method('create')
			->with($this->anything(), 'i-1', ['reason' => 'lost', 'urgency' => 'today', 'note' => 'n', 'notify' => ['portal:a']])
			->willReturn($request);

		$data = $controller->rotation('i-1', 'lost', 'today', 'n', ['portal:a'])->getData();
		$this->assertSame('RV-1', $data['reference']);
		$this->assertStringStartsWith('2026-12-20', $data['deadlineAt']);
	}//end testRotationAnswersWithTheReference()

	/**
	 * A throttled reveal is counted and answered with a bare 429.
	 *
	 * @return void
	 */
	public function testAThrottledRevealIsCounted(): void {
		$controller = $this->controller();
		$this->service->method('reveal')->willThrowException(new HandoverException(message: 'slow', status: 429, check: 'throttled'));
		$this->service->expects($this->once())->method('recordThrottledReveal')->with('i-1');

		$response = $controller->reveal('i-1');
		$this->assertSame(429, $response->getStatus());
		$this->assertSame(['message' => 'Too many requests'], $response->getData());
	}//end testAThrottledRevealIsCounted()

	/**
	 * A refused reveal with a subject context is recorded, and the answer is a bare not-found.
	 *
	 * @return void
	 */
	public function testARefusedRevealIsRecordedAndAnswersNotFound(): void {
		$controller = $this->controller();
		$context = ['subjectRef' => 'portal:a', 'clientOrganisationId' => 'org-1'];
		$this->service->method('reveal')->willThrowException(new HandoverException(message: 'secret detail', status: 404, check: 'expired', context: $context));
		$this->service->expects($this->once())->method('recordRefusedReveal')->with('i-1', $context, 'expired');

		$response = $controller->reveal('i-1');
		$this->assertSame(404, $response->getStatus());
		$this->assertSame(['message' => 'Not found'], $response->getData());
	}//end testARefusedRevealIsRecordedAndAnswersNotFound()

	/**
	 * A refused confirm without the statement says why with a 422; other refusals say nothing.
	 *
	 * @return void
	 */
	public function testUnprocessableAnswersKeepTheirMessage(): void {
		$controller = $this->controller();
		$this->service->method('confirm')->willThrowException(new HandoverException(message: 'Tick the statement first', status: 422, check: 'statement'));
		$this->service->expects($this->never())->method('recordRefusedReveal');

		$response = $controller->confirm('i-1', null);
		$this->assertSame(422, $response->getStatus());
		$this->assertSame(['message' => 'Tick the statement first'], $response->getData());
	}//end testUnprocessableAnswersKeepTheirMessage()
}//end class
