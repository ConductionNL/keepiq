<?php

/**
 * Unit tests for HandoverExpiry.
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
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\Handover\HandoverAudit;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCA\Keepiq\Service\Handover\NoticeObject;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Expiry of unseen handover items.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverExpiryTest extends TestCase {
	/**
	 * @var HandoverItemMapper&MockObject
	 */
	private $items;

	/**
	 * @var HandoverMapper&MockObject
	 */
	private $handovers;

	/**
	 * @var HandoverAudit&MockObject
	 */
	private $audit;

	/**
	 * @var HandoverNotices&MockObject
	 */
	private $notices;

	/**
	 * Build the service under test with mocked collaborators.
	 *
	 * @return HandoverExpiry
	 */
	private function service(): HandoverExpiry {
		$this->items = $this->createMock(HandoverItemMapper::class);
		$this->handovers = $this->createMock(HandoverMapper::class);
		$this->audit = $this->createMock(HandoverAudit::class);
		$this->notices = $this->createMock(HandoverNotices::class);
		return new HandoverExpiry($this->items, $this->handovers, $this->audit, $this->notices);
	}//end service()

	/**
	 * Build an item of handover h-1.
	 *
	 * @return HandoverItem
	 */
	private function item(): HandoverItem {
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setHandoverId('h-1');
		$item->setLabel('API key');
		return $item;
	}//end item()

	/**
	 * Build a handover created by alice.
	 *
	 * @return Handover
	 */
	private function handover(): Handover {
		$handover = new Handover();
		$handover->setId('h-1');
		$handover->setCreatedBy('alice');
		$handover->setClientOrganisationName('Acme');
		return $handover;
	}//end handover()

	/**
	 * Expiring an item wipes its payload, audits it and stays quiet for an unseen item.
	 *
	 * @return void
	 */
	public function testExpireWipesPayloadAndAudits(): void {
		$service = $this->service();
		$now = new DateTime('2026-12-17 10:00:00');
		$this->items->expects($this->once())->method('updateWhereStatus')
			->with('i-1', [HandoverStatus::SENT], [
				'status' => HandoverStatus::EXPIRED,
				'ciphertext' => null,
				'wrapped_key' => null,
				'nonce' => null,
				'expired_at' => $now,
				'expire_reason' => HandoverExpiry::REASON_UNSEEN,
			])->willReturn(1);
		$this->audit->expects($this->once())->method('item')->with(AuditEventTypes::HANDOVER_ITEM_EXPIRED);
		$this->notices->expects($this->never())->method('staff');

		$item = $this->item();
		$item->setCiphertext('sealed');
		$item->setWrappedKey('wrapped');
		$this->assertTrue($service->expire($item, $this->handover(), HandoverExpiry::REASON_UNSEEN, $now));
		$this->assertSame(HandoverStatus::EXPIRED, $item->getStatus());
		$this->assertNull($item->getCiphertext());
		$this->assertNull($item->getWrappedKey());
		$this->assertSame($now, $item->getExpiredAt());
		$this->assertSame(HandoverExpiry::REASON_UNSEEN, $item->getExpireReason());
	}//end testExpireWipesPayloadAndAudits()

	/**
	 * A lost race (the item left SENT first) changes nothing and audits nothing.
	 *
	 * @return void
	 */
	public function testExpireDoesNothingWhenItemAlreadyLeftSent(): void {
		$service = $this->service();
		$this->items->method('updateWhereStatus')->willReturn(0);
		$this->audit->expects($this->never())->method('item');

		$this->assertFalse($service->expire($this->item(), $this->handover(), HandoverExpiry::REASON_UNSEEN, new DateTime()));
	}//end testExpireDoesNothingWhenItemAlreadyLeftSent()

	/**
	 * A key that is gone tells the creating staff member.
	 *
	 * @return void
	 */
	public function testKeyUnavailableNotifiesTheCreator(): void {
		$service = $this->service();
		$this->items->method('updateWhereStatus')->willReturn(1);
		$this->notices->expects($this->once())->method('staff')
			->with('alice', 'handover_key_unavailable', ['label' => 'API key', 'client' => 'Acme'], new NoticeObject(id: 'i-1'));

		$this->assertTrue($service->expire($this->item(), $this->handover(), HandoverExpiry::REASON_KEY_UNAVAILABLE, new DateTime()));
	}//end testKeyUnavailableNotifiesTheCreator()

	/**
	 * Due items are expired, and an item whose handover is gone is skipped.
	 *
	 * @return void
	 */
	public function testExpireDueCountsOnlyExpiredItems(): void {
		$service = $this->service();
		$orphan = $this->item();
		$orphan->setHandoverId('gone');
		$this->items->method('findExpiringBetween')->willReturn([$orphan, $this->item()]);
		$this->items->method('updateWhereStatus')->willReturn(1);
		$this->handovers->method('findById')->willReturnCallback(
			fn (string $id): Handover => $id === 'h-1' ? $this->handover() : throw new DoesNotExistException('x')
		);

		$this->assertSame(1, $service->expireDue(new DateTime()));
	}//end testExpireDueCountsOnlyExpiredItems()
}//end class
