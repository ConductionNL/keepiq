<?php

/**
 * Keepiq Share Save Plan
 *
 * What one share save has worked out before it writes: the caller's path, the
 * lists to write, the row's patch, and for a restore the version it comes from
 * and the head values it keeps.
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

/**
 * The checked inputs of a share save, before its transaction.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
final class ShareSavePlan {

	/**
	 * Capture the plan.
	 *
	 * @param ShareSavePath       $path    The caller's row and its path
	 * @param ShareSaveEntries    $entries The lists, staged ones included, as a restore leaves them
	 * @param array<string,mixed> $patch   The patch of the row, as a restore leaves it
	 * @param mixed               $version The version a restore comes from, or null
	 * @param array<string,mixed> $kept    The head values a restore keeps
	 * @param string              $userId  The caller
	 * @param DateTime            $savedAt The version every written row gets
	 *
	 * @return void
	 */
	public function __construct(
		public readonly ShareSavePath $path,
		public readonly ShareSaveEntries $entries,
		public readonly array $patch,
		public readonly mixed $version,
		public readonly array $kept,
		public readonly string $userId,
		public readonly DateTime $savedAt,
	) {
	}//end __construct()
}//end class
