<?php

/**
 * Unit tests for HandoverListService.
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
use OCA\Keepiq\Db\RotationRequest;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverListService;
use OCA\Keepiq\Service\Handover\HandoverLog;
use OCA\Keepiq\Service\Handover\HandoverStatus;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The staff overview of handovers: tabs, filters, figures and CSV.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverListServiceTest extends TestCase {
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
	 * @var HandoverExpiry&MockObject
	 */
	private $expiry;

	/**
	 * @var HandoverLog&MockObject
	 */
	private $log;

	/**
	 * Build the service with mocked collaborators.
	 *
	 * @return HandoverListService
	 */
	private function service(): HandoverListService {
		$this->handovers = $this->createMock(HandoverMapper::class);
		$this->items = $this->createMock(HandoverItemMapper::class);
		$this->requests = $this->createMock(RotationRequestMapper::class);
		$this->expiry = $this->createMock(HandoverExpiry::class);
		$this->log = $this->createMock(HandoverLog::class);
		return new HandoverListService($this->handovers, $this->items, $this->requests, $this->expiry, $this->log);
	}//end service()

	/**
	 * Build a handover of a client.
	 *
	 * @param string $id The handover id
	 * @param string $client The client id
	 * @param string $name The client name
	 *
	 * @return Handover
	 */
	private function handover(string $id, string $client, string $name): Handover {
		$handover = new Handover();
		$handover->setId($id);
		$handover->setClientOrganisationId($client);
		$handover->setClientOrganisationName($name);
		$handover->setEnvironmentRef('env');
		$handover->setEnvironmentLabel('Production');
		$handover->setCreatedByName('Alice');
		$handover->setCreatedAt(new DateTime('-2 days'));
		$handover->setRecipients(json_encode([['subjectRef' => 'a', 'name' => 'Anna']]));
		return $handover;
	}//end handover()

	/**
	 * Build an item of a handover.
	 *
	 * @param string $id The item id
	 * @param string $parent The handover id
	 * @param string $label The item label
	 * @param string $status The item status
	 *
	 * @return HandoverItem
	 */
	private function item(string $id, string $parent, string $label, string $status): HandoverItem {
		$item = new HandoverItem();
		$item->setId($id);
		$item->setHandoverId($parent);
		$item->setSecretId('s-' . $id);
		$item->setLabel($label);
		$item->setType('api_key');
		$item->setStatus($status);
		return $item;
	}//end item()

	/**
	 * Feed the service three items over two clients.
	 *
	 * @return void
	 */
	private function seed(): void {
		$this->handovers->method('findCreatedSince')->willReturn([$this->handover('h-1', 'org-1', 'Acme'), $this->handover('h-2', 'org-2', '=Evil')]);
		$confirmed = $this->item('i-2', 'h-1', 'Password', HandoverStatus::CONFIRMED);
		$confirmed->setConfirmedAt((new DateTime('-2 days'))->modify('+1 hour'));
		$rotation = $this->item('i-3', 'h-2', '=cmd()', HandoverStatus::ROTATION_REQUESTED);
		$rotation->setExpireReason('lapsed');
		$rotation->setStaffRemindedAt(new DateTime('2026-01-02 03:04:05'));
		$this->items->method('findByHandoverIds')->willReturn(
			[
				$this->item('i-1', 'h-1', 'API key', HandoverStatus::SHOWN),
				$confirmed,
				$rotation,
			]
		);
		$request = new RotationRequest();
		$request->setId('r-1');
		$request->setItemId('i-3');
		$this->requests->method('findOpenByItemIds')->willReturn([$request]);
	}//end seed()

	/**
	 * The page counts every tab, lists the clients and the waiting work.
	 *
	 * @return void
	 */
	public function testPageCountsTabsAndListsWaitingWork(): void {
		$service = $this->service();
		$this->seed();

		$page = $service->page(['tab' => 'rotation']);
		$this->assertSame(1, $page['total']);
		$this->assertSame('i-3', $page['results'][0]['itemId']);
		$this->assertSame('r-1', $page['results'][0]['rotationRequestId']);
		$this->assertSame('lapsed', $page['results'][0]['expireReason']);
		$this->assertNotNull($page['results'][0]['staffRemindedAt']);
		$this->assertNull($page['results'][0]['remindedAt']);
		$this->assertSame(['all' => 3, 'unconfirmed' => 1, 'rotation' => 1, 'expired' => 0, 'done' => 1], $page['counts']);
		$this->assertCount(2, $page['clients']);
		$this->assertSame('i-3', $page['waiting'][0]['itemId']);
		$this->assertSame(2, $page['figures']['clients']);
		$this->assertSame(3600, $page['figures']['medianSecondsToConfirm']);
	}//end testPageCountsTabsAndListsWaitingWork()

	/**
	 * Search, client and type narrow the rows, and an unknown tab falls back to all.
	 *
	 * @return void
	 */
	public function testPageFiltersAndPaginates(): void {
		$service = $this->service();
		$this->seed();

		$this->assertSame(1, $service->page(['search' => 'password'])['total']);
		$this->assertSame(2, $service->page(['client' => 'org-1'])['total']);
		$this->assertSame(0, $service->page(['type' => 'login'])['total']);

		$paged = $service->page(['tab' => 'nonsense', 'limit' => '2', 'page' => '2']);
		$this->assertSame(3, $paged['total']);
		$this->assertCount(1, $paged['results']);
		$this->assertSame(2, $paged['page']);
		$this->assertSame(2, $paged['limit']);
	}//end testPageFiltersAndPaginates()

	/**
	 * Filters combine: a row must match the client, the type and the search; null filters select every row.
	 *
	 * @return void
	 */
	public function testFiltersCombineAndNullSelectsAll(): void {
		$service = $this->service();
		$this->seed();

		$this->assertSame(3, $service->page(['search' => null, 'client' => null, 'type' => null])['total']);
		$this->assertSame(
			$service->page(['search' => 'password'])['total'] - $service->page(['search' => 'password', 'client' => 'org-unknown'])['total'],
			$service->page(['search' => 'password'])['total']
		);
		$this->assertSame(0, $service->page(['client' => 'org-1', 'type' => 'login'])['total']);
	}//end testFiltersCombineAndNullSelectsAll()

	/**
	 * The CSV defuses formula cells and lists every item.
	 *
	 * @return void
	 */
	public function testCsvDefusesFormulaCells(): void {
		$service = $this->service();
		$this->seed();

		$csv = $service->csv();
		$this->assertStringStartsWith('item,type,client', $csv);
		$this->assertStringContainsString("'=cmd()", $csv);
		$this->assertStringContainsString("'=Evil", $csv);
		$this->assertSame(4, count(array_filter(explode("\n", $csv))));

		// The header names thirteen columns, and every row carries one field for each, the confirmed item's times under theirs.
		$lines  = array_values(array_filter(explode("\n", $csv)));
		$header = str_getcsv($lines[0], ',', '"', '\\');
		$this->assertSame(
			['item', 'type', 'client', 'environment', 'recipients', 'sent_at', 'sent_by', 'status', 'shown_by', 'shown_at', 'confirmed_by', 'confirmed_at', 'expires_at'],
			$header
		);
		$rows = array_map(static fn (string $line): array => array_combine($header, str_getcsv($line, ',', '"', '\\')), array_slice($lines, 1));
		$byItem = array_column($rows, null, 'item');

		$password = $byItem['Password'];
		$this->assertSame(['api_key', 'Acme', 'Production', 'Anna', 'Alice', 'confirmed'], [$password['type'], $password['client'], $password['environment'], $password['recipients'], $password['sent_by'], $password['status']]);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $password['sent_at']);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $password['confirmed_at']);
		$this->assertNotSame($password['sent_at'], $password['confirmed_at']);
		$this->assertSame('shown', $byItem['API key']['status']);
		$this->assertSame('', $byItem['API key']['confirmed_at']);
	}//end testCsvDefusesFormulaCells()

	/**
	 * The median handles empty, odd and even lists.
	 *
	 * @return void
	 */
	public function testMedian(): void {
		$service = $this->service();
		$this->assertNull($service->median([]));
		$this->assertSame(5, $service->median([9, 1, 5]));
		$this->assertSame(3, $service->median([1, 2, 4, 9]));
	}//end testMedian()

	/**
	 * The detail has the item, its open request and its log; an unknown item is a not-found.
	 *
	 * @return void
	 */
	public function testDetail(): void {
		$service = $this->service();
		$this->items->method('findById')->willReturnCallback(
			fn (string $id): HandoverItem => $id === 'i-1' ? $this->item('i-1', 'h-1', 'API key', HandoverStatus::SENT) : throw new DoesNotExistException('x')
		);
		$this->handovers->method('findById')->willReturn($this->handover('h-1', 'org-1', 'Acme'));
		$this->requests->method('findOpenByItemIds')->willReturn([]);
		$this->log->method('lines')->willReturn([['text' => 'x']]);

		$detail = $service->detail('i-1');
		$this->assertSame('revoke', $detail['item']['action']);
		$this->assertSame(['revoke'], $detail['item']['actions']);
		$this->assertNull($detail['item']['rotationRequestId']);
		$this->assertSame([['text' => 'x']], $detail['log']);

		$this->expectException(HandoverException::class);
		$service->detail('nope');
	}//end testDetail()
}//end class
