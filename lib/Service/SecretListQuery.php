<?php

/**
 * Keepiq Secret List Query
 *
 * One page of a user's vault list or search: the folder, type, star and tag
 * filters, the trash/archive state, the sort and the page window.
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

use OCA\Keepiq\Db\SecretListFilter;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Kernel\Contracts\SecretServiceInterface;

/**
 * The filters, sort and window of a vault list or search request.
 *
 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
 */
final class SecretListQuery {

	/**
	 * Capture the query.
	 *
	 * @param SecretListFilters $filters The folder, type, star and tag filters
	 * @param SecretListWindow  $window  The sort and the page window
	 * @param string            $state   The trash/archive state (SecretMapper::STATE_*), live by default
	 *
	 * @return void
	 */
	public function __construct(
		public readonly SecretListFilters $filters = new SecretListFilters(),
		public readonly SecretListWindow $window = new SecretListWindow(),
		public readonly string $state = SecretMapper::STATE_LIVE,
	) {
	}//end __construct()

	/**
	 * The query of the list route's query string, built on an empty query
	 * (an instance method, so callers need no static access). `favourite`
	 * arrives as a string; only '1' and 'true' ask for starred secrets.
	 *
	 * @param array<string,mixed> $route The route parameters: folderId, sort, direction, page, limit, typeId,
	 *                                   state, favourite, tag
	 *
	 * @return self
	 *
	 * @spec openspec/specs/vault-list-organisation/spec.md
	 */
	public function ofRoute(array $route): self {
		return new self(
			filters: $this->filtersOf(route: $route),
			window: new SecretListWindow(
				sort: $this->optional(value: $route['sort'] ?? null),
				direction: (string)($route['direction'] ?? 'asc'),
				page: (int)($route['page'] ?? 1),
				limit: (int)($route['limit'] ?? SecretServiceInterface::DEFAULT_LIMIT)
			),
			state: (string)($route['state'] ?? SecretMapper::STATE_LIVE)
		);
	}//end ofRoute()

	/**
	 * The filter fields of the route parameters.
	 *
	 * @param array<string,mixed> $route The route parameters
	 *
	 * @return SecretListFilters
	 */
	private function filtersOf(array $route): SecretListFilters {
		return new SecretListFilters(
			folderId: $this->optional(value: $route['folderId'] ?? null),
			typeId: $this->optional(value: $route['typeId'] ?? null),
			favourite: in_array(strtolower((string)($route['favourite'] ?? '')), ['1', 'true'], true),
			tag: $this->optional(value: $route['tag'] ?? null)
		);
	}//end filtersOf()

	/**
	 * This query as one user's filter.
	 *
	 * @param string $userId The vault owner
	 *
	 * @return SecretListFilter
	 *
	 * @spec openspec/specs/vault-list-organisation/spec.md
	 */
	public function filterFor(string $userId): SecretListFilter {
		return new SecretListFilter(
			ownerType: 'user',
			ownerId: $userId,
			folderId: $this->filters->folderId,
			typeId: $this->filters->typeId,
			state: $this->state,
			favourite: $this->filters->favourite,
			tag: $this->filters->tag
		);
	}//end filterFor()

	/**
	 * A route value as an optional string.
	 *
	 * @param mixed $value The route value
	 *
	 * @return string|null
	 */
	private function optional(mixed $value): ?string {
		if ($value === null) {
			return null;
		}

		return (string)$value;
	}//end optional()
}//end class
