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

use DateTime;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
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

	/**
	 * Expire every item still `sent` whose handover's `expires_at` has passed:
	 * set it to `expired` and delete its ciphertext and wrapped key in the same
	 * statement (design D1 point 4, REQ-PHO-008). Shown, confirmed and revoked
	 * items keep their status; their material is already gone.
	 *
	 * @param DateTime $now The moment to compare `expires_at` with
	 *
	 * @return int The number of items expired
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
	 */
	public function expireDue(DateTime $now): int {
		$select = $this->db->getQueryBuilder();
		$select->select('id')
			->from('keepiq_handovers')
			->where($select->expr()->lte('expires_at', $select->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE)));
		$result = $select->executeQuery();
		$handoverIds = array_map(strval(...), $result->fetchFirstColumn());
		$result->closeCursor();

		$expired = 0;
		foreach (array_chunk($handoverIds, 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->update($this->getTableName())
				->set('status', $qb->createNamedParameter('expired'))
				->set('ciphertext', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
				->set('wrapped_key', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
				->where($qb->expr()->in('handover_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('sent')));
			$expired += $qb->executeStatement();
		}

		return $expired;
	}//end expireDue()
}//end class
