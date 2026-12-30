<?php

/**
 * Unit tests for the handover background work: the nightly audit
 * reconciliation (REQ-HHD-006), the two one-time reminders (REQ-HST-004)
 * and retention with anonymisation (REQ-HHD-007).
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
use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Kernel\Contracts\AuditServiceInterface;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverReconciler;
use OCA\Keepiq\Service\Handover\HandoverReminders;
use OCA\Keepiq\Service\Handover\HandoverRetention;
use OCP\IAppConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Reconciliation, reminders and retention.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverJobsTest extends TestCase {
	/**
	 * A handover created at a moment with a lifetime.
	 *
	 * @param string $id      The id
	 * @param string $created When
	 * @param string $expires Until
	 *
	 * @return Handover
	 */
	private function handover(string $id = 'handover-1', string $created = '-1 day', string $expires = '+6 days'): Handover {
		$handover = new Handover();
		$handover->setId($id);
		$handover->setClientOrganisationId('client-zuiddrecht');
		$handover->setClientOrganisationName('Gemeente Zuiddrecht');
		$handover->setCreatedBy('noor');
		$handover->setCreatedAt(new DateTime($created));
		$handover->setExpiresAt(new DateTime($expires));
		$handover->setConfirmationRequired(true);
		$handover->setRecipients((string)json_encode([['subjectRef' => 'portal:fatima', 'name' => 'Fatima el Idrissi'], ['subjectRef' => 'portal:joris', 'name' => 'Joris Smit']]));

		return $handover;
	}//end handover()

	/**
	 * An item of handover-1.
	 *
	 * @param string $id     The id
	 * @param string $status The status
	 *
	 * @return HandoverItem
	 */
	private function item(string $id = 'item-1', string $status = 'sent'): HandoverItem {
		$item = new HandoverItem();
		$item->setId($id);
		$item->setHandoverId('handover-1');
		$item->setSecretId('secret-1');
		$item->setLabel('API-sleutel OpenRegister');
		$item->setStatus($status);
		$item->setExpiresAt(new DateTime('+1 day'));

		return $item;
	}//end item()

	/**
	 * An audit entry.
	 *
	 * @param string               $eventType The event
	 * @param array<string, mixed> $metadata  The metadata
	 *
	 * @return AuditEntry
	 */
	private function entry(string $eventType, array $metadata = []): AuditEntry {
		$entry = new AuditEntry();
		$entry->setEventType($eventType);
		$entry->setMetadata((string)json_encode($metadata));

		return $entry;
	}//end entry()

	/**
	 * A shown item whose revealed entry is missing is found; a complete one is not.
	 *
	 * @return void
	 */
	public function testAMissingRevealEntryIsFound(): void {
		$shown = $this->item(id: 'item-shown', status: 'shown');
		$shown->setRevealedAt(new DateTime('-2 hours'));
		$fine = $this->item(id: 'item-fine', status: 'shown');
		$fine->setRevealedAt(new DateTime('-3 hours'));

		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findCreatedSince')->willReturn([$this->handover()]);
		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('findByHandoverIds')->willReturn([$shown, $fine]);
		$audit = $this->createStub(AuditServiceInterface::class);
		$audit->method('listForObject')->willReturnCallback(
			fn (string $type): array => ($type === 'handover'
				? [$this->entry(eventType: AuditEventTypes::HANDOVER_CREATED)]
				: [$this->entry(eventType: AuditEventTypes::HANDOVER_ITEM_REVEALED, metadata: ['itemId' => 'item-fine'])])
		);

		$missing = (new HandoverReconciler(handovers: $handovers, items: $items, audit: $audit))->missing(now: new DateTime());
		$this->assertSame(['item-shown' => [AuditEventTypes::HANDOVER_ITEM_REVEALED]], $missing);
	}//end testAMissingRevealEntryIsFound()

	/**
	 * A handover without its create entry is found.
	 *
	 * @return void
	 */
	public function testAMissingCreateEntryIsFound(): void {
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findCreatedSince')->willReturn([$this->handover()]);
		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('findByHandoverIds')->willReturn([]);
		$audit = $this->createStub(AuditServiceInterface::class);
		$audit->method('listForObject')->willReturn([]);

		$missing = (new HandoverReconciler(handovers: $handovers, items: $items, audit: $audit))->missing(now: new DateTime());
		$this->assertSame(['handover-1' => [AuditEventTypes::HANDOVER_CREATED]], $missing);
	}//end testAMissingCreateEntryIsFound()

	/**
	 * Day 5 of 7: one reminder notice, and none on later runs.
	 *
	 * @return void
	 */
	public function testTheClientIsRemindedOnce(): void {
		$item      = $this->item();
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findById')->willReturn($this->handover(created: '-5 days', expires: '+2 days'));
		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('findExpiringBetween')->willReturn([$item]);
		$notices = $this->createMock(HandoverNotices::class);
		$notices->expects($this->once())->method('portal')->with(PortalHandoverNoticeEvent::KIND_REMINDER, $this->anything(), 1);

		$reminders = new HandoverReminders(items: $items, handovers: $handovers, notices: $notices);
		$this->assertSame(1, $reminders->remindClients(now: new DateTime()));
		$this->assertNotNull($item->getClientRemindedAt());
		$this->assertSame(0, $reminders->remindClients(now: new DateTime()));
	}//end testTheClientIsRemindedOnce()

	/**
	 * A 24 hour handover gets no reminder.
	 *
	 * @return void
	 */
	public function testA24HourHandoverIsNotReminded(): void {
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findById')->willReturn($this->handover(created: '-2 hours', expires: '+22 hours'));
		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('findExpiringBetween')->willReturn([$this->item()]);
		$notices = $this->createMock(HandoverNotices::class);
		$notices->expects($this->never())->method('portal');

		$this->assertSame(0, (new HandoverReminders(items: $items, handovers: $handovers, notices: $notices))->remindClients(now: new DateTime()));
	}//end testA24HourHandoverIsNotReminded()

	/**
	 * Shown 48 hours ago without confirmation: one notification to the creator.
	 *
	 * @return void
	 */
	public function testTheCreatorIsRemindedAfter48Hours(): void {
		$item = $this->item(status: 'shown');
		$item->setRevealedAt(new DateTime('-49 hours'));
		$item->setRevealedByName('Ruben Vermeulen');
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findById')->willReturn($this->handover());
		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('findShownBefore')->willReturn([$item]);
		$notices = $this->createMock(HandoverNotices::class);
		$notices->expects($this->once())->method('staff')->with('noor', 'handover_unconfirmed', $this->callback(static fn (array $p): bool => $p['contact'] === 'Ruben Vermeulen' && isset($p['value']) === false));

		$this->assertSame(1, (new HandoverReminders(items: $items, handovers: $handovers, notices: $notices))->remindStaff(now: new DateTime()));
		$this->assertNotNull($item->getStaffRemindedAt());
	}//end testTheCreatorIsRemindedAfter48Hours()

	/**
	 * Retention: a handover past the window is deleted with its items and requests.
	 *
	 * @return void
	 */
	public function testAYearOldHandoverIsPurged(): void {
		$old       = $this->handover(created: '-366 days', expires: '-359 days');
		$handovers = $this->createMock(HandoverMapper::class);
		$handovers->method('findCreatedBefore')->willReturn([$old]);
		$handovers->expects($this->once())->method('delete')->with($old);
		$items = $this->createMock(HandoverItemMapper::class);
		$items->method('findByHandoverIds')->willReturn([$this->item(status: 'confirmed')]);
		$items->expects($this->once())->method('deleteByHandover')->with('handover-1');
		$requests = $this->createMock(RotationRequestMapper::class);
		$requests->expects($this->once())->method('deleteByItemIds')->with(['item-1']);
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueInt')->willReturn(365);

		$retention = new HandoverRetention(
			handovers: $handovers,
			items: $items,
			requests: $requests,
			expiry: $this->createStub(HandoverExpiry::class),
			appConfig: $config,
			db: $this->createStub(IDBConnection::class),
		);
		$this->assertSame(1, $retention->purge(now: new DateTime()));
	}//end testAYearOldHandoverIsPurged()

	/**
	 * Retention: a delete that fails rolls the handover's transaction back and the failure reaches the job.
	 *
	 * @return void
	 */
	public function testAFailedPurgeRollsBackAndRethrows(): void {
		$old       = $this->handover(created: '-366 days', expires: '-359 days');
		$handovers = $this->createMock(HandoverMapper::class);
		$handovers->method('findCreatedBefore')->willReturn([$old]);
		$handovers->method('delete')->willThrowException(new \RuntimeException('database is gone'));
		$items = $this->createMock(HandoverItemMapper::class);
		$items->method('findByHandoverIds')->willReturn([]);
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('beginTransaction');
		$db->expects($this->once())->method('rollBack');
		$db->expects($this->never())->method('commit');
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturn(365);

		$retention = new HandoverRetention(
			handovers: $handovers,
			items: $items,
			requests: $this->createMock(RotationRequestMapper::class),
			expiry: $this->createMock(HandoverExpiry::class),
			appConfig: $config,
			db: $db,
		);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('database is gone');
		$retention->purge(now: new DateTime());
	}//end testAFailedPurgeRollsBackAndRethrows()

	/**
	 * Retention: an empty subject reference anonymises nothing.
	 *
	 * @return void
	 */
	public function testAnEmptySubjectAnonymisesNothing(): void {
		$handovers = $this->createMock(HandoverMapper::class);
		$handovers->expects($this->never())->method('findNamingSubject');

		$retention = new HandoverRetention(
			handovers: $handovers,
			items: $this->createMock(HandoverItemMapper::class),
			requests: $this->createMock(RotationRequestMapper::class),
			expiry: $this->createMock(HandoverExpiry::class),
			appConfig: $this->createMock(IAppConfig::class),
			db: $this->createMock(IDBConnection::class),
		);

		$this->assertSame(0, $retention->anonymise(subjectRef: ''));
	}//end testAnEmptySubjectAnonymisesNothing()

	/**
	 * A deleted portal account's name is anonymised everywhere, the other names stay.
	 *
	 * @return void
	 */
	public function testAForgottenSubjectIsAnonymised(): void {
		$handover  = $this->handover();
		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findNamingSubject')->willReturn([$handover]);
		$item = $this->item(status: 'confirmed');
		$item->setRevealedBy('portal:fatima');
		$item->setRevealedByName('Fatima el Idrissi');
		$item->setConfirmedBy('portal:fatima');
		$item->setConfirmedByName('Fatima el Idrissi');
		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('findBySubject')->willReturn([$item]);
		$request = new RotationRequest();
		$request->setRequestedBy('portal:fatima');
		$request->setRequestedByName('Fatima el Idrissi');
		$request->setNotify((string)json_encode([['subjectRef' => 'portal:joris', 'name' => 'Joris Smit']]));
		$requests = $this->createStub(RotationRequestMapper::class);
		$requests->method('findNamingSubject')->willReturn([$request]);

		$retention = new HandoverRetention(
			handovers: $handovers,
			items: $items,
			requests: $requests,
			expiry: $this->createStub(HandoverExpiry::class),
			appConfig: $this->createStub(IAppConfig::class),
			db: $this->createStub(IDBConnection::class),
		);
		$this->assertSame(3, $retention->anonymise(subjectRef: 'portal:fatima'));
		$this->assertSame(['Verwijderd portaalaccount', 'Joris Smit'], array_column($handover->getRecipientsList(), 'name'));
		$this->assertSame('Verwijderd portaalaccount', $item->getRevealedByName());
		$this->assertSame('Verwijderd portaalaccount', $item->getConfirmedByName());
		$this->assertSame('Verwijderd portaalaccount', $request->getRequestedByName());
		$this->assertSame('Joris Smit', $request->getNotifyList()[0]['name']);
	}//end testAForgottenSubjectIsAnonymised()
}//end class
