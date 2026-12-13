<?php

/**
 * Keepiq HandoverMapper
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

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * Reads and writes `keepiq_handovers`.
 *
 * @template-extends QBMapper<Handover>
 *
 * @spec openspec/changes/portal-handover/design.md
 */
class HandoverMapper extends QBMapper {
	/**
	 * Constructor.
	 *
	 * @param IDBConnection $db The database connection
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct(db: $db, tableName: 'keepiq_handovers', entityClass: Handover::class);
	}//end __construct()

	/**
	 * The row with this id, or null.
	 *
	 * @param string $id The UUID
	 *
	 * @return Handover|null
	 *
	 * @spec openspec/changes/portal-handover/design.md
	 */
	public function findById(string $id): ?Handover {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));

		try {
			return $this->findEntity(query: $qb);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		}
	}//end findById()
}//end class
