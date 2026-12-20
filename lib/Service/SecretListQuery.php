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
	 * @param string|null $folderId Only this folder (null = any)
	 * @param string|null $sort The sort column (null = the default order)
	 * @param string $direction The sort direction
	 * @param int $page The 1-based page number
	 * @param int $limit The page size
	 * @param string|null $typeId Only this secret type (null = any)
	 * @param string $state The trash/archive state (SecretMapper::STATE_*), live by default
	 * @param bool|null $favourite Only the user's starred secrets when true
	 * @param string|null $tag Only secrets the user tagged with this tag
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string|null $folderId = null,
		public readonly string|null $sort = null,
		public readonly string $direction = 'asc',
		public readonly int $page = 1,
		public readonly int $limit = SecretServiceInterface::DEFAULT_LIMIT,
		public readonly string|null $typeId = null,
		public readonly string $state = SecretMapper::STATE_LIVE,
		public readonly bool|null $favourite = null,
		public readonly string|null $tag = null,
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
	 */
	public function ofRoute(array $route): self {
		return new self(
			folderId: $this->optional(value: $route['folderId'] ?? null),
			sort: $this->optional(value: $route['sort'] ?? null),
			direction: (string)($route['direction'] ?? 'asc'),
			page: (int)($route['page'] ?? 1),
			limit: (int)($route['limit'] ?? SecretServiceInterface::DEFAULT_LIMIT),
			typeId: $this->optional(value: $route['typeId'] ?? null),
			state: (string)($route['state'] ?? SecretMapper::STATE_LIVE),
			favourite: in_array(strtolower((string)($route['favourite'] ?? '')), ['1', 'true'], true),
			tag: $this->optional(value: $route['tag'] ?? null)
		);
	}//end ofRoute()

	/**
	 * This query as one user's filter.
	 *
	 * @param string $userId The vault owner
	 *
	 * @return SecretListFilter
	 */
	public function filterFor(string $userId): SecretListFilter {
		return new SecretListFilter(
			ownerType: 'user',
			ownerId: $userId,
			folderId: $this->folderId,
			typeId: $this->typeId,
			state: $this->state,
			favourite: $this->favourite,
			tag: $this->tag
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
