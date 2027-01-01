<?php

/**
 * Unit tests for PortalHandoverList.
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
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Portal\PortalSubject;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverLog;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCA\Keepiq\Service\Handover\PortalHandoverList;
use OCA\Keepiq\Service\Handover\PortalItemScope;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * What a client contact sees of their handovers.
 */
#[AllowMockObjectsWithoutExpectations]
class PortalHandoverListTest extends TestCase {
	/**
	 * @var HandoverMapper&MockObject
	 */
	private $handovers;

	/**
	 * @var HandoverItemMapper&MockObject
	 */
	private $items;

	/**
	 * @var RotationRequestMapper&MockObject
	 */
	private $requests;

	/**
	 * @var PortalItemScope&MockObject
	 */
	private $scope;

	/**
	 * @var HandoverLog&MockObject
	 */
	private $log;

	/**
	 * Build the list with mocked collaborators.
	 *
	 * @return PortalHandoverList
	 */
	private function list(): PortalHandoverList {
		$this->handovers = $this->createMock(HandoverMapper::class);
		$this->items = $this->createMock(HandoverItemMapper::class);
		$this->requests = $this->createMock(RotationRequestMapper::class);
		$this->scope = $this->createMock(PortalItemScope::class);
		$this->log = $this->createMock(HandoverLog::class);
		return new PortalHandoverList($this->handovers, $this->items, $this->requests, $this->scope, $this->createStub(HandoverExpiry::class), $this->log);
	}//end list()

	/**
	 * Build a handover.
	 *
	 * @param string $id The handover id
	 * @param string $env The environment ref
	 * @param boolean $rotation Whether rotation is allowed
	 *
	 * @return Handover
	 */
	private function handover(string $id, string $env, bool $rotation = true): Handover {
		$handover = new Handover();
		$handover->setId($id);
		$handover->setEnvironmentRef($env);
		$handover->setRotationAllowed($rotation);
		$handover->setConfirmationRequired(true);
		$handover->setNote('Mind the prod key');
		$handover->setEnvironmentLabel('Production');
		$handover->setCreatedByName('Bob');
		$handover->setRecipients(json_encode([['subjectRef' => 'portal:a', 'name' => 'Anna']]));
		return $handover;
	}//end handover()

	/**
	 * Build an item.
	 *
	 * @param string $id The item id
	 * @param string $parent The handover id
	 * @param string $status The status
	 *
	 * @return HandoverItem
	 */
	private function item(string $id, string $parent, string $status): HandoverItem {
		$item = new HandoverItem();
		$item->setId($id);
		$item->setHandoverId($parent);
		$item->setStatus($status);
		$item->setFieldLabels('["Key"]');
		$item->setLabel('Deploy key');
		$item->setType('password');
		return $item;
	}//end item()

	/**
	 * The list shows only the contact's handovers in the environment, with per-item abilities.
	 *
	 * @return void
	 */
	public function testListShowsAbilitiesPerStatus(): void {
		$list = $this->list();
		$this->handovers->method('findByClient')->willReturn(
			[$this->handover('h-1', 'env-1'), $this->handover('h-2', 'env-2'), $this->handover('h-3', 'env-1', false)]
		);
		$this->scope->method('names')->willReturnCallback(fn (Handover $h): bool => $h->getId() !== 'h-3');
		$shown = $this->item('i-2', 'h-1', HandoverStatus::SHOWN);
		$shown->setRevealedBy('portal:a');
		$this->items->method('findByHandoverIds')->willReturnCallback(
			function (array $ids) use ($shown): array {
				$this->assertSame(['h-1'], $ids);
				return [$this->item('i-1', 'h-1', HandoverStatus::SENT), $shown, $this->item('i-3', 'h-1', HandoverStatus::CONFIRMED)];
			}
		);
		$request = new RotationRequest();
		$request->setItemId('i-3');
		$request->setReference('RV-1');
		$request->setState('open');
		$this->requests->method('findByItemIds')->willReturn([$request]);

		$result = $list->list(new PortalSubject('portal:a', 'org-1', 'high', 'Anna'), 'env-1');

		$this->assertSame(1, $result['summary'][HandoverStatus::SENT]);
		[$sent, $shownRow, $confirmed] = $result['results'];
		$this->assertTrue($sent['canReveal']);
		$this->assertFalse($sent['canConfirm']);
		$this->assertTrue($shownRow['canConfirm']);
		$this->assertTrue($shownRow['canRequestRotation']);
		$this->assertTrue($confirmed['canRequestRotation']);
		$this->assertSame('RV-1', $confirmed['rotationRequest']['reference']);
		$this->assertNull($sent['rotationRequest']);
		$this->assertSame(['Key'], $sent['fieldLabels']);
		$this->assertSame(['Anna'], $sent['recipients']);
		$this->assertSame('Mind the prod key', $sent['note']);
		$this->assertSame('Production', $sent['environmentLabel']);
		$this->assertSame('Bob', $sent['sentByName']);
		$this->assertSame('Deploy key', $sent['label']);
		$this->assertSame('password', $sent['type']);
		$this->assertTrue($sent['confirmationRequired']);
		$this->assertTrue($sent['rotationAllowed']);
	}//end testListShowsAbilitiesPerStatus()

	/**
	 * Rotation is not offered on a confirmed item when the handover forbids it.
	 *
	 * @return void
	 */
	public function testConfirmedItemNeedsRotationAllowed(): void {
		$list = $this->list();
		$this->handovers->method('findByClient')->willReturn([$this->handover('h-1', 'env-1', false)]);
		$this->scope->method('names')->willReturn(true);
		$this->items->method('findByHandoverIds')->willReturn([$this->item('i-1', 'h-1', HandoverStatus::CONFIRMED)]);
		$this->requests->method('findByItemIds')->willReturn([]);

		$result = $list->list(new PortalSubject('portal:a', 'org-1', 'high', 'Anna'), '');
		$this->assertFalse($result['results'][0]['canRequestRotation']);
	}//end testConfirmedItemNeedsRotationAllowed()

	/**
	 * The log of an item is the log of the scoped item.
	 *
	 * @return void
	 */
	public function testLogUsesTheScopedItem(): void {
		$list = $this->list();
		$subject = new PortalSubject('portal:a', 'org-1', 'high', 'Anna');
		$item = $this->item('i-1', 'h-1', HandoverStatus::SENT);
		$handover = $this->handover('h-1', 'env-1');
		$this->scope->expects($this->once())->method('find')->with($subject, 'i-1')->willReturn([$item, $handover]);
		$this->log->expects($this->once())->method('lines')->with($item, $handover)->willReturn([['text' => 'x']]);

		$this->assertSame([['text' => 'x']], $list->log($subject, 'i-1'));
	}//end testLogUsesTheScopedItem()
}//end class
