<?php

/**
 * Keepiq Secret List Window
 *
 * The order and page of a vault list or search.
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

use OCA\Keepiq\Kernel\Contracts\SecretServiceInterface;

/**
 * The sort and the page window of a vault list or search.
 *
 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
 */
final class SecretListWindow {

	/**
	 * Capture the window.
	 *
	 * @param string|null $sort      The sort column (null = the default order)
	 * @param string      $direction The sort direction
	 * @param int         $page      The 1-based page number
	 * @param int         $limit     The page size
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string|null $sort = null,
		public readonly string $direction = 'asc',
		public readonly int $page = 1,
		public readonly int $limit = SecretServiceInterface::DEFAULT_LIMIT,
	) {
	}//end __construct()
}//end class
