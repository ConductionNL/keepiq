<?php

/**
 * Keepiq HandoverItemMapper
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
 * Reads and writes `keepiq_handover_items`.
 *
 * @template-extends QBMapper<HandoverItem>
 *
 * @spec openspec/changes/portal-handover/design.md
 */
class HandoverItemMapper extends QBMapper {
	/**
	 * Constructor.
	 *
	 * @param IDBConnection $db The database connection
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct(db: $db, tableName: 'keepiq_handover_items', entityClass: HandoverItem::class);
	}//end __construct()

	/**
	 * The row with this id, or null.
	 *
	 * @param string $id The UUID
	 *
	 * @return HandoverItem|null
	 *
	 * @spec openspec/changes/portal-handover/design.md
	 */
	public function findById(string $id): ?HandoverItem {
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

	/**
	 * The items of one handover.
	 *
	 * @param string $handoverId The handover UUID
	 *
	 * @return list<HandoverItem>
	 *
	 * @spec openspec/changes/portal-handover/design.md
	 */
	public function findByHandover(string $handoverId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('handover_id', $qb->createNamedParameter($handoverId)))
			->orderBy('id');

		return $this->findEntities(query: $qb);
	}//end findByHandover()
}//end class
