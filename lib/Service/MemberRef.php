<?php

/**
 * Keepiq Member Ref
 *
 * Who a team-folder membership is for: a Nextcloud user or a group, by type
 * and ID.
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

/**
 * A team-folder member by type and ID.
 */
final class MemberRef {

	/**
	 * Constructor.
	 *
	 * @param string $type The member type (`user`|`group`)
	 * @param string $id   The Nextcloud user or group ID
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $id,
	) {
	}//end __construct()
}//end class
