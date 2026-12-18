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

use DateTime;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Reads and writes keepiq_handovers.
 *
 * @extends QBMapper<Handover>
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
 */
class HandoverMapper extends QBMapper {

	use FindsByStringId;

	/**
	 * Constructor.
	 *
	 * @param IDBConnection $db The database connection
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct(db: $db, tableName: 'keepiq_handovers', entityClass: Handover::class);
	}//end __construct()

	/**
	 * One handover by id.
	 *
	 * @param string $id The handover id
	 *
	 * @return Handover
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When it does not exist
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
	 */
	public function findById(string $id): Handover {
		return $this->findEntity(query: $this->stringIdQuery(id: $id));
	}//end findById()

	/**
	 * Handovers by id, keyed by id.
	 *
	 * @param array<int, string> $ids The handover ids
	 *
	 * @return array<string, Handover>
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-client-lists-the-items-of-their-environment-req-pho-006
	 */
	public function findByIds(array $ids): array {
		if ($ids === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter(array_values(array_unique($ids)), IQueryBuilder::PARAM_STR_ARRAY)));

		$byId = [];
		foreach ($this->findEntities(query: $qb) as $handover) {
			$byId[$handover->getId()] = $handover;
		}

		return $byId;
	}//end findByIds()

	/**
	 * The handovers to one client organisation, newest first.
	 *
	 * @param string $clientOrganisationId The pipelinq client uuid
	 *
	 * @return array<int, Handover>
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-portal-request-reaches-only-items-of-its-own-client-and-recipient-req-pho-005b
	 */
	public function findByClient(string $clientOrganisationId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('client_organisation_id', $qb->createNamedParameter($clientOrganisationId)))
			->orderBy('created_at', 'DESC');

		return $this->findEntities(query: $qb);
	}//end findByClient()

	/**
	 * Handovers created on or after a moment, newest first.
	 *
	 * @param DateTime $since The earliest creation time
	 *
	 * @return array<int, Handover>
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
	 */
	public function findCreatedSince(DateTime $since): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->gte('created_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_DATETIME_MUTABLE)))
			->orderBy('created_at', 'DESC');

		return $this->findEntities(query: $qb);
	}//end findCreatedSince()

	/**
	 * Handovers created before a moment, oldest first, at most $limit.
	 *
	 * @param DateTime $before The cut-off
	 * @param integer  $limit  The batch size
	 *
	 * @return array<int, Handover>
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function findCreatedBefore(DateTime $before, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_DATETIME_MUTABLE)))
			->orderBy('created_at', 'ASC')
			->setMaxResults($limit);

		return $this->findEntities(query: $qb);
	}//end findCreatedBefore()

	/**
	 * Every handover naming a portal subject among its recipients.
	 *
	 * @param string $subjectRef The portal subject ref
	 *
	 * @return array<int, Handover>
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function findNamingSubject(string $subjectRef): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->like('recipients', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($subjectRef) . '%')));

		return $this->findEntities(query: $qb);
	}//end findNamingSubject()
}//end class
