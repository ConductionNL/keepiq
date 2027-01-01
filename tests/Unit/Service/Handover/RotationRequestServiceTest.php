<?php

/**
 * Unit tests for RotationRequestService.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Handover\ClientSupportTermsRequestedEvent;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Kernel\Contracts\RotationPolicyServiceInterface;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\ClientDirectory;
use OCA\Keepiq\Service\Handover\HandoverAudit;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCA\Keepiq\Service\Handover\RotationAlerts;
use OCA\Keepiq\Service\Handover\RotationRequestService;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A client's rotation request on a handed-over item.
 */
#[AllowMockObjectsWithoutExpectations]
class RotationRequestServiceTest extends TestCase {
	/**
	 * @var RotationRequestMapper&MockObject
	 */
	private $requests;

	/**
	 * @var HandoverItemMapper&MockObject
	 */
	private $items;

	/**
	 * @var PortalItemScope&MockObject
	 */
	private $scope;

	/**
	 * @var ClientDirectory&MockObject
	 */
	private $directory;

	/**
	 * @var IEventDispatcher&MockObject
	 */
	private $dispatcher;

	/**
	 * @var RotationPolicyServiceInterface&MockObject
	 */
	private $rotation;

	/**
	 * @var HandoverAudit&MockObject
	 */
	private $audit;

	/**
	 * @var RotationAlerts&MockObject
	 */
	private $alerts;

	/**
	 * Build the service with mocked collaborators.
	 *
	 * @return RotationRequestService
	 */
	private function service(): RotationRequestService {
		$this->requests = $this->createMock(RotationRequestMapper::class);
		$this->items = $this->createMock(HandoverItemMapper::class);
		$this->scope = $this->createMock(PortalItemScope::class);
		$this->directory = $this->createMock(ClientDirectory::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->rotation = $this->createMock(RotationPolicyServiceInterface::class);
		$this->audit = $this->createMock(HandoverAudit::class);
		$this->alerts = $this->createMock(RotationAlerts::class);
		return new RotationRequestService($this->requests, $this->items, $this->scope, $this->directory, $this->dispatcher, $this->rotation, $this->audit, $this->alerts);
	}//end service()

	/**
	 * The portal subject asking.
	 *
	 * @return PortalSubject
	 */
	private function subject(): PortalSubject {
		return new PortalSubject('portal:a', 'org-1', 'high', 'Anna');
	}//end subject()

	/**
	 * Make the scope return an item in a status on a handover that allows rotation.
	 *
	 * @param string $status The item status
	 * @param boolean $rotation Whether rotation is allowed
	 *
	 * @return HandoverItem
	 */
	private function scoped(string $status, bool $rotation = true): HandoverItem {
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setSecretId('s-1');
		$item->setStatus($status);
		$handover = new Handover();
		$handover->setId('h-1');
		$handover->setRotationAllowed($rotation);
		$this->scope->method('find')->willReturn([$item, $handover]);
		return $item;
	}//end scoped()

	/**
	 * A shown item with an incident reason creates a flagged, audited, alerted request.
	 *
	 * @return void
	 */
	public function testCreateOpensAnIncidentRequest(): void {
		$service = $this->service();
		$this->scoped(HandoverStatus::SHOWN);
		$this->directory->method('administrators')->willReturn(['portal:a' => ['name' => 'Anna']]);
		$this->requests->method('countWithPrefix')->willReturn(6);
		$this->items->expects($this->once())->method('updateWhereStatus')
			->with('i-1', [HandoverStatus::SHOWN], ['status' => HandoverStatus::ROTATION_REQUESTED, 'status_before' => HandoverStatus::SHOWN])
			->willReturn(1);
		$this->requests->expects($this->once())->method('insert');
		$this->rotation->expects($this->once())->method('flag')->with('s-1', 'client_requested');
		$audited = [];
		$this->audit->expects($this->once())->method('item')
			->willReturnCallback(function (string $eventType, $handed, array $actor, array $extra = []) use (&$audited): void {
				$audited = [$eventType, $actor, $extra];
			});
		$this->alerts->expects($this->once())->method('requested');

		$request = $service->create($this->subject(), 'i-1', ['reason' => 'suspected_misuse', 'urgency' => 'today', 'note' => ' hi ']);

		$this->assertTrue($request->getIncident());
		$this->assertSame('open', $request->getState());
		$this->assertSame('hi', $request->getNote());
		$this->assertSame('RV-' . date('Y') . '-007', $request->getReference());
		$this->assertSame('[{"subjectRef":"portal:a","name":"Anna"}]', $request->getNotify());

		$this->assertSame(AuditEventTypes::ROTATION_REQUEST_CREATED, $audited[0]);
		$this->assertSame(
			[
				'requestId' => $request->getId(),
				'reference' => $request->getReference(),
				'reason' => 'suspected_misuse',
				'urgency' => 'today',
				'incident' => true,
				'notifyNames' => ['Anna'],
			],
			$audited[2]
		);
	}//end testCreateOpensAnIncidentRequest()

	/**
	 * A support-terms listener sets the deadline, and a failing one sets none.
	 *
	 * @return void
	 */
	public function testSupportTermsSetTheDeadlineAndFailSoft(): void {
		$service = $this->service();
		$this->scoped(HandoverStatus::SHOWN);
		$this->directory->method('administrators')->willReturn(['portal:a' => ['name' => 'Anna']]);
		$this->items->method('updateWhereStatus')->willReturn(1);
		$calls = 0;
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(
			function (ClientSupportTermsRequestedEvent $event) use (&$calls): void {
				$calls++;
				if ($calls === 1) {
					$event->answer('2026-12-20T10:00:00+00:00', 'Gold');
					return;
				}

				throw new RuntimeException('listener down');
			}
		);

		$first = $service->create($this->subject(), 'i-1', ['reason' => 'periodic', 'urgency' => 'today']);
		$this->assertSame('Gold', $first->getAgreementLabel());
		$this->assertSame('2026-12-20', $first->getDeadlineAt()->format('Y-m-d'));

		$second = $service->create($this->subject(), 'i-1', ['reason' => 'periodic', 'urgency' => 'today']);
		$this->assertNull($second->getDeadlineAt());
	}//end testSupportTermsSetTheDeadlineAndFailSoft()

	/**
	 * A bad reason or urgency is a 422, and an item that cannot be rotated is a not-found.
	 *
	 * @return void
	 */
	public function testCreateRefusesBadChoicesAndIneligibleItems(): void {
		$service = $this->service();
		$this->scoped(HandoverStatus::SENT);
		foreach ([['reason' => 'nope', 'urgency' => 'today'], ['reason' => 'lost', 'urgency' => 'later']] as $input) {
			try {
				$service->create($this->subject(), 'i-1', $input);
				$this->fail('Expected a choice refusal.');
			} catch (HandoverException $exception) {
				$this->assertSame(422, $exception->getStatus());
			}
		}

		try {
			$service->create($this->subject(), 'i-1', ['reason' => 'lost', 'urgency' => 'today']);
			$this->fail('Expected an eligibility refusal.');
		} catch (HandoverException $exception) {
			$this->assertSame('eligibility', $exception->getCheck());
		}
	}//end testCreateRefusesBadChoicesAndIneligibleItems()

	/**
	 * Naming someone who is not a client administrator is refused, and a lost race is a not-found.
	 *
	 * @return void
	 */
	public function testCreateRefusesUnknownNotifyAndLostRace(): void {
		$service = $this->service();
		$this->scoped(HandoverStatus::SHOWN);
		$this->directory->method('administrators')->willReturn(['portal:a' => ['name' => 'Anna']]);
		$this->items->method('updateWhereStatus')->willReturn(0);

		try {
			$service->create($this->subject(), 'i-1', ['reason' => 'lost', 'urgency' => 'today', 'notify' => ['portal:zzz']]);
			$this->fail('Expected a notify refusal.');
		} catch (HandoverException $exception) {
			$this->assertSame('notify', $exception->getCheck());
		}

		try {
			$service->create($this->subject(), 'i-1', ['reason' => 'lost', 'urgency' => 'today']);
			$this->fail('Expected a race refusal.');
		} catch (HandoverException $exception) {
			$this->assertSame('race', $exception->getCheck());
		}
	}//end testCreateRefusesUnknownNotifyAndLostRace()

	/**
	 * A second request on an item with an open one is added to it, not duplicated.
	 *
	 * @return void
	 */
	public function testSecondRequestIsAddedToTheOpenOne(): void {
		$service = $this->service();
		$this->scoped(HandoverStatus::ROTATION_REQUESTED);
		$open = new RotationRequest();
		$open->setId('r-1');
		$open->setReference('RV-1');
		$this->requests->method('findOpenByItemIds')->willReturn([$open], []);
		$this->requests->expects($this->never())->method('insert');
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::ROTATION_REQUEST_ADDED);

		$this->assertSame($open, $service->create($this->subject(), 'i-1', ['reason' => 'lost', 'urgency' => 'today']));

		$this->expectException(HandoverException::class);
		$service->create($this->subject(), 'i-1', ['reason' => 'lost', 'urgency' => 'today']);
	}//end testSecondRequestIsAddedToTheOpenOne()

	/**
	 * Confirming the follow-up closes the request, replaces the item and reports progress.
	 *
	 * @return void
	 */
	public function testFollowUpConfirmationClosesTheRequest(): void {
		$service = $this->service();
		$request = new RotationRequest();
		$request->setId('r-1');
		$request->setItemId('i-1');
		$request->setReference('RV-1');
		$request->setReason('lost');
		$this->requests->method('findHandedOverByFollowUp')->willReturnOnConsecutiveCalls($request, null);
		$this->requests->expects($this->once())->method('update');
		$now = new DateTime('2026-12-17 10:00:00');
		$this->items->expects($this->once())->method('updateWhereStatus')
			->with('i-1', [HandoverStatus::ROTATION_REQUESTED], ['status' => HandoverStatus::CONFIRMED, 'replaced_at' => $now, 'status_before' => null]);
		$this->scope->method('load')->willReturn([new HandoverItem(), new Handover()]);
		$audited = [];
		$this->audit->expects($this->exactly(2))->method('item')
			->willReturnCallback(function (string $eventType, $handed, array $actor, array $extra = []) use (&$audited): void {
				$audited[] = [$eventType, $actor, $extra];
			});
		$this->alerts->expects($this->once())->method('progress');

		$followUp = new Handover();
		$followUp->setId('h-2');
		$closed = $service->closeOnFollowUpConfirmed($followUp, $now);
		$this->assertSame('closed', $closed->getState());
		$this->assertSame($now, $closed->getClosedAt());
		$system = ['kind' => HandoverAudit::ACTOR_SYSTEM, 'name' => ''];
		$this->assertSame(
			[
				[AuditEventTypes::ROTATION_REQUEST_CLOSED, $system, ['requestId' => 'r-1', 'reference' => 'RV-1', 'reason' => 'lost']],
				[AuditEventTypes::HANDOVER_ITEM_REPLACED, $system, ['reference' => 'RV-1']],
			],
			$audited
		);
		$this->assertNull($service->closeOnFollowUpConfirmed($followUp, new DateTime()));
	}//end testFollowUpConfirmationClosesTheRequest()
}//end class
