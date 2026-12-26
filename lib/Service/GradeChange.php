<?php

/**
 * Keepiq Grade Change
 *
 * The grade a team-folder membership moves to and, optionally, its new
 * use-only flag and end date.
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
 * A membership's new grade and restriction.
 */
final class GradeChange {

	/**
	 * Constructor.
	 *
	 * @param string                $grade       The grade (`read`|`write`|`manage`)
	 * @param ShareRestriction|null $restriction New use-only flag and end date (null = leave them)
	 */
	public function __construct(
		public readonly string $grade,
		public readonly ShareRestriction|null $restriction=null,
	) {
	}//end __construct()
}//end class
