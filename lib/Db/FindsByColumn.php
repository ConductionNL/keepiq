<?php

/**
 * Keepiq FindsByColumn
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

use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * The whole-row query on one column's value, shared by the mappers' typed
 * `findBy*()` lookups.
 *
 * Used by a QBMapper subclass: relies on its `$db` and `getTableName()`.
 * Each mapper runs the query through its own `findEntity()` or `findEntities()`.
 *
 * @spec exclude Persistence read shared by the mappers' single-column lookups
 */
trait FindsByColumn {

	/**
	 * The query for every row whose column equals the value.
	 *
	 * @param string $column The column, a literal of the calling mapper
	 * @param string $value  The value
	 *
	 * @return IQueryBuilder
	 *
	 * @spec exclude Persistence read shared by the mappers' single-column lookups
	 */
	protected function columnQuery(string $column, string $value): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value)));

		return $qb;
	}//end columnQuery()
}//end trait
