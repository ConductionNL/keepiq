<?php

/**
 * Keepiq Type Edit
 *
 * What an edit of a custom item type changes: its new label and, optionally,
 * its new field list.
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
 * The input of SecretTypeService::updateType().
 */
final class TypeEdit {

	/**
	 * Constructor.
	 *
	 * @param string            $label  The new label
	 * @param array<mixed>|null $fields The new field list, or null to keep it (admin-18)
	 */
	public function __construct(
		public readonly string $label,
		public readonly array|null $fields=null,
	) {
	}//end __construct()
}//end class
