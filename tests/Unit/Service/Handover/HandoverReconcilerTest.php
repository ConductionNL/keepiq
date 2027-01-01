<?php

/**
 * Keepiq HandoverReconciler Test
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-the-audit-is-checked-against-the-handover-states-every-night-req-hhd-006
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use DateTime;
use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\Contracts\AuditServiceInterface;
use OCA\Keepiq\Service\Handover\HandoverReconciler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The nightly reconciliation finds every recorded handover state change that has no audit entry.
 */
#[CoversClass(HandoverReconciler::class)]
#[UsesClass(AuditEntry::class)]
#[UsesClass(Handover::class)]
#[UsesClass(HandoverItem::class)]
#[UsesTrait(StringPrimaryKey::class)]
class HandoverReconcilerTest extends TestCase {

	/**
	 * Handover mapper mock.
	 *
	 * @var HandoverMapper&MockObject
	 */
	private HandoverMapper $handovers;

	/**
	 * Item mapper mock.
	 *
	 * @var HandoverItemMapper&MockObject
	 */
	private HandoverItemMapper $items;

	/**
	 * Audit mock.
	 *
	 * @var AuditServiceInterface&MockObject
	 */
	private AuditServiceInterface $audit;

	/**
	 * The reconciler under test.
	 *
	 * @var HandoverReconciler
	 */
	private HandoverReconciler $reconciler;

	/**
	 * Wire the reconciler over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->handovers = $this->createMock(HandoverMapper::class);
		$this->items = $this->createMock(HandoverItemMapper::class);
		$this->audit = $this->createMock(AuditServiceInterface::class);
		$this->reconciler = new HandoverReconciler(handovers: $this->handovers, items: $this->items, audit: $this->audit);
	}//end setUp()

	/**
	 * A handover with the given id.
	 *
	 * @param string $id The id
	 *
	 * @return Handover
	 */
	private function handover(string $id): Handover {
		$handover = new Handover();
		$handover->setId($id);

		return $handover;
	}//end handover()

	/**
	 * An item on a secret.
	 *
	 * @param string $id The id
	 * @param string $secretId The secret
	 *
	 * @return HandoverItem
	 */
	private function item(string $id, string $secretId = 'secret-1'): HandoverItem {
		$item = new HandoverItem();
		$item->setId($id);
		$item->setHandoverId('handover-1');
		$item->setSecretId($secretId);

		return $item;
	}//end item()

	/**
	 * An audit entry.
	 *
	 * @param string $eventType The event
	 * @param array<string, mixed> $metadata The metadata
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
	 * An item without any state change expects no audit entry.
	 *
	 * @return void
	 */
	public function testAnUntouchedItemExpectsNothing(): void {
		$this->assertSame(expected: [], actual: $this->reconciler->expected(item: $this->item(id: 'item-1')));
	}//end testAnUntouchedItemExpectsNothing()

	/**
	 * Every recorded mark expects its own event, in a fixed order.
	 *
	 * @return void
	 */
	public function testEveryRecordedMarkExpectsItsEvent(): void {
		$item = $this->item(id: 'item-1');
		$item->setExpiredAt(new DateTime('-1 hour'));
		$item->setRevealedAt(new DateTime('-3 hours'));
		$item->setRevokedAt(new DateTime('-2 hours'));
		$item->setConfirmedAt(new DateTime('-150 minutes'));

		$this->assertSame(
			expected: [
				AuditEventTypes::HANDOVER_ITEM_REVEALED,
				AuditEventTypes::HANDOVER_ITEM_CONFIRMED,
				AuditEventTypes::HANDOVER_ITEM_REVOKED,
				AuditEventTypes::HANDOVER_ITEM_EXPIRED,
			],
			actual: $this->reconciler->expected(item: $item)
		);
	}//end testEveryRecordedMarkExpectsItsEvent()

	/**
	 * The reconciliation looks back exactly the window, and a complete audit leaves nothing missing.
	 *
	 * @return void
	 */
	public function testACompleteAuditOverTheWindowLeavesNothingMissing(): void {
		$now = new DateTime('2026-12-29 03:00:00');
		$this->handovers->expects($this->once())
			->method('findCreatedSince')
			->with($this->callback(static fn (DateTime $since): bool => $since->format('Y-m-d H:i:s') === '2025-12-29 03:00:00'))
			->willReturn([$this->handover(id: 'handover-1')]);
		$revealed = $this->item(id: 'item-1');
		$revealed->setRevealedAt(new DateTime('-1 hour'));
		$this->items->expects($this->once())->method('findByHandoverIds')->with(['handover-1'])->willReturn([$revealed]);
		$this->audit->method('listForObject')->willReturnCallback(
			fn (string $type, string $id): array => ($type === 'handover'
				? [$this->entry(eventType: AuditEventTypes::HANDOVER_CREATED)]
				: [$this->entry(eventType: AuditEventTypes::HANDOVER_ITEM_REVEALED, metadata: ['itemId' => 'item-1'])])
		);

		$this->assertSame(expected: [], actual: $this->reconciler->missing(now: $now));
		$this->assertSame(expected: '2026-12-29 03:00:00', actual: $now->format('Y-m-d H:i:s'));
	}//end testACompleteAuditOverTheWindowLeavesNothingMissing()

	/**
	 * An entry counts only for the item it names, and an entry without a string item id counts for none.
	 *
	 * @return void
	 */
	public function testAnEntryCountsOnlyForTheItemItNames(): void {
		$this->handovers->method('findCreatedSince')->willReturn([$this->handover(id: 'handover-1')]);
		$first = $this->item(id: 'item-1');
		$first->setRevokedAt(new DateTime('-1 hour'));
		$second = $this->item(id: 'item-2');
		$second->setRevokedAt(new DateTime('-1 hour'));
		$second->setExpiredAt(new DateTime('-30 minutes'));
		$this->items->method('findByHandoverIds')->willReturn([$first, $second]);
		$this->audit->method('listForObject')->willReturnCallback(
			fn (string $type): array => ($type === 'handover'
				? [$this->entry(eventType: AuditEventTypes::HANDOVER_CREATED)]
				: [
					$this->entry(eventType: AuditEventTypes::HANDOVER_ITEM_REVOKED, metadata: ['itemId' => 'item-1']),
					$this->entry(eventType: AuditEventTypes::HANDOVER_ITEM_EXPIRED, metadata: ['itemId' => 7]),
					$this->entry(eventType: AuditEventTypes::HANDOVER_ITEM_REVOKED),
				])
		);

		$this->assertSame(
			expected: ['item-2' => [AuditEventTypes::HANDOVER_ITEM_REVOKED, AuditEventTypes::HANDOVER_ITEM_EXPIRED]],
			actual: $this->reconciler->missing(now: new DateTime())
		);
	}//end testAnEntryCountsOnlyForTheItemItNames()

	/**
	 * A secret's audit is read once however many items it carries, and each handover's create entry is checked.
	 *
	 * @return void
	 */
	public function testEachSecretAuditIsReadOnceAndEachCreateIsChecked(): void {
		$this->handovers->method('findCreatedSince')->willReturn([$this->handover(id: 'handover-1'), $this->handover(id: 'handover-2')]);
		$items = [$this->item(id: 'item-1'), $this->item(id: 'item-2'), $this->item(id: 'item-3', secretId: 'secret-2')];
		foreach ($items as $item) {
			$item->setRevealedAt(new DateTime('-1 hour'));
		}

		$this->items->method('findByHandoverIds')->with(['handover-1', 'handover-2'])->willReturn($items);
		$reads = [];
		$this->audit->method('listForObject')->willReturnCallback(
			function (string $type, string $id, int $limit) use (&$reads): array {
				$reads[] = $type . ':' . $id . ':' . $limit;
				if ($type === 'handover') {
					return $id === 'handover-1' ? [$this->entry(eventType: AuditEventTypes::HANDOVER_CREATED)] : [];
				}

				return [$this->entry(eventType: AuditEventTypes::HANDOVER_ITEM_REVEALED, metadata: ['itemId' => 'item-1'])];
			}
		);

		$missing = $this->reconciler->missing(now: new DateTime());

		$this->assertSame(
			expected: [
				'handover-2' => [AuditEventTypes::HANDOVER_CREATED],
				'item-2' => [AuditEventTypes::HANDOVER_ITEM_REVEALED],
				'item-3' => [AuditEventTypes::HANDOVER_ITEM_REVEALED],
			],
			actual: $missing
		);
		$this->assertSame(
			expected: ['handover:handover-1:50', 'handover:handover-2:50', 'secret:secret-1:1000', 'secret:secret-2:1000'],
			actual: $reads
		);
	}//end testEachSecretAuditIsReadOnceAndEachCreateIsChecked()
}//end class
