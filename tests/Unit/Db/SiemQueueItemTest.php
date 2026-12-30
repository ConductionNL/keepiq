<?php

/**
 * Unit tests for the SiemQueueItem entity.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\SiemQueueItem;
use PHPUnit\Framework\TestCase;

/**
 * A SIEM queue item is one event waiting to be sent to a sink; its JSON form leaves the payload out.
 */
class SiemQueueItemTest extends TestCase {
	/**
	 * A new item has no sink or payload, has not been tried and has no error.
	 *
	 * @return void
	 */
	public function testANewItemStartsUntried(): void {
		$item = new SiemQueueItem();

		$this->assertSame('', $item->getId());
		$this->assertSame('', $item->getSinkId());
		$this->assertSame('', $item->getPayload());
		$this->assertSame(0, $item->getAttempts());
		$this->assertNull($item->getLastError());
		$this->assertNull($item->getNextAttemptAt());
	}//end testANewItemStartsUntried()

	/**
	 * The JSON form shows the item's state and leaves the event payload and the retry time out.
	 *
	 * @return void
	 */
	public function testItSerializesTheStateWithoutThePayload(): void {
		$item = new SiemQueueItem();
		$item->setId('siem-1');
		$item->setSinkId('sink-2');
		$item->setPayload('{"event":"secret.read"}');
		$item->setStatus('retrying');
		$item->setAttempts(3);
		$item->setEnqueuedAt(new DateTime('2026-12-01T09:00:00+00:00'));
		$item->setNextAttemptAt(new DateTime('2026-12-01T09:10:00+00:00'));
		$item->setLastError('connection refused');

		$this->assertSame(
			[
				'id'         => 'siem-1',
				'sinkId'     => 'sink-2',
				'status'     => 'retrying',
				'attempts'   => 3,
				'enqueuedAt' => '2026-12-01T09:00:00+00:00',
				'lastError'  => 'connection refused',
			],
			$item->jsonSerialize()
		);
	}//end testItSerializesTheStateWithoutThePayload()

	/**
	 * An item without an enqueue date or an error shows null for both.
	 *
	 * @return void
	 */
	public function testAnItemWithoutDateOrErrorShowsNull(): void {
		$item = new SiemQueueItem();
		$item->setId('siem-2');

		$data = $item->jsonSerialize();

		$this->assertNull($data['enqueuedAt']);
		$this->assertNull($data['lastError']);
		$this->assertSame(0, $data['attempts']);
	}//end testAnItemWithoutDateOrErrorShowsNull()
}//end class
