<?php

/**
 * Keepiq Sync Terms
 *
 * The terms of one locked sync of recipient copies: the version the source
 * is locked against and the new one, how the caller writes and who they are.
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

/**
 * The versions and caller of a LockedSync.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-runtime-paths-follow-only-judged-share-rows
 */
final class SyncTerms {

	/**
	 * Capture the terms.
	 *
	 * @param DateTime|null $base     The version the source is locked against
	 * @param DateTime      $savedAt  The version every written row gets
	 * @param string|null   $writesOn How the caller writes
	 * @param string        $userId   The caller
	 *
	 * @return void
	 */
	public function __construct(
		public readonly DateTime|null $base,
		public readonly DateTime $savedAt,
		public readonly string|null $writesOn,
		public readonly string $userId,
	) {
	}//end __construct()
}//end class
