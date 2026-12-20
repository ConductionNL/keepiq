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
	 * Whether a row that appeared is judged inside the transaction (the last attempt only).
	 *
	 * @var bool
	 */
	private bool $judgeNewRowsHere = false;

	/**
	 * Capture the sync.
	 *
	 * @param Secret                               $source           The source secret
	 * @param array<int,array<string,string|null>> $updates          The per-recipient blobs
	 * @param DateTime|null                        $base             The version the source is locked against
	 * @param DateTime                             $savedAt          The version every written row gets
	 * @param string|null                          $writesOn         How the caller writes
	 * @param string                               $userId           The caller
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
	) {
	}//end __construct()

	/**
	 * The same sync, judging a row that appeared inside the transaction (the last attempt).
	 *
	 * @return self
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	public function judgingNewRowsHere(): self {
		$sync = clone $this;
		$sync->judgeNewRowsHere = true;
		return $sync;
	}//end judgingNewRowsHere()

	/**
	 * Whether a row that appeared is judged inside the transaction.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
	 */
	public function judgesNewRowsHere(): bool {
		return $this->judgeNewRowsHere;
	}//end judgesNewRowsHere()
}//end class
