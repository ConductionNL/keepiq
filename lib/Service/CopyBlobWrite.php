<?php

/**
 * Keepiq Copy Blob Write
 *
 * How one sync writes recipient copies: the version every written row gets,
 * who writes, the fields a restore writes back, and the share rows already
 * judged for this request.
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
 * The context of one ShareSyncService::writeCopyBlobs() call.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-sync-on-update
 */
final class CopyBlobWrite {

	/**
	 * Capture the write.
	 *
	 * @param DateTime             $savedAt  The version every written row gets
	 * @param string               $writerId The caller
	 * @param string[]             $restored The fields a restore writes back from a version, which replace no exposed value
	 * @param JudgedShareRows|null $judged   The source's rows already judged for this request, or null to read them
	 *
	 * @return void
	 */
	public function __construct(
		public readonly DateTime $savedAt,
		public readonly string $writerId,
		public readonly array $restored = [],
		public readonly ?JudgedShareRows $judged = null,
	) {
	}//end __construct()
}//end class
