<?php

/**
 * Keepiq Passwork Item Map Mapper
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
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapper for the keepiq_passwork_item_map table.
 *
 * @template-extends QBMapper<PassworkItemMap>
 *
 * @spec openspec/changes/passwork-sync/tasks.md#task-3.2
 */
class PassworkItemMapMapper extends QBMapper {

	use FindsByStringId;

	/**
	 * Constructor for PassworkItemMapMapper.
	 *
	 * @param IDBConnection $db The database connection
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct(db: $db, tableName: 'keepiq_passwork_item_map', entityClass: PassworkItemMap::class);
	}//end __construct()

	/**
	 * Find an item map by its UUID.
	 *
	 * @param string $id The item map UUID
	 *
	 * @return PassworkItemMap
	 *
	 * @throws DoesNotExistException When no row matches
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function findById(string $id): PassworkItemMap {
		return $this->findEntity(query: $this->stringIdQuery(id: $id));
	}//end findById()

	/**
	 * The map of one Passwork item (unique per item).
	 *
	 * @param string $passworkItemId The Passwork item id
	 *
	 * @return PassworkItemMap
	 *
	 * @throws DoesNotExistException When the item was never synced
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function findByPassworkItem(string $passworkItemId): PassworkItemMap {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('passwork_item_id', $qb->createNamedParameter($passworkItemId)));

		return $this->findEntity(query: $qb);
	}//end findByPassworkItem()

	/**
	 * Every item synced through one vault map, so a run can trash the ones a
	 * full listing no longer has (D5).
	 *
	 * @param string $vaultMapId The vault map UUID
	 *
	 * @return PassworkItemMap[]
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function findByVaultMap(string $vaultMapId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('vault_map_id', $qb->createNamedParameter($vaultMapId)))
			->orderBy('passwork_item_id', 'ASC');

		return $this->findEntities(query: $qb);
	}//end findByVaultMap()

	/**
	 * When each of these secrets last synced from Passwork, for the From Passwork marker.
	 *
	 * Trashed rows are left out: their secret no longer comes from a live item.
	 *
	 * @param array<int, string> $secretIds The secret UUIDs of one list page
	 *
	 * @return array<string, string> Secret UUID => last run (ISO 8601)
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	public function syncedAtBySecret(array $secretIds): array {
		$synced = [];
		foreach (array_chunk(array_values(array_unique($secretIds)), 500) as $chunk) {
			$synced = array_merge($synced, $this->syncedAtOfChunk(secretIds: $chunk));
		}

		return $synced;
	}//end syncedAtBySecret()

	/**
	 * One query of {@see syncedAtBySecret()}, for at most 500 secrets.
	 *
	 * @param array<int, string> $secretIds The secret UUIDs
	 *
	 * @return array<string, string> Secret UUID => last run (ISO 8601)
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	private function syncedAtOfChunk(array $secretIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('secret_id', 'last_run_at')
			->from($this->getTableName())
			->where($qb->expr()->in('secret_id', $qb->createNamedParameter($secretIds, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->neq('fingerprint', $qb->createNamedParameter('trashed')));
		$result = $qb->executeQuery();
		$synced = [];
		while (($row = $result->fetch()) !== false) {
			$synced[(string) $row['secret_id']] = (new DateTime((string) $row['last_run_at']))->format(format: 'c');
		}

		$result->closeCursor();
		return $synced;
	}//end syncedAtOfChunk()

	/**
	 * Drop the map rows of a deleted secret (delete cascade; idempotent).
	 *
	 * @param string $secretId The secret UUID
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function deleteBySecret(string $secretId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('secret_id', $qb->createNamedParameter($secretId)));
		$qb->executeStatement();
	}//end deleteBySecret()

	/**
	 * Drop the item rows of a removed vault map (idempotent).
	 *
	 * @param string $vaultMapId The vault map UUID
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function deleteByVaultMap(string $vaultMapId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('vault_map_id', $qb->createNamedParameter($vaultMapId)));
		$qb->executeStatement();
	}//end deleteByVaultMap()
}//end class
