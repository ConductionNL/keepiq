<?php

/**
 * Keepiq Notice Object
 *
 * What a staff notification is about: the object type and id Nextcloud files it under.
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

/**
 * The object a staff notification points at (Nextcloud's setObject pair).
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-are-told-when-an-item-is-shown-and-when-it-is-confirmed-req-hst-003
 */
final class NoticeObject {

	/**
	 * Capture the object.
	 *
	 * @param string $id   The item or request id
	 * @param string $type HandoverNotices::OBJECT_ITEM, HandoverNotices::OBJECT_REQUEST or another object type
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $type = HandoverNotices::OBJECT_ITEM,
	) {
	}//end __construct()
}//end class
