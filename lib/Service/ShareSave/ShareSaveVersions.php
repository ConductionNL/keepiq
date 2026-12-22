<?php

/**
 * Keepiq ShareSaveVersions
 *
 * @category Service
 * @package  OCA\Keepiq\Service\ShareSave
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

namespace OCA\Keepiq\Service\ShareSave;

use DateTime;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Exception\StaleWriteException;
use OCP\AppFramework\Http;

/**
 * Whether the rows of a save are still at the version the edit was made from, and the refusals when they are not.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
class ShareSaveVersions
{
	/**
	 * Refuse the save when the row, or for a copy editor the source, is no
	 * longer at the version the edit was made from.
	 *
	 * @param ShareSavePath $path The path
	 * @param ShareSaveRequest $request The request
	 *
	 * @throws StaleWriteException|ShareSaveRefusal When a base moved on
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	public function assertBasesCurrent(ShareSavePath $path, ShareSaveRequest $request): void {
		if ($this->movedOn(row: $path->row, base: $request->baseUpdatedAt) === true) {
			// Name the source only as this copy was written with it: a source that moved alone was not in the conflict.
			$sourceVersion = $request->sourceBaseUpdatedAt;
			if ($this->movedOn(row: $path->source, base: $path->row->getUpdatedAt()) === false) {
				$sourceVersion = $path->source->getUpdatedAt();
			}

			throw $this->staleRow(path: $path, current: $path->row, sourceVersion: $sourceVersion);
		}

		if ($path->isCopyEditor() === true
			&& $this->movedOn(row: $path->source, base: $request->sourceBaseUpdatedAt) === true
		) {
			throw $this->staleSource(current: $path->source);
		}
	}//end assertBasesCurrent()

	/**
	 * The `stale` refusal of the caller's row. On the copy-editor path it
	 * names a source version too, so the client can keep it with the
	 * conflict without reading it again: the source's current version only
	 * when it equals the copy's version, otherwise the edit's source base.
	 *
	 * @param ShareSavePath $path The path
	 * @param Secret $current The caller's row as it is now
	 * @param DateTime|null $sourceVersion The source version the conflict stands on
	 *
	 * @return StaleWriteException
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	public function staleRow(ShareSavePath $path, Secret $current, ?DateTime $sourceVersion): StaleWriteException {
		if ($path->isCopyEditor() === false) {
			return new StaleWriteException(current: $current);
		}

		return new StaleWriteException(current: $current, sourceUpdatedAt: $sourceVersion);
	}//end staleRow()

	/**
	 * Whether a row is no longer at the version an edit was made from.
	 *
	 * @param Secret $row The row as loaded
	 * @param DateTime|null $base The base version
	 *
	 * @return bool
	 */
	private function movedOn(Secret $row, ?DateTime $base): bool {
		return $row->getUpdatedAt()?->getTimestamp() !== $base?->getTimestamp();
	}//end movedOn()

	/**
	 * The `stale_source` refusal, with the source's current version.
	 *
	 * @param Secret $current The source as it is now
	 *
	 * @return ShareSaveRefusal
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	public function staleSource(Secret $current): ShareSaveRefusal {
		return new ShareSaveRefusal(
			error: 'stale_source',
			message: 'The source changed since the edit was made',
			status: Http::STATUS_CONFLICT,
			details: ['sourceUpdatedAt' => $current->getUpdatedAt()?->format(DATE_ATOM)],
		);
	}//end staleSource()
}//end class
