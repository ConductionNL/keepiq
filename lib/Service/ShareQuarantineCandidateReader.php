<?php

/**
 * Keepiq Share Quarantine Candidate Reader
 *
 * Reads the share rows the ShareQuarantineScanner judges: live, unjudged
 * rows whose copy was created before the row or has a `secret.created` audit
 * entry. Every server-minted copy shares its row's second and has no such
 * entry, so this leaves out nearly every legitimate row in SQL. The scanner
 * pages through them by row id, or reads one row to judge it on the spot.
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

use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Reads the quarantine scan's candidate rows.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-planted-share-rows-are-quarantined
 */
class ShareQuarantineCandidateReader
{

	/**
	 * The share targets table.
	 *
	 * @var string
	 */
	private const TABLE = 'keepiq_share_targets';

	/**
	 * The secrets table.
	 *
	 * @var string
	 */
	private const SECRETS_TABLE = 'keepiq_secrets';

	/**
	 * The audit log table.
	 *
	 * @var string
	 */
	private const AUDIT_TABLE = 'keepiq_audit_log';

	/**
	 * Constructor.
	 *
	 * @param IDBConnection $db       The database connection
	 * @param int           $pageSize Candidate rows read per page
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private IDBConnection $db,
		private int $pageSize,
	) {
	}//end __construct()

	/**
	 * One page of candidates after the given row id, in row id order.
	 *
	 * @param string $after The last row id of the previous page ('' for the first)
	 *
	 * @return list<array<string,string>> Rows keyed id, sourceSecretId, targetUserId, secretId, createdBy,
	 *                                    rowCreatedAt, copyCreatedAt, createdAsSecret ('1' or '0'),
	 *                                    copyUseOnly ('1' or '0') and copyAccessEndsAt ('' when none)
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-planted-share-rows-are-quarantined
	 */
	public function page(string $after): array {
		$qb = $this->query();
		$qb->andWhere($qb->expr()->gt('st.id', $qb->createNamedParameter($after)))
			->orderBy('st.id', 'ASC')
			->setMaxResults($this->pageSize);

		return $this->rows(qb: $qb);
	}//end page()

	/**
	 * The one row with this id, when it is a candidate.
	 *
	 * @param string $id The share-target row id
	 *
	 * @return array<string,string>|null The row as page() reads it, or null when it is no candidate
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-planted-share-rows-are-quarantined
	 */
	public function one(string $id): ?array {
		$qb = $this->query();
		$qb->andWhere($qb->expr()->eq('st.id', $qb->createNamedParameter($id)));

		return ($this->rows(qb: $qb)[0] ?? null);
	}//end one()

	/**
	 * The rows a candidate query returns.
	 *
	 * @param IQueryBuilder $qb The candidate query
	 *
	 * @return list<array<string,string>> Rows as page() describes them
	 */
	private function rows(IQueryBuilder $qb): array {
		$rows   = [];
		$result = $qb->executeQuery();
		while (($row = $result->fetch()) !== false) {
			$rows[] = $this->candidate(row: $row);
		}

		$result->closeCursor();

		return $rows;
	}//end rows()

	/**
	 * One fetched row as page() describes it.
	 *
	 * @param array<string,mixed> $row The fetched row, under the query's aliases
	 *
	 * @return array<string,string>
	 */
	private function candidate(array $row): array {
		return [
			'id' => (string)$row['id'],
			'sourceSecretId' => (string)$row['source_secret_id'],
			'targetUserId' => (string)$row['target_user_id'],
			'secretId' => (string)$row['secret_id'],
			'createdBy' => (string)$row['created_by'],
			'rowCreatedAt' => (string)$row['row_created_at'],
			'copyCreatedAt' => (string)$row['copy_created_at'],
			'createdAsSecret' => (string)(int)($row['created_entry_id'] !== null),
			'copyUseOnly' => (string)(int)(bool)$row['copy_use_only'],
			'copyAccessEndsAt' => ((new StoredDateTime())->parse(value: (string)$row['copy_access_expires_at'])?->format(DATE_ATOM) ?? ''),
		];
	}//end candidate()

	/**
	 * The candidate query: live, unjudged rows whose copy was created before
	 * the row or has a `secret.created` entry.
	 *
	 * @return IQueryBuilder
	 */
	private function query(): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		$this->selectColumns(qb: $qb);
		$qb->from(self::TABLE, 'st')
			->innerJoin('st', self::SECRETS_TABLE, 's', $qb->expr()->eq('s.id', 'st.secret_id'))
			// The copy's `secret.created` entry, which no server-minted copy has.
			->leftJoin('st', self::AUDIT_TABLE, 'c', $this->createdEntryCondition(qb: $qb));
		$this->whereUnjudgedCandidate(qb: $qb);

		return $qb;
	}//end query()

	/**
	 * Keep the live, unjudged rows whose copy predates the row or has a
	 * `secret.created` entry.
	 *
	 * @param IQueryBuilder $qb The candidate query
	 *
	 * @return void
	 */
	private function whereUnjudgedCandidate(IQueryBuilder $qb): void {
		$qb->where($qb->expr()->isNull('st.quarantined_at'))
			->andWhere($qb->expr()->isNull('st.quarantine_reason'))
			->andWhere(
				$qb->expr()->orX(
					$qb->expr()->lt('s.created_at', 'st.created_at'),
					$qb->expr()->isNotNull('c.id')
				)
			);
	}//end whereUnjudgedCandidate()

	/**
	 * Select the row's columns and, under their aliases, the copy's dates and
	 * use-only flag and the id of its `secret.created` entry.
	 *
	 * @param IQueryBuilder $qb The candidate query
	 *
	 * @return void
	 */
	private function selectColumns(IQueryBuilder $qb): void {
		$qb->select('st.id', 'st.source_secret_id', 'st.target_user_id', 'st.secret_id', 'st.created_by')
			->selectAlias('st.created_at', 'row_created_at')
			->selectAlias('s.created_at', 'copy_created_at')
			->selectAlias('s.use_only', 'copy_use_only')
			->selectAlias('s.access_expires_at', 'copy_access_expires_at')
			->selectAlias('c.id', 'created_entry_id');
	}//end selectColumns()

	/**
	 * The join condition for the copy's `secret.created` audit entry.
	 *
	 * @param IQueryBuilder $qb The candidate query
	 *
	 * @return ICompositeExpression
	 */
	private function createdEntryCondition(IQueryBuilder $qb): ICompositeExpression {
		return $qb->expr()->andX(
			$qb->expr()->eq('c.object_type', $qb->createNamedParameter('secret')),
			$qb->expr()->eq('c.object_id', 'st.secret_id'),
			$qb->expr()->eq('c.event_type', $qb->createNamedParameter(AuditEventTypes::SECRET_CREATED))
		);
	}//end createdEntryCondition()
}//end class
