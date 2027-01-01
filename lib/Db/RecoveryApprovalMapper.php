<?php

/**
 * Keepiq RecoveryApprovalMapper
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
 * Mapper for RecoveryApproval entities.
 *
 * @extends QBMapper<RecoveryApproval>
 */
class RecoveryApprovalMapper extends QBMapper {
	use FindsByColumn;

	use FindsByStringId;


	/**
	 * Constructor for RecoveryApprovalMapper.
	 *
	 * @param IDBConnection $db The database connection
	 *
	 * @return void
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct(db: $db, tableName: 'keepiq_recovery_approvals', entityClass: RecoveryApproval::class);
	}//end __construct()

	/**
	 * Find a row by id.
	 *
	 * @param string $id The id
	 *
	 * @return RecoveryApproval
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function findById(string $id): RecoveryApproval {
		return $this->findEntity(query: $this->stringIdQuery(id: $id));
	}//end findById()

	/**
	 * The decisions on one request.
	 *
	 * @param string $requestId The request
	 *
	 * @return RecoveryApproval[]
	 */
	public function findByRequest(string $requestId): array {
		return $this->findEntities(query: $this->columnQuery(column: 'request_id', value: $requestId));
	}//end findByRequest()
}//end class
