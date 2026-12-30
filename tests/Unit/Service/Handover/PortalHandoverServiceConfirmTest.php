<?php

/**
 * Unit tests for the confirm and refusal-record paths of PortalHandoverService.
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

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\HandedItem;
use OCA\Keepiq\Service\Handover\HandoverAudit;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverSealer;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCA\Keepiq\Service\Handover\PortalHandoverService;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use OCA\Keepiq\Service\Handover\RotationRequestService;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Confirming receipt and recording a refused or throttled reveal.
 */
#[AllowMockObjectsWithoutExpectations]
class PortalHandoverServiceConfirmTest extends TestCase {
	/**
	 * @var PortalItemScope&MockObject
	 */
	private $scope;

	/**
	 * @var HandoverItemMapper&MockObject
	 */
	private $items;

	/**
	 * @var HandoverAudit&MockObject
	 */
	private $audit;

	/**
	 * @var HandoverNotices&MockObject
	 */
	private $notices;

	/**
	 * @var RotationRequestService&MockObject
	 */
	private $rotation;

	/**
	 * Build the service with mocked collaborators.
	 *
	 * @return PortalHandoverService
	 */
	private function service(): PortalHandoverService {
		$this->scope = $this->createMock(PortalItemScope::class);
		$this->items = $this->createMock(HandoverItemMapper::class);
		$this->audit = $this->createMock(HandoverAudit::class);
		$this->notices = $this->createMock(HandoverNotices::class);
		$this->rotation = $this->createMock(RotationRequestService::class);
		return new PortalHandoverService(
			scope: $this->scope,
			items: $this->items,
			sealer: new HandoverSealer(crypto: $this->createStub(ICrypto::class)),
			expiry: $this->createStub(HandoverExpiry::class),
			audit: $this->audit,
			notices: $this->notices,
			rotation: $this->rotation,
		);
	}//end service()

	/**
	 * The contact confirming.
	 *
	 * @return PortalSubject
	 */
	private function subject(): PortalSubject {
		return new PortalSubject('portal:a', 'org-1', 'high', 'Anna');
	}//end subject()

	/**
	 * A shown item revealed by the subject, on a handover that wants confirmation.
	 *
	 * @param string $status The item status
	 * @param boolean $required Whether confirmation is required
	 *
	 * @return array{0: HandoverItem, 1: Handover}
	 */
	private function pair(string $status = HandoverStatus::SHOWN, bool $required = true): array {
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setLabel('API key');
		$item->setStatus($status);
		$item->setRevealedBy('portal:a');
		$item->setThrottledAttempts(0);
		$handover = new Handover();
		$handover->setId('h-1');
		$handover->setCreatedBy('alice');
		$handover->setClientOrganisationId('org-1');
		$handover->setClientOrganisationName('Acme');
		$handover->setConfirmationRequired($required);
		$handover->setRecipients(json_encode([['subjectRef' => 'portal:a', 'name' => 'Anna']]));
		return [$item, $handover];
	}//end pair()

	/**
	 * Confirming records, notifies staff and the portal, and closes a rotation follow-up.
	 *
	 * @return void
	 */
	public function testConfirmRecordsAndNotifies(): void {
		$service = $this->service();
		$pair = $this->pair();
		$this->scope->method('find')->willReturn($pair);
		$stored = [];
		$this->items->expects($this->once())->method('updateWhereStatus')
			->willReturnCallback(function (string $id, array $from, array $set) use (&$stored): int {
				$stored = [$id, $from, $set];
				return 1;
			});
		$audited = [];
		$this->audit->expects($this->once())->method('item')
			->willReturnCallback(function (string $eventType, $handed, array $actor, array $extra = []) use (&$audited): void {
				$audited = [$eventType, $handed->item, $handed->handover, $actor, $extra];
			});
		$staffed = [];
		$this->notices->expects($this->once())->method('staff')
			->willReturnCallback(function (string $uid, string $subject, array $params, $object) use (&$staffed): void {
				$staffed = [$uid, $subject, $params, $object->id];
			});
		$this->notices->expects($this->once())->method('portal')->with(PortalHandoverNoticeEvent::KIND_CONFIRMED, $pair[1], 0);
		$closed = [];
		$this->rotation->expects($this->once())->method('closeOnFollowUpConfirmed')
			->willReturnCallback(function (Handover $followUp, \DateTime $now) use (&$closed) {
				$closed = [$followUp, $now];
				return null;
			});

		$answer = $service->confirm($this->subject(), 'i-1', true);
		$this->assertSame(HandoverStatus::CONFIRMED, $answer['status']);
		$this->assertSame('Anna', $answer['confirmedByName']);
		$this->assertSame('i-1', $answer['itemId']);

		$set = $stored[2];
		$this->assertSame('i-1', $stored[0]);
		$this->assertSame([HandoverStatus::SHOWN], $stored[1]);
		$this->assertSame(HandoverStatus::CONFIRMED, $set['status']);
		$this->assertSame('portal:a', $set['confirmed_by']);
		$this->assertSame('Anna', $set['confirmed_by_name']);
		$this->assertInstanceOf(\DateTime::class, $set['confirmed_at']);
		$this->assertSame($set['confirmed_at']->format(DATE_ATOM), $answer['confirmedAt']);
		$this->assertSame($set['confirmed_at'], $closed[1]);
		$this->assertSame($pair[1], $closed[0]);

		$this->assertSame(AuditEventTypes::HANDOVER_ITEM_CONFIRMED, $audited[0]);
		$this->assertSame($pair[0], $audited[1]);
		$this->assertSame($pair[1], $audited[2]);
		$this->assertSame(['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => 'portal:a', 'name' => 'Anna'], $audited[3]);
		$this->assertSame(['statement' => true], $audited[4]);

		$this->assertSame(
			['alice', 'handover_confirmed', ['label' => 'API key', 'client' => 'Acme', 'contact' => 'Anna', 'at' => $answer['confirmedAt']], 'i-1'],
			$staffed
		);
	}//end testConfirmRecordsAndNotifies()

	/**
	 * Confirming is refused without the statement, for a wrong status or contact, and on a lost race.
	 *
	 * @return void
	 */
	public function testConfirmRefusals(): void {
		$service = $this->service();
		$this->scope->method('find')->willReturnOnConsecutiveCalls(
			$this->pair(),
			$this->pair(HandoverStatus::SENT),
			$this->pair(HandoverStatus::SHOWN, false),
			$this->pair()
		);
		$this->items->method('updateWhereStatus')->willReturn(0);
		$expected = ['statement', 'confirm', 'confirm', 'race'];
		$answers = [false, true, true, true];
		foreach ($expected as $index => $check) {
			try {
				$service->confirm($this->subject(), 'i-1', $answers[$index]);
				$this->fail('Expected the ' . $check . ' refusal.');
			} catch (HandoverException $exception) {
				$this->assertSame($check, $exception->getCheck());
			}
		}
	}//end testConfirmRefusals()

	/**
	 * A refused reveal is audited with the contact's name, only for a recipient of that client.
	 *
	 * @return void
	 */
	public function testRecordRefusedRevealAuditsRecipientsOnly(): void {
		$service = $this->service();
		$this->scope->method('load')->willReturnCallback(fn (): array => $this->pair());
		$this->scope->method('names')->willReturnOnConsecutiveCalls(true, false);
		$this->audit->expects($this->once())->method('item')->with(
			AuditEventTypes::HANDOVER_ITEM_REVEAL_FAILED,
			$this->callback(static fn (HandedItem $handed): bool => $handed->item->getId() === 'i-1'),
			['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => 'portal:a', 'name' => 'Anna'],
			['check' => 'expired']
		);

		$context = ['subjectRef' => 'portal:a', 'clientOrganisationId' => 'org-1'];
		$service->recordRefusedReveal('i-1', $context, 'expired');
		$service->recordRefusedReveal('i-1', $context, 'expired');
		$service->recordRefusedReveal('i-1', ['subjectRef' => '', 'clientOrganisationId' => 'org-1'], 'expired');
		$service->recordRefusedReveal('i-1', ['subjectRef' => 'portal:a', 'clientOrganisationId' => 'other'], 'expired');
	}//end testRecordRefusedRevealAuditsRecipientsOnly()

	/**
	 * Throttled reveals are counted, and staff are alerted on the third.
	 *
	 * @return void
	 */
	public function testRecordThrottledRevealAlertsOnTheThird(): void {
		$service = $this->service();
		[$item, $handover] = $this->pair();
		$item->setThrottledAttempts(2);
		$this->scope->method('load')->willReturn([$item, $handover]);
		$this->items->expects($this->once())->method('update');
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::HANDOVER_ITEM_REVEAL_THROTTLED);
		$this->notices->expects($this->once())->method('staff')->with('alice', 'handover_reveal_throttled');

		$service->recordThrottledReveal('i-1');
		$this->assertSame(3, $item->getThrottledAttempts());
	}//end testRecordThrottledRevealAlertsOnTheThird()

	/**
	 * A throttled reveal on an unknown item is ignored.
	 *
	 * @return void
	 */
	public function testThrottledRevealOnAnUnknownItemIsIgnored(): void {
		$service = $this->service();
		$this->scope->method('load')->willThrowException(new HandoverException('Not found'));
		$this->audit->expects($this->never())->method('item');

		$service->recordThrottledReveal('nope');
	}//end testThrottledRevealOnAnUnknownItemIsIgnored()
}//end class
