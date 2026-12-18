<?php

/**
 * Keepiq Passwork Vault Map Mapper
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
 * Mapper for the keepiq_passwork_vault_map table.
 *
 * @template-extends QBMapper<PassworkVaultMap>
 *
 * @spec openspec/changes/passwork-sync/tasks.md#task-3.2
 */
class PassworkVaultMapMapper extends QBMapper {

	use FindsByStringId;

	/**
	 * Constructor for PassworkVaultMapMapper.
	 *
	 * @param IDBConnection $db The database connection
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct(db: $db, tableName: 'keepiq_passwork_vault_map', entityClass: PassworkVaultMap::class);
	}//end __construct()

	/**
	 * Find a vault map by its UUID.
	 *
	 * @param string $id The vault map UUID
	 *
	 * @return PassworkVaultMap
	 *
	 * @throws DoesNotExistException When no row matches
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function findById(string $id): PassworkVaultMap {
		return $this->findEntity(query: $this->stringIdQuery(id: $id));
	}//end findById()

	/**
	 * The map of one Passwork vault (unique per vault).
	 *
	 * @param string $passworkVaultId The Passwork vault id
	 *
	 * @return PassworkVaultMap
	 *
	 * @throws DoesNotExistException When the vault is not mapped
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function findByPassworkVault(string $passworkVaultId): PassworkVaultMap {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('passwork_vault_id', $qb->createNamedParameter($passworkVaultId)));

		return $this->findEntity(query: $qb);
	}//end findByPassworkVault()

	/**
	 * Every vault map, oldest first.
	 *
	 * @return PassworkVaultMap[]
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function findAllMaps(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->orderBy('created_at', 'ASC');

		return $this->findEntities(query: $qb);
	}//end findAllMaps()

	/**
	 * The enabled vault maps a run syncs, oldest first.
	 *
	 * @return PassworkVaultMap[]
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function findEnabled(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->orderBy('created_at', 'ASC');

		return $this->findEntities(query: $qb);
	}//end findEnabled()

	/**
	 * Disable every vault map at once (stop sync at cutover).
	 *
	 * @return int The number of maps disabled
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	public function disableAll(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('enabled', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL));

		return $qb->executeStatement();
	}//end disableAll()
}//end class
