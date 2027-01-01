<?php

/**
 * Unit tests for PortalHandoverController: one 404 for every refusal, no
 * check named to the caller, no-store and an empty content security policy
 * on every answer, and the audit of refused and throttled reveals.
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

use OCA\Keepiq\Controller\PortalHandoverController;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalRequestGate;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\PortalHandoverList;
use OCA\Keepiq\Service\Handover\PortalHandoverService;
use OCA\Keepiq\Service\Handover\RotationRequestService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

/**
 * The portal endpoints' answers.
 */
#[AllowMockObjectsWithoutExpectations]
class PortalHandoverControllerTest extends TestCase {
	private const ITEM = '5b0c8f3e-7a1d-4c2e-9f00-1234567890ab';

	/**
	 * The gate.
	 *
	 * @var PortalRequestGate&MockObject
	 */
	private PortalRequestGate $gate;

	/**
	 * The service.
	 *
	 * @var PortalHandoverService&MockObject
	 */
	private PortalHandoverService $service;

	/**
	 * The list.
	 *
	 * @var PortalHandoverList&MockObject
	 */
	private PortalHandoverList $list;

	/**
	 * Set up the mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->gate    = $this->createMock(PortalRequestGate::class);
		$this->service = $this->createMock(PortalHandoverService::class);
		$this->list    = $this->createMock(PortalHandoverList::class);
	}//end setUp()

	/**
	 * The controller.
	 *
	 * @return PortalHandoverController
	 */
	private function controller(): PortalHandoverController {
		return new PortalHandoverController(
			request: $this->createStub(IRequest::class),
			gate: $this->gate,
			list: $this->list,
			service: $this->service,
			rotation: $this->createStub(RotationRequestService::class),
			logger: $this->createStub(LoggerInterface::class),
		);
	}//end controller()

	/**
	 * An admitted subject.
	 *
	 * @return PortalSubject
	 */
	private function subject(): PortalSubject {
		return new PortalSubject(subjectRef: 'portal:fatima', clientOrganisationId: 'client-zuiddrecht', trust: 'substantial', name: 'Fatima el Idrissi');
	}//end subject()

	/**
	 * A reveal answers the fields once, with no-store and a policy that allows nothing.
	 *
	 * @return void
	 */
	public function testARevealAnswersTheFieldsWithNoStore(): void {
		$this->gate->method('admit')->willReturn($this->subject());
		$this->service->expects($this->once())->method('reveal')->with($this->subject(), self::ITEM)->willReturn(
			['fields' => [['label' => 'API-sleutel', 'value' => 'sk-live']], 'shownAt' => '2026-12-12T09:48:12+00:00', 'hideAfterSeconds' => 60]
		);

		$response = $this->controller()->reveal(itemId: self::ITEM);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame(60, $response->getData()['hideAfterSeconds']);
		$this->assertHardened(response: $response);
	}//end testARevealAnswersTheFieldsWithNoStore()

	/**
	 * Another client's item answers the same 404 as a missing one, naming no check.
	 *
	 * @return void
	 */
	public function testAnotherClientsItemIsNotFound(): void {
		$this->gate->method('admit')->willReturn($this->subject());
		$this->service->method('reveal')->willThrowException(new HandoverException(message: 'Not found', check: 'scope'));
		$foreign = $this->controller()->reveal(itemId: self::ITEM);

		$this->service = $this->createMock(PortalHandoverService::class);
		$this->service->method('reveal')->willThrowException(new HandoverException(message: 'Not found', check: 'item'));
		$missing = $this->controller()->reveal(itemId: 'does-not-exist');

		$this->assertSame(404, $foreign->getStatus());
		$this->assertSame($missing->getData(), $foreign->getData());
		$this->assertSame(['message' => 'Not found'], $foreign->getData());
		$this->assertHardened(response: $foreign);
	}//end testAnotherClientsItemIsNotFound()

	/**
	 * A reveal refused by trust is audited on the item with the failed check.
	 *
	 * @return void
	 */
	public function testARefusedRevealIsAudited(): void {
		$context = ['subjectRef' => 'portal:fatima', 'clientOrganisationId' => 'client-zuiddrecht'];
		$this->gate->method('admit')->willThrowException(new HandoverException(message: 'Not found', check: 'trust', context: $context));
		$this->service->expects($this->once())->method('recordRefusedReveal')->with(self::ITEM, $context, 'trust');
		$this->service->expects($this->never())->method('reveal');

		$this->assertSame(404, $this->controller()->reveal(itemId: self::ITEM)->getStatus());
	}//end testARefusedRevealIsAudited()

	/**
	 * A throttled reveal answers 429 and is recorded on the item.
	 *
	 * @return void
	 */
	public function testAThrottledRevealAnswers429(): void {
		$this->gate->method('admit')->willThrowException(new HandoverException(message: 'Too many requests', status: 429, check: 'throttled'));
		$this->service->expects($this->once())->method('recordThrottledReveal')->with(self::ITEM);

		$response = $this->controller()->reveal(itemId: self::ITEM);
		$this->assertSame(429, $response->getStatus());
		$this->assertHardened(response: $response);
	}//end testAThrottledRevealAnswers429()

	/**
	 * A list answers rows and the gate is asked for the list action.
	 *
	 * @return void
	 */
	public function testTheListAsksTheGateForTheListAction(): void {
		$this->gate->expects($this->once())->method('admit')->with($this->anything(), PortalRequestGate::ACTION_LIST)->willReturn($this->subject());
		$this->list->method('list')->willReturn(['summary' => ['sent' => 2], 'results' => []]);

		$response = $this->controller()->index(environmentRef: 'zuiddrecht.conduction.cloud');
		$this->assertSame(['summary' => ['sent' => 2], 'results' => []], $response->getData());
		$this->assertHardened(response: $response);
	}//end testTheListAsksTheGateForTheListAction()

	/**
	 * A confirm without the statement answers 422 to an admitted recipient.
	 *
	 * @return void
	 */
	public function testAConfirmWithoutTheStatement(): void {
		$this->gate->method('admit')->willReturn($this->subject());
		$this->service->expects($this->once())->method('confirm')->with($this->subject(), self::ITEM, false)->willThrowException(
			new HandoverException(message: 'Tick the statement first', status: 422, check: 'statement')
		);

		$response = $this->controller()->confirm(itemId: self::ITEM, statement: false);
		$this->assertSame(422, $response->getStatus());
		$this->assertArrayNotHasKey('check', $response->getData());
	}//end testAConfirmWithoutTheStatement()

	/**
	 * No caching, no referrer, and a policy that allows no script.
	 *
	 * @param JSONResponse $response The answer
	 *
	 * @return void
	 */
	private function assertHardened(JSONResponse $response): void {
		$headers = (new ReflectionProperty(Response::class, 'headers'))->getValue($response);
		$this->assertStringContainsString('no-store', (string)$headers['Cache-Control']);
		$this->assertSame('no-referrer', $headers['Referrer-Policy'] ?? null);
		$policy = $response->getContentSecurityPolicy()->buildPolicy();
		$this->assertStringContainsString("default-src 'none'", $policy);
		$this->assertStringNotContainsString('unsafe-inline', $policy);
		$this->assertStringNotContainsString('unsafe-eval', $policy);
	}//end assertHardened()
}//end class
