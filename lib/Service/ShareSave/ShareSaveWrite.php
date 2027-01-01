<?php

/**
 * Keepiq Share Save Write
 *
 * What one share save writes inside its transaction: the row's patch, the
 * copy and partner lists, the caller, the version every row gets, and for a
 * restore the version it comes from and the head values it keeps.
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


/**
 * The data a share save writes under its lock.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
final class ShareSaveWrite {

	/**
	 * Capture the write.
	 *
	 * @param array<string,mixed> $patch   The patch of the row, as a restore leaves it
	 * @param ShareSaveEntries    $entries The lists, staged ones included
	 * @param ShareSaveTerms      $terms   The caller, the version every row gets and what a restore comes from and keeps
	 *
	 * @return void
	 */
	public function __construct(
		public readonly array $patch,
		public readonly ShareSaveEntries $entries,
		public readonly ShareSaveTerms $terms,
	) {
	}//end __construct()
}//end class
