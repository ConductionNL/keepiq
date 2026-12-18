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
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Reads and writes keepiq_handover_items. Every status change is a
 * conditional update on the status it leaves, so two writers cannot both
 * win, and an end status clears the sealed material in the same statement.
 *
 * @extends QBMapper<HandoverItem>
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-recipient-reveals-an-item-once-in-the-portal-without-a-vault-req-pho-004
 */
class HandoverItemMapper extends QBMapper {

	use FindsByStringId;

	/**
	 * Constructor.
	 *
	 * @param IDBConnection $db The database connection
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct(db: $db, tableName: 'keepiq_handover_items', entityClass: HandoverItem::class);
	}//end __construct()

	/**
	 * One item by id.
	 *
	 * @param string $id The item id
	 *
	 * @return HandoverItem
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When it does not exist
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-recipient-reveals-an-item-once-in-the-portal-without-a-vault-req-pho-004
	 */
	public function findById(string $id): HandoverItem {
		return $this->findEntity(query: $this->stringIdQuery(id: $id));
	}//end findById()

	/**
	 * Whether an item id is taken.
	 *
	 * @param string $id The item id
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
	 */
	public function exists(string $id): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$row    = $result->fetch();
		$result->closeCursor();

		return $row !== false;
	}//end exists()

	/**
	 * The items of a set of handovers.
	 *
	 * @param array<int, string> $handoverIds The handover ids
	 *
	 * @return array<int, HandoverItem>
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-client-lists-the-items-of-their-environment-req-pho-006
	 */
	public function findByHandoverIds(array $handoverIds): array {
		if ($handoverIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->in(
					'handover_id',
					$qb->createNamedParameter(array_values(array_unique($handoverIds)), IQueryBuilder::PARAM_STR_ARRAY)
				)
			)
			->orderBy('created_at', 'DESC');

		return $this->findEntities(query: $qb);
	}//end findByHandoverIds()

	/**
	 * Items in one of the given statuses whose expiry lies in a window.
	 *
	 * @param array<int, string> $statuses The statuses
	 * @param DateTime|null      $from     Expiry after this moment, or null for no lower bound
	 * @param DateTime           $until    Expiry on or before this moment
	 *
	 * @return array<int, HandoverItem>
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-an-item-expires-unseen-and-leaves-nothing-behind-req-pho-008
	 */
	public function findExpiringBetween(array $statuses, ?DateTime $from, DateTime $until): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('status', $qb->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->lte('expires_at', $qb->createNamedParameter($until, IQueryBuilder::PARAM_DATETIME_MUTABLE)));
		if ($from !== null) {
			$qb->andWhere($qb->expr()->gt('expires_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_DATETIME_MUTABLE)));
		}

		return $this->findEntities(query: $qb);
	}//end findExpiringBetween()

	/**
	 * Items shown on or before a moment and not confirmed.
	 *
	 * @param DateTime $shownBefore The latest reveal time
	 *
	 * @return array<int, HandoverItem>
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-unconfirmed-and-unseen-items-are-reminded-once-req-hst-004
	 */
	public function findShownBefore(DateTime $shownBefore): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter('shown')))
			->andWhere($qb->expr()->isNull('staff_reminded_at'))
			->andWhere($qb->expr()->lte('revealed_at', $qb->createNamedParameter($shownBefore, IQueryBuilder::PARAM_DATETIME_MUTABLE)));

		return $this->findEntities(query: $qb);
	}//end findShownBefore()

	/**
	 * Items whose revealer or confirmer is a portal subject.
	 *
	 * @param string $subjectRef The portal subject ref
	 *
	 * @return array<int, HandoverItem>
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function findBySubject(string $subjectRef): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->orX(
					$qb->expr()->eq('revealed_by', $qb->createNamedParameter($subjectRef)),
					$qb->expr()->eq('confirmed_by', $qb->createNamedParameter($subjectRef))
				)
			);

		return $this->findEntities(query: $qb);
	}//end findBySubject()

	/**
	 * Change an item's columns only while its status is one of $from. Pass
	 * `status` in $set to move it. Returns the number of rows changed: 1 when
	 * this writer won, 0 when the item had already moved.
	 *
	 * @param string               $id   The item id
	 * @param array<int, string>   $from The statuses the item must be in
	 * @param array<string, mixed> $set  Column => value (string, int, DateTime or null)
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-a-handover-item-moves-only-along-the-allowed-transitions-req-hst-001
	 */
	public function updateWhereStatus(string $id, array $from, array $set): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName());
		foreach ($set as $column => $value) {
			$qb->set($column, $this->parameter(qb: $qb, value: $value));
		}

		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));

		return $qb->executeStatement();
	}//end updateWhereStatus()

	/**
	 * Delete the items of a handover.
	 *
	 * @param string $handoverId The handover id
	 *
	 * @return integer The rows deleted
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function deleteByHandover(string $handoverId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('handover_id', $qb->createNamedParameter($handoverId)));

		return $qb->executeStatement();
	}//end deleteByHandover()

	/**
	 * A typed named parameter for a value.
	 *
	 * @param IQueryBuilder $qb    The query builder
	 * @param mixed         $value The value
	 *
	 * @return \OCP\DB\QueryBuilder\IParameter
	 */
	private function parameter(IQueryBuilder $qb, mixed $value): \OCP\DB\QueryBuilder\IParameter {
		if ($value instanceof DateTime) {
			return $qb->createNamedParameter($value, IQueryBuilder::PARAM_DATETIME_MUTABLE);
		}

		if ($value === null) {
			return $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL);
		}

		if (is_int($value) === true) {
			return $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT);
		}

		return $qb->createNamedParameter((string)$value);
	}//end parameter()
}//end class
