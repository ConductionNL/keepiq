<?php

/**
 * Handover items expire in one statement that deletes their material.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Db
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

namespace OCA\Keepiq\Tests\Unit\Db;

use DateTime;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Tests\Support\RecordingDatabase;
use PHPUnit\Framework\TestCase;

/**
 * REQ-PHO-008: an item still `sent` after its handover expired becomes
 * `expired`, and its ciphertext and wrapped key are deleted with it.
 *
 * @covers \OCA\Keepiq\Db\HandoverItemMapper
 */
class HandoverItemMapperExpiryTest extends TestCase {
	use RecordingDatabase;

	/**
	 * Overdue handovers are read, then their sent items are expired with the
	 * material nulled in the same update.
	 *
	 * @return void
	 */
	public function testExpiresSentItemsOfOverdueHandoversAndDeletesTheirMaterial(): void {
		$this->queueRows(rows: [['id' => 'h1'], ['id' => 'h2']]);
		$this->affected = [3];
		$now = new DateTime('2026-12-11 09:00:00');

		$expired = (new HandoverItemMapper(db: $this->recordingConnection()))->expireDue(now: $now);

		$this->assertSame(expected: 3, actual: $expired);
		$this->assertSame(
			expected: ['select(id)', 'from(keepiq_handovers)', 'where(lte(expires_at, :p0))'],
			actual: $this->opsOf(index: 0)
		);
		$this->assertSame(expected: [':p0' => $now], actual: $this->paramsOf(index: 0));

		$this->assertSame(
			expected: [
				'update(keepiq_handover_items)',
				'set(status, :p1)',
				'set(ciphertext, :p2)',
				'set(wrapped_key, :p3)',
				'where(in(handover_id, :p4))',
				'andWhere(eq(status, :p5))',
			],
			actual: $this->opsOf(index: 1)
		);
		$this->assertSame(
			expected: [':p1' => 'expired', ':p2' => null, ':p3' => null, ':p4' => ['h1', 'h2'], ':p5' => 'sent'],
			actual: $this->paramsOf(index: 1)
		);
		$this->assertSame(expected: 'statement', actual: $this->ranOf(index: 1));
	}//end testExpiresSentItemsOfOverdueHandoversAndDeletesTheirMaterial()

	/**
	 * Without an overdue handover nothing is updated.
	 *
	 * @return void
	 */
	public function testNothingOverdueUpdatesNothing(): void {
		$this->queueRows(rows: []);

		$this->assertSame(expected: 0, actual: (new HandoverItemMapper(db: $this->recordingConnection()))->expireDue(now: new DateTime()));
		$this->assertCount(expectedCount: 1, haystack: $this->queries);
	}//end testNothingOverdueUpdatesNothing()
}//end class
