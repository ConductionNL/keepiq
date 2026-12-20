<?php

/**
 * Keepiq Secret Row Window
 *
 * The order and the slice of one secrets listing.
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
 * Sort column, direction and the row slice of a secrets listing. An unknown
 * sort column falls back to name in the mapper.
 *
 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-sort-by-date-last-used
 */
final class SecretRowWindow {

	/**
	 * Capture the window.
	 *
	 * @param string|null $sort      Sort column (name, url, created_at, updated_at, last_used_at); null = name
	 * @param string      $direction Sort direction (asc/desc)
	 * @param integer     $limit     Maximum rows
	 * @param integer     $offset    Row offset
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string|null $sort=null,
		public readonly string $direction='asc',
		public readonly int $limit=1000,
		public readonly int $offset=0,
	) {
	}//end __construct()
}//end class
