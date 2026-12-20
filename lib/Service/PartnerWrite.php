<?php

/**
 * Keepiq Partner Write
 *
 * The version a write of a federated partner copy stamps, and, for a
 * share-save, the owner's patch it must mirror and the head's values of the
 * fields a restore leaves out of that patch.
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
 * What one write of a partner copy is held to.
 */
final class PartnerWrite {

	/**
	 * Constructor.
	 *
	 * @param DateTime                 $savedAt The save's version, which the share gets unless it already had it
	 * @param array<string,mixed>|null $patch   The share-save's patch of the owner's row, null outside a share-save
	 * @param array<string,?string>    $kept    The head's value of each field a restore leaves out of the patch
	 */
	public function __construct(
		public readonly DateTime $savedAt,
		public readonly array|null $patch=null,
		public readonly array $kept=[],
	) {
	}//end __construct()
}//end class
