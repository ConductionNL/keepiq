<?php

/**
 * Keepiq RepointsPartners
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
 * The partner queries shared by the federated share tables (outbound and inbound).
 *
 * Used by a QBMapper subclass whose table has a `partner_id` column: relies on
 * its `$db` and `getTableName()`.
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-re-added-partner-takes-its-shares-back
 */
trait RepointsPartners {

	/**
	 * The query for every row whose partner is none of the given ones: its partner was removed.
	 *
	 * @param string[] $partnerIds The partners that exist
	 *
	 * @return IQueryBuilder
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-re-added-partner-takes-its-shares-back
	 */
	protected function withoutPartnerQuery(array $partnerIds): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName());
		if ($partnerIds !== []) {
			$qb->where($qb->expr()->notIn('partner_id', $qb->createNamedParameter(array_values($partnerIds), IQueryBuilder::PARAM_STR_ARRAY)));
		}

		return $qb;
	}//end withoutPartnerQuery()

	/**
	 * Point one row at a partner, only while it still names the partner it was read with.
	 *
	 * @param FederatedShare|FederatedInbound $row The row as read, with the partner id it names now
	 * @param string                          $to  The partner id it names after
	 *
	 * @return int The rows changed, 0 or 1
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-re-added-partner-takes-its-shares-back
	 */
	public function repointPartner(FederatedShare|FederatedInbound $row, string $to): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('partner_id', $qb->createNamedParameter($to))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((string)$row->getId())))
			->andWhere($qb->expr()->eq('partner_id', $qb->createNamedParameter((string)$row->getPartnerId())));

		return $qb->executeStatement();
	}//end repointPartner()
}//end trait
