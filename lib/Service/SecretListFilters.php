<?php

/**
 * Keepiq Secret List Filters
 *
 * The narrowing of a vault list or search: folder, type, star and tag.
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
 * Which secrets a vault list or search keeps.
 *
 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
 */
final class SecretListFilters {

	/**
	 * Capture the filters.
	 *
	 * @param string|null $folderId  Only this folder (null = any)
	 * @param string|null $typeId    Only this secret type (null = any)
	 * @param bool|null   $favourite Only the user's starred secrets when true
	 * @param string|null $tag       Only secrets the user tagged with this tag
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string|null $folderId = null,
		public readonly string|null $typeId = null,
		public readonly bool|null $favourite = null,
		public readonly string|null $tag = null,
	) {
	}//end __construct()
}//end class
