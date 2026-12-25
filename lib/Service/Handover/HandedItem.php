<?php

/**
 * Keepiq Handed Item
 *
 * One handover item together with the handover it belongs to.
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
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

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;

/**
 * An item and its handover, the pair an item's audit entry describes.
 *
 * @spec openspec/changes/portal-handover/specs/secret-audit-trail/spec.md#requirement-handover-audit-entries-name-the-portal-subject-and-hold-no-secret-material
 */
final class HandedItem {

	/**
	 * Capture the pair.
	 *
	 * @param HandoverItem $item     The item
	 * @param Handover     $handover The handover it belongs to
	 *
	 * @return void
	 */
	public function __construct(
		public readonly HandoverItem $item,
		public readonly Handover $handover,
	) {
	}//end __construct()
}//end class
