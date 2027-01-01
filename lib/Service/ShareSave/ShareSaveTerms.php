<?php

/**
 * Keepiq Share Save Terms
 *
 * Who a share save writes for and as which version: the caller, the version
 * every row gets, and for a restore the version it comes from and the head
 * values it keeps.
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
 * The caller, version and restore source of a ShareSaveWrite.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
final class ShareSaveTerms {

	/**
	 * Capture the terms.
	 *
	 * @param string                $userId  The caller
	 * @param DateTime              $savedAt The version every written row gets
	 * @param SecretVersion|null    $version The version a restore comes from
	 * @param array<string,?string> $kept    The head's value of each field a restore leaves out of the patch
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $userId,
		public readonly DateTime $savedAt,
		public readonly ?SecretVersion $version = null,
		public readonly array $kept = [],
	) {
	}//end __construct()
}//end class
