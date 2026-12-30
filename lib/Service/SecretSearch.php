<?php

/**
 * Keepiq Secret Search
 *
 * One vault search: who searches, for what, with which list filters and page.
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
 * A vault search with its page already normalised: the page from 1, the
 * limit clamped.
 *
 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
 */
final class SecretSearch {

	/**
	 * Capture the search.
	 *
	 * @param string          $userId The requesting Nextcloud user ID
	 * @param string          $term   The trimmed search term
	 * @param SecretListQuery $query  The folder, type, star and tag filters
	 * @param int             $page   The 1-based page number
	 * @param int             $limit  The clamped page size
	 *
	 * @return void
	 *
	 * @spec exclude Value-object constructor; no behaviour.
	 */
	public function __construct(
		public readonly string $userId,
		public readonly string $term,
		public readonly SecretListQuery $query,
		public readonly int $page,
		public readonly int $limit,
	) {
	}//end __construct()

	/**
	 * How many hits fill the requested page and every page before it.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
	 */
	public function targetCount(): int {
		return ($this->page * $this->limit);
	}//end targetCount()

	/**
	 * The hits on the requested page.
	 *
	 * @param array<int,mixed> $matched Every hit, in order
	 *
	 * @return array<int,mixed>
	 *
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
	 */
	public function pageOf(array $matched): array {
		return array_slice($matched, (($this->page - 1) * $this->limit), $this->limit);
	}//end pageOf()
}//end class
