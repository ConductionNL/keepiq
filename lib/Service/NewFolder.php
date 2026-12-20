<?php

/**
 * Keepiq New Folder
 *
 * What a new folder is: its name, its parent (null = root) and its optional
 * custom icon and color keys. Who owns it travels beside it.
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
 * The input of FolderService::create() and FolderTreeService::create().
 */
final class NewFolder {

	/**
	 * Constructor.
	 *
	 * @param string      $name        The folder name (no slashes)
	 * @param string|null $parentId    The parent folder ID (null = root)
	 * @param string|null $customIcon  Optional custom icon key
	 * @param string|null $customColor Optional custom color key
	 */
	public function __construct(
		public readonly string $name,
		public readonly string|null $parentId=null,
		public readonly string|null $customIcon=null,
		public readonly string|null $customColor=null,
	) {
	}//end __construct()
}//end class
