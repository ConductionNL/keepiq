<?php

/**
 * Keepiq Folder Place
 *
 * Where a folder sits among its siblings: its owner type, its owner and its
 * parent folder (null at root level). Sibling folder names are unique per
 * place.
 *
 * @category Db
 * @package  OCA\Keepiq\Db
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

namespace OCA\Keepiq\Db;

/**
 * A folder's owner and parent.
 */
final class FolderPlace {

	/**
	 * Constructor.
	 *
	 * @param string      $ownerType The owner type
	 * @param string      $ownerId   The owner ID
	 * @param string|null $parentId  The parent folder ID, or null for root level
	 */
	public function __construct(
		public readonly string $ownerType,
		public readonly string $ownerId,
		public readonly string|null $parentId,
	) {
	}//end __construct()
}//end class
