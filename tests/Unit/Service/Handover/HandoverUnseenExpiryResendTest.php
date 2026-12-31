<?php

/**
 * Keepiq HandoverUnseenExpiryResendTest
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
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Service\Handover\HandoverAudit;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverListService;
use OCA\Keepiq\Service\Handover\HandoverLog;
use OCA\Keepiq\Service\Handover\HandoverNotices;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use PHPUnit\Framework\TestCase;

/**
 * Scenario "The test login for Waterschap Rijnmonden expires": a login sent on
 * 4 December with 7 days and never shown is expired by the job on 11 December,
 * its sealed material is gone, and the staff list offers Opnieuw (resend).
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
 */
class HandoverUnseenExpiryResendTest extends TestCase {
	/**
	 * The job expires the unseen login and the staff list then offers a resend.
	 *
	 * @return void
	 */
	public function testAnUnseenLoginExpiresAndTheStaffListOffersResend(): void {
		$sent = new DateTime('2026-12-04 09:00:00');
		$now = new DateTime('2026-12-11 09:00:00');

		$handover = new Handover();
		$handover->setId('h-1');
		$handover->setCreatedBy('noor');
		$handover->setCreatedByName('Noor');
		$handover->setClientOrganisationId('org-1');
		$handover->setClientOrganisationName('Waterschap Rijnmonden');
		$handover->setEnvironmentRef('env-1');
		$handover->setEnvironmentLabel('Test');
		$handover->setCreatedAt($sent);
		$handover->setRecipients((string)json_encode([['subjectRef' => 'portal:a', 'name' => 'Anna']]));

		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setHandoverId('h-1');
		$item->setSecretId('s-1');
		$item->setLabel('Inlog testaccount portaal');
		$item->setType('login');
		$item->setStatus(HandoverStatus::SENT);
		$item->setCiphertext('sealed');
		$item->setNonce('nonce');
		$item->setWrappedKey('wrapped');
		$item->setExpiresAt((clone $sent)->modify('+7 days'));

		$handovers = $this->createStub(HandoverMapper::class);
		$handovers->method('findById')->willReturn($handover);
		$handovers->method('findCreatedSince')->willReturn([$handover]);
		$items = $this->createStub(HandoverItemMapper::class);
		$items->method('findExpiringBetween')->willReturn([$item]);
		$written = [];
		$items->method('updateWhereStatus')->willReturnCallback(
			static function (string $id, array $from, array $set) use (&$written): int {
				$written = $set;
				return 1;
			}
		);
		$items->method('findByHandoverIds')->willReturn([$item]);
		$requests = $this->createStub(RotationRequestMapper::class);
		$requests->method('findOpenByItemIds')->willReturn([]);

		$expiry = new HandoverExpiry($items, $handovers, $this->createStub(HandoverAudit::class), $this->createStub(HandoverNotices::class));
		$this->assertSame(1, $expiry->expireDue($now));

		$this->assertSame(HandoverStatus::EXPIRED, $item->getStatus());
		$this->assertNull($item->getCiphertext());
		$this->assertNull($item->getWrappedKey());
		$this->assertNull($written['ciphertext']);
		$this->assertNull($written['nonce']);
		$this->assertNull($written['wrapped_key']);

		$list = new HandoverListService($handovers, $items, $requests, $this->createStub(HandoverExpiry::class), $this->createStub(HandoverLog::class));
		$page = $list->page(['tab' => 'expired']);

		$this->assertSame(1, $page['total']);
		$this->assertSame('i-1', $page['results'][0]['itemId']);
		$this->assertSame(HandoverStatus::EXPIRED, $page['results'][0]['status']);
		$this->assertSame('resend', $page['results'][0]['action']);
	}//end testAnUnseenLoginExpiresAndTheStaffListOffersResend()
}//end class
