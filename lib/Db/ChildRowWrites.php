<?php

/**
 * Keepiq ChildRowWrites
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

use Throwable;

/**
 * The writes shared by the mappers of tables whose rows hang off a secret
 * (tags, extra addresses, access requests, privileged marks, broker mints).
 *
 * Used by a QBMapper subclass: relies on its `$db` and `getTableName()`.
 *
 * @spec exclude Persistence writes shared by the per-secret child tables
 */
trait ChildRowWrites {

	/**
	 * Delete every row whose column holds the value.
	 *
	 * @param string $column The column, a literal of the calling mapper
	 * @param string $value  The value
	 *
	 * @return int The rows removed
	 *
	 * @spec exclude Persistence write shared by the per-secret child tables
	 */
	protected function deleteWhere(string $column, string $value): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value)));

		return $qb->executeStatement();
	}//end deleteWhere()

	/**
	 * Replace the rows of one secret, in one transaction: delete them, then
	 * let the caller insert the new ones.
	 *
	 * @param string   $secretId  The secret
	 * @param callable $insertNew Inserts the new rows through the mapper's typed insert()
	 *
	 * @return void
	 *
	 * @throws Throwable When the write fails; nothing is changed then
	 *
	 * @spec exclude Persistence write shared by the per-secret child tables
	 */
	protected function replaceSecretRows(string $secretId, callable $insertNew): void {
		$this->db->beginTransaction();
		try {
			$this->deleteWhere(column: 'secret_id', value: $secretId);
			$insertNew();

			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}//end replaceSecretRows()
}//end trait
