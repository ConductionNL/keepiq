<?php

/**
 * Keepiq Locked Sync
 *
 * One sync of recipient copies as ShareSyncService writes it under the
 * source's lock: the source and the per-recipient blobs, the version the
 * source is locked against and the new one, how the caller writes and who
 * they are, and whether a share row that appeared is judged inside the
 * transaction.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use DateTime;
use OCA\Keepiq\Db\Secret;

/**
 * The context of one ShareSyncService::writeUnderLock() call.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
 */
final class LockedSync {

	/**
	 * Capture the sync.
	 *
	 * @param Secret                               $source           The source secret
	 * @param array<int,array<string,string|null>> $updates          The per-recipient blobs
	 * @param DateTime|null                        $base             The version the source is locked against
	 * @param DateTime                             $savedAt          The version every written row gets
	 * @param string|null                          $writesOn         How the caller writes
	 * @param string                               $userId           The caller
	 * @param bool                                 $judgeNewRowsHere Whether a row that appeared is judged inside the transaction
	 *
	 * @return void
	 */
	public function __construct(
		public readonly Secret $source,
		public readonly array $updates,
		public readonly DateTime|null $base,
		public readonly DateTime $savedAt,
		public readonly string|null $writesOn,
		public readonly string $userId,
		public readonly bool $judgeNewRowsHere = false,
	) {
	}//end __construct()

	/**
	 * The same sync, judging a row that appeared inside the transaction (the last attempt).
	 *
	 * @return self
	 */
	public function judgingNewRowsHere(): self {
		return new self(source: $this->source, updates: $this->updates, base: $this->base, savedAt: $this->savedAt, writesOn: $this->writesOn, userId: $this->userId, judgeNewRowsHere: true);
	}//end judgingNewRowsHere()
}//end class
