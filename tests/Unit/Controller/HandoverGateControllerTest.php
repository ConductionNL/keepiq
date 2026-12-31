<?php

/**
 * Unit tests for HandoverGateController.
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

use OCA\Keepiq\Controller\HandoverGateController;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The admin gate for client handovers: every change is audited, a refusal lists what is open.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverGateControllerTest extends TestCase {
	/**
	 * @var HandoverSettings&MockObject
	 */
	private $settings;

	/**
	 * @var IEventDispatcher&MockObject
	 */
	private $dispatcher;

	/**
	 * Build the controller for the admin "root".
	 *
	 * @return HandoverGateController
	 */
	private function controller(): HandoverGateController {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('root');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$this->settings = $this->createMock(HandoverSettings::class);
		$this->settings->method('gate')->willReturn(['enabled' => false, 'openItems' => ['evidence']]);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		return new HandoverGateController($this->createStub(IRequest::class), $session, $this->settings, new AuditEventFactory(), $this->dispatcher);
	}//end controller()

	/**
	 * The gate is shown as the settings report it.
	 *
	 * @return void
	 */
	public function testShowReturnsTheGate(): void {
		$this->assertSame(['enabled' => false, 'openItems' => ['evidence']], $this->controller()->show()->getData());
	}//end testShowReturnsTheGate()

	/**
	 * Each change is applied and audited with the acting admin.
	 *
	 * @return void
	 */
	public function testChangesAreAppliedAndAudited(): void {
		$controller = $this->controller();
		$this->settings->expects($this->once())->method('update')->with(['staff'], 'high');
		$this->settings->expects($this->once())->method('recordEvidence')->with('dpia', 'https://x', 'n', 'root');
		$this->settings->expects($this->once())->method('clearEvidence')->with('dpia');
		$this->settings->expects($this->once())->method('recordAcceptance')->with('Bob', 'ok', 'root');
		$this->settings->expects($this->once())->method('enable');
		$this->settings->expects($this->once())->method('disable');
		$events = [];
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(
			function (AuditEvent $event) use (&$events): void {
				$events[] = $event;
			}
		);

		$controller->update(['staff'], 'high');
		$controller->evidence('dpia', 'https://x', 'n');
		$controller->clearEvidence('dpia');
		$controller->acceptance('Bob', 'ok');
		$controller->enable();
		$response = $controller->disable();

		$this->assertSame(['enabled' => false, 'openItems' => ['evidence']], $response->getData());
		$this->assertCount(6, $events);
		$this->assertSame(AuditEventTypes::HANDOVER_GATE_CHANGED, $events[0]->getEventType());
		$this->assertSame('root', $events[0]->getActorId());
		$this->assertSame('settings', $events[0]->getMetadata()['change']);
		$this->assertSame('dpia', $events[1]->getMetadata()['gateItem']);
	}//end testChangesAreAppliedAndAudited()

	/**
	 * A refused change answers with its status and the open items, and is not audited.
	 *
	 * @return void
	 */
	public function testARefusalListsTheOpenItems(): void {
		$controller = $this->controller();
		$this->settings->method('enable')->willThrowException(new HandoverException(message: 'Gate not met', status: 409, check: 'gate'));
		$this->dispatcher->expects($this->never())->method('dispatchTyped');

		$response = $controller->enable();
		$this->assertSame(409, $response->getStatus());
		$this->assertSame(['evidence'], $response->getData()['openItems']);
		$this->assertSame('gate', $response->getData()['check']);
	}//end testARefusalListsTheOpenItems()

	/**
	 * Each change names what it changed in its audit event, and enable and disable carry the resulting switch.
	 *
	 * @return void
	 */
	public function testEveryChangeNamesItselfInTheAuditEvent(): void {
		$controller = $this->controller();
		$events = [];
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(
			function (AuditEvent $event) use (&$events): void {
				$events[] = $event->getMetadata();
			}
		);

		$controller->evidence('dpia', 'https://x', 'n');
		$controller->clearEvidence('pentest');
		$controller->acceptance('Bob', 'ok');
		$controller->enable();
		$controller->disable();

		$this->assertSame(['evidence', 'evidence_cleared', 'acceptance', 'enabled', 'disabled'], array_column($events, 'change'));
		$this->assertSame('dpia', $events[0]['gateItem']);
		$this->assertSame('pentest', $events[1]['gateItem']);
		$this->assertArrayNotHasKey('gateItem', $events[2]);
		$this->assertFalse($events[4]['enabled']);
	}//end testEveryChangeNamesItselfInTheAuditEvent()

	/**
	 * A refused evidence change keeps its 400 status and is not audited.
	 *
	 * @return void
	 */
	public function testARefusedEvidenceChangeKeepsItsStatus(): void {
		$controller = $this->controller();
		$this->settings->method('recordEvidence')->willThrowException(new HandoverException(message: 'Unknown item', status: 400, check: 'item'));
		$this->dispatcher->expects($this->never())->method('dispatchTyped');

		$response = $controller->evidence('nope', '', '');

		$this->assertSame(400, $response->getStatus());
		$this->assertSame('Unknown item', $response->getData()['message']);
		$this->assertSame('item', $response->getData()['check']);
	}//end testARefusedEvidenceChangeKeepsItsStatus()

	/**
	 * A failing audit dispatch never undoes the change.
	 *
	 * @return void
	 */
	public function testAuditFailureIsFailSoft(): void {
		$controller = $this->controller();
		$this->dispatcher->method('dispatchTyped')->willThrowException(new RuntimeException('down'));

		$this->assertSame(200, $controller->disable()->getStatus());
	}//end testAuditFailureIsFailSoft()
}//end class
