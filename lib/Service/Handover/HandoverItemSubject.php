<?php

/**
 * Keepiq - The item and handover an audit entry is about.
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;

/**
 * One handover item together with the handover it belongs to.
 */
final class HandoverItemSubject
{
	/**
	 * @param HandoverItem $item     The item
	 * @param Handover     $handover Its handover
	 */
	public function __construct(
		public readonly HandoverItem $item,
		public readonly Handover $handover,
	) {
	}//end __construct()
}//end class
