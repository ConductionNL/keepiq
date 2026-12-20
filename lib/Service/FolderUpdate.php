<?php

/**
 * Keepiq Folder Update
 *
 * One update request for a folder: an optional rename, an optional move and
 * the presentation attributes whose keys the request carried, for the user
 * who asked.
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
 * What one folder update request asks for.
 */
final class FolderUpdate {

	/**
	 * Constructor.
	 *
	 * @param string                    $folderId         The folder ID
	 * @param string                    $userId           The requesting Nextcloud user ID
	 * @param string|null               $name             The new name (null = no rename)
	 * @param string|null               $parentId         The new parent (when moving; null = root)
	 * @param bool                      $move             Whether parentId is a move instruction
	 * @param array<string,string|null> $attributeChanges The presentation attributes to apply
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The move flag carries the
	 *   same re-parent-to-root distinction the endpoint itself makes.
	 */
	public function __construct(
		public readonly string $folderId,
		public readonly string $userId,
		public readonly string|null $name,
		public readonly string|null $parentId,
		public readonly bool $move,
		public readonly array $attributeChanges,
	) {
	}//end __construct()
}//end class
