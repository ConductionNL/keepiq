<?php

/**
 * Keepiq RotationRequestMapper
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
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Reads and writes keepiq_rotation_requests.
 *
 * @extends QBMapper<RotationRequest>
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-client-administrator-requests-rotation-of-a-received-item-req-crr-001
 */
class RotationRequestMapper extends QBMapper {

	use FindsByStringId;

	/**
	 * The states of a request that still runs.
	 *
	 * @var array<int, string>
	 */
	public const OPEN_STATES = ['open', 'in_progress', 'handed_over'];

	/**
	 * Constructor.
	 *
	 * @param IDBConnection $db The database connection
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct(db: $db, tableName: 'keepiq_rotation_requests', entityClass: RotationRequest::class);
	}//end __construct()

	/**
	 * One request by id.
	 *
	 * @param string $id The request id
	 *
	 * @return RotationRequest
	 *
	 * @throws DoesNotExistException When it does not exist
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function findById(string $id): RotationRequest {
		return $this->findEntity(query: $this->stringIdQuery(id: $id));
	}//end findById()

	/**
	 * The running requests for a set of items.
	 *
	 * @param array<int, string> $itemIds The item ids
	 *
	 * @return array<int, RotationRequest>
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-closes-when-the-follow-up-is-confirmed-req-crr-005
	 */
	public function findOpenByItemIds(array $itemIds): array {
		if ($itemIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('item_id', $qb->createNamedParameter(array_values(array_unique($itemIds)), IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->in('state', $qb->createNamedParameter(self::OPEN_STATES, IQueryBuilder::PARAM_STR_ARRAY)));

		return $this->findEntities(query: $qb);
	}//end findOpenByItemIds()

	/**
	 * Every request for a set of items, newest first.
	 *
	 * @param array<int, string> $itemIds The item ids
	 *
	 * @return array<int, RotationRequest>
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-closes-when-the-follow-up-is-confirmed-req-crr-005
	 */
	public function findByItemIds(array $itemIds): array {
		if ($itemIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('item_id', $qb->createNamedParameter(array_values(array_unique($itemIds)), IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('created_at', 'DESC');

		return $this->findEntities(query: $qb);
	}//end findByItemIds()

	/**
	 * The request a follow-up handover answers, when it still waits for it.
	 *
	 * @param string $handoverId The follow-up handover id
	 *
	 * @return RotationRequest|null
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-closes-when-the-follow-up-is-confirmed-req-crr-005
	 */
	public function findHandedOverByFollowUp(string $handoverId): ?RotationRequest {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('follow_up_handover_id', $qb->createNamedParameter($handoverId)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter('handed_over')));

		try {
			return $this->findEntity(query: $qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}//end findHandedOverByFollowUp()

	/**
	 * Every request in one of the given states, newest first.
	 *
	 * @param array<int, string> $states The states
	 *
	 * @return array<int, RotationRequest>
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
	 */
	public function findByStates(array $states): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('state', $qb->createNamedParameter($states, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('created_at', 'DESC');

		return $this->findEntities(query: $qb);
	}//end findByStates()

	/**
	 * How many references start with a prefix (for the yearly sequence).
	 *
	 * @param string $prefix The prefix, for example "RV-2026-"
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-client-administrator-requests-rotation-of-a-received-item-req-crr-001
	 */
	public function countWithPrefix(string $prefix): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'n'))
			->from($this->getTableName())
			->where($qb->expr()->like('reference', $qb->createNamedParameter($this->db->escapeLikeParameter($prefix) . '%')));
		$result = $qb->executeQuery();
		$count  = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}//end countWithPrefix()

	/**
	 * Delete the requests about a set of items.
	 *
	 * @param array<int, string> $itemIds The item ids
	 *
	 * @return integer The rows deleted
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function deleteByItemIds(array $itemIds): int {
		if ($itemIds === []) {
			return 0;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->in('item_id', $qb->createNamedParameter(array_values($itemIds), IQueryBuilder::PARAM_STR_ARRAY)));

		return $qb->executeStatement();
	}//end deleteByItemIds()

	/**
	 * Requests whose requester or a notified administrator is a portal subject.
	 *
	 * @param string $subjectRef The portal subject ref
	 *
	 * @return array<int, RotationRequest>
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function findNamingSubject(string $subjectRef): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where(
				$qb->expr()->orX(
					$qb->expr()->eq('requested_by', $qb->createNamedParameter($subjectRef)),
					$qb->expr()->like('notify', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($subjectRef) . '%'))
				)
			);

		return $this->findEntities(query: $qb);
	}//end findNamingSubject()
}//end class
