<?php

/**
 * Keepiq LockedSync Test
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use DateTime;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\LockedSync;
use OCA\Keepiq\Service\SyncTerms;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * Only the last attempt of a locked sync judges a share row that appeared inside the transaction.
 */
#[CoversClass(LockedSync::class)]
#[UsesClass(SyncTerms::class)]
#[UsesClass(Secret::class)]
#[UsesTrait(StringPrimaryKey::class)]
class LockedSyncTest extends TestCase {

	/**
	 * A sync over one secret and one recipient blob.
	 *
	 * @return LockedSync
	 */
	private function sync(): LockedSync {
		$source = new Secret();
		$source->setId('sec-1');

		return new LockedSync(
			source: $source,
			updates: [7 => ['encrypted_data' => 'blob']],
			terms: new SyncTerms(base: null, savedAt: new DateTime('2026-12-29 12:00:00'), writesOn: null, userId: 'alice'),
		);
	}//end sync()

	/**
	 * A new sync does not judge new rows; it keeps what it was given.
	 *
	 * @return void
	 */
	public function testANewSyncDoesNotJudgeNewRows(): void {
		$sync = $this->sync();

		$this->assertFalse(condition: $sync->judgesNewRowsHere());
		$this->assertSame(expected: 'sec-1', actual: $sync->source->getId());
		$this->assertSame(expected: [7 => ['encrypted_data' => 'blob']], actual: $sync->updates);
		$this->assertSame(expected: 'alice', actual: $sync->terms->userId);
	}//end testANewSyncDoesNotJudgeNewRows()

	/**
	 * The last-attempt copy judges new rows, shares the same context, and leaves the original unchanged.
	 *
	 * @return void
	 */
	public function testTheLastAttemptCopyJudgesNewRowsAndLeavesTheOriginal(): void {
		$sync = $this->sync();
		$last = $sync->judgingNewRowsHere();

		$this->assertNotSame(expected: $sync, actual: $last);
		$this->assertTrue(condition: $last->judgesNewRowsHere());
		$this->assertFalse(condition: $sync->judgesNewRowsHere());
		$this->assertSame(expected: $sync->source, actual: $last->source);
		$this->assertSame(expected: $sync->updates, actual: $last->updates);
		$this->assertSame(expected: $sync->terms, actual: $last->terms);
	}//end testTheLastAttemptCopyJudgesNewRowsAndLeavesTheOriginal()
}//end class
