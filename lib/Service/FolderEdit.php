<?php

/**
 * Keepiq Folder Edit
 *
 * What one folder update request changes: an optional rename, an optional
 * move and the presentation attributes whose keys the request carried.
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
 * The rename, move and attribute changes of a FolderUpdate.
 */
final class FolderEdit {

	/**
	 * Constructor.
	 *
	 * @param string|null               $name             The new name (null = no rename)
	 * @param string|null               $parentId         The new parent (when moving; null = root)
	 * @param bool                      $move             Whether parentId is a move instruction
	 * @param array<string,string|null> $attributeChanges The presentation attributes to apply
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The move flag carries the
	 *   same re-parent-to-root distinction the endpoint itself makes.
	 */
	public function __construct(
		public readonly string|null $name,
		public readonly string|null $parentId,
		public readonly bool $move,
		public readonly array $attributeChanges,
	) {
	}//end __construct()
}//end class
