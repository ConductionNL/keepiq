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

use DateTime;
use OCA\Keepiq\Db\SecretVersion;

/**
 * The data a share save writes under its lock.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
final class ShareSaveWrite {

	/**
	 * Capture the write.
	 *
	 * @param array<string,mixed>   $patch   The patch of the row, as a restore leaves it
	 * @param ShareSaveEntries      $entries The lists, staged ones included
	 * @param string                $userId  The caller
	 * @param DateTime              $savedAt The version every written row gets
	 * @param SecretVersion|null    $version The version a restore comes from
	 * @param array<string,?string> $kept    The head's value of each field a restore leaves out of the patch
	 *
	 * @return void
	 */
	public function __construct(
		public readonly array $patch,
		public readonly ShareSaveEntries $entries,
		public readonly string $userId,
		public readonly DateTime $savedAt,
		public readonly ?SecretVersion $version = null,
		public readonly array $kept = [],
	) {
	}//end __construct()
}//end class
