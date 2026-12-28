<?php

/**
 * Keepiq Share Target Mapper
 *
 * Database mapper for share target entities.
 *
 * @category Db
 * @package  OCA\Keepiq\Db
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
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
use OCP\IDBConnection;

/**
 * Mapper for ShareTarget entities.
 *
 * Every finder and exists-check sees live rows only: a quarantined row
 * (GHSA-m5p9-6pw7-pf3g) is not a share to any runtime path. Only
 * QuarantinedShareTargetMapper returns quarantined rows. The row-only deletes
 * match quarantined rows too: they never touch a copy.
 *
 * @extends QBMapper<ShareTarget>
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods) 12 against a threshold of 10.
 *   A mapper's public surface is its query set: findPage() lets the share quarantine scan job resolve every live copy a page at a time,
 *   and deleteBySourceSecretExcept() lets account deletion keep the delegate's row;
 *   splitting share-row queries across two mappers over one table would only move them.
 */
class ShareTargetMapper extends QBMapper {
	use ExpiringGrantQueries;

	/**
	 * Constructor for ShareTargetMapper.
	 *
	 * @param IDBConnection $db The database connection
	 *
	 * @return void
	 */
	public function __construct(IDBConnection $db) {
		parent::__construct(db: $db, tableName: 'keepiq_share_targets', entityClass: ShareTarget::class);
	}//end __construct()

	/**
	 * Find a live share target by its UUID.
	 *
	 * @param string $id The share target ID
	 *
	 * @return ShareTarget
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function findById(string $id): ShareTarget {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->isNull('quarantined_at'));

		return $this->findEntity(query: $qb);
	}//end findById()

	/**
	 * Find all live share targets for a given source secret.
	 *
	 * @param string $sourceSecretId The owner's source secret ID
	 *
	 * @return ShareTarget[]
	 */
	public function findBySourceSecret(string $sourceSecretId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('source_secret_id', $qb->createNamedParameter($sourceSecretId)))
			->andWhere($qb->expr()->isNull('quarantined_at'));

		return $this->findEntities(query: $qb);
	}//end findBySourceSecret()

	/**
	 * Find all live share targets for a given recipient user.
	 *
	 * @param string $targetUserId The recipient Nextcloud user ID
	 *
	 * @return ShareTarget[]
	 */
	public function findByTargetUser(string $targetUserId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('target_user_id', $qb->createNamedParameter($targetUserId)))
			->andWhere($qb->expr()->isNull('quarantined_at'));

		return $this->findEntities(query: $qb);
	}//end findByTargetUser()

	/**
	 * The share rows whose recipient copy is sealed under a suite, for one recipient.
	 *
	 * Quarantined rows are included: a revoked suite leaves no readable copy behind.
	 *
	 * @param string $targetUserId The recipient Nextcloud user ID
	 * @param string $suiteId      The revoked suite the copies are sealed under
	 *
	 * @return ShareTarget[]
	 *
	 * @spec openspec/specs/user-sharing/spec.md
	 */
	public function findByTargetUserAndSuite(string $targetUserId, string $suiteId): array {
		$qb = $this->db->getQueryBuilder();
		$sub = $this->db->getQueryBuilder();
		$sub->select('id')
			->from('keepiq_secrets')
			->where($sub->expr()->eq('encryption_suite_id', $qb->createNamedParameter($suiteId)));

		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('target_user_id', $qb->createNamedParameter($targetUserId)))
			->andWhere($qb->expr()->in('secret_id', $qb->createFunction($sub->getSQL())));

		return $this->findEntities(query: $qb);
	}//end findByTargetUserAndSuite()

	/**
	 * One page of live share targets, by id.
	 *
	 * @param string $after The last id of the previous page ('' for the first)
	 * @param int    $limit The page size
	 *
	 * @return ShareTarget[]
	 */
	public function findPage(string $after, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->gt('id', $qb->createNamedParameter($after)))
			->andWhere($qb->expr()->isNull('quarantined_at'))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);

		return $this->findEntities(query: $qb);
	}//end findPage()

	/**
	 * Delete all share targets for a given source secret (cascade).
	 *
	 * @param string $sourceSecretId The source secret ID
	 *
	 * @return void
	 */
	public function deleteBySourceSecret(string $sourceSecretId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('source_secret_id', $qb->createNamedParameter($sourceSecretId)));

		$qb->executeStatement();
	}//end deleteBySourceSecret()

	/**
	 * Delete every share target of a source secret but one.
	 *
	 * @param string $sourceSecretId The source secret ID
	 * @param string $keepId         The share target to keep
	 *
	 * @return void
	 *
	 * @spec openspec/specs/gdpr-compliance/spec.md#requirement-shared-secret-semantics-on-account-deletion
	 */
	public function deleteBySourceSecretExcept(string $sourceSecretId, string $keepId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('source_secret_id', $qb->createNamedParameter($sourceSecretId)))
			->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($keepId)));

		$qb->executeStatement();
	}//end deleteBySourceSecretExcept()

	/**
	 * Find the live share target identifying a (source secret, recipient user)
	 * pair.
	 *
	 * Used by the authorization path before creating a new share to enforce
	 * the "one share per recipient per source secret" invariant.
	 *
	 * @param string $sourceSecretId The owner's source secret ID
	 * @param string $targetUserId The recipient Nextcloud user ID
	 *
	 * @return ShareTarget
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 *
	 * @spec openspec/changes/implement-user-sharing/tasks.md#2.2
	 */
	public function findBySourceSecretAndTargetUser(string $sourceSecretId, string $targetUserId): ShareTarget {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('source_secret_id', $qb->createNamedParameter($sourceSecretId)))
			->andWhere($qb->expr()->eq('target_user_id', $qb->createNamedParameter($targetUserId)))
			->andWhere($qb->expr()->isNull('quarantined_at'));

		return $this->findEntity(query: $qb);
	}//end findBySourceSecretAndTargetUser()

	/**
	 * Whether $createdBy already holds a live DIRECT share (no group share, no
	 * team folder) of any secret with $targetUserId. Drives the keepiq#818
	 * proof exemption: a share to a recipient the caller already shares with
	 * directly needs no vault-key proof, a share to anyone else does. Group and
	 * team folder rows do not count, because those are created without a proof.
	 *
	 * @param string $createdBy    The sharing user
	 * @param string $targetUserId The recipient
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-sharing-with-a-new-party-requires-a-verified-key-proof
	 */
	public function hasDirectShareBetween(string $createdBy, string $targetUserId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('created_by', $qb->createNamedParameter($createdBy)))
			->andWhere($qb->expr()->eq('target_user_id', $qb->createNamedParameter($targetUserId)))
			->andWhere($qb->expr()->isNull('group_share_id'))
			->andWhere($qb->expr()->isNull('team_folder_id'))
			->andWhere($qb->expr()->isNull('quarantined_at'))
			->setMaxResults(1);

		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		return $row !== false;
	}//end hasDirectShareBetween()

	/**
	 * Delete every share target where the recipient is the given user.
	 *
	 * Invoked from the EncryptionSuite-revocation listener and the
	 * group-member-leave listener so a departing recipient's encrypted
	 * copies disappear in a single statement.
	 *
	 * @param string $targetUserId The recipient Nextcloud user ID
	 *
	 * @return int The rows deleted, quarantined ones included
	 *
	 * @spec openspec/changes/implement-user-sharing/tasks.md#2.2
	 */
	public function deleteByTargetUser(string $targetUserId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('target_user_id', $qb->createNamedParameter($targetUserId)));

		return $qb->executeStatement();
	}//end deleteByTargetUser()

	/**
	 * Delete a recipient's ShareTargets whose copy is sealed under one suite.
	 *
	 * The suite-revocation sweep. Scoped to the revoked suite on purpose: a
	 * compromise force-revoke during a migration revokes two suites of the same
	 * user, one after the other. An unscoped sweep on the first revoke also
	 * deleted the rows for the copies on the second suite, so the compromise
	 * cascade could no longer find their sources' owners (keepiq#864).
	 *
	 * @param string $targetUserId The recipient Nextcloud user ID
	 * @param string $suiteId      The revoked suite the copies are sealed under
	 *
	 * @return void
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-encryptionsuite-compromise-shared-copy-migration-and-owner-notification
	 */
	public function deleteByTargetUserAndSuite(string $targetUserId, string $suiteId): void {
		$qb = $this->db->getQueryBuilder();
		$sub = $this->db->getQueryBuilder();
		$sub->select('id')
			->from('keepiq_secrets')
			->where($sub->expr()->eq('encryption_suite_id', $qb->createNamedParameter($suiteId)));

		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('target_user_id', $qb->createNamedParameter($targetUserId)))
			->andWhere($qb->expr()->in('secret_id', $qb->createFunction($sub->getSQL())));

		$qb->executeStatement();
	}//end deleteByTargetUserAndSuite()

	/**
	 * Reverse-lookup a live ShareTarget by the recipient Secret copy ID.
	 *
	 * Used by the SuiteCompromiseListener to walk from a flagged
	 * recipient copy back to the source secret (and thus the owner who
	 * needs the compromise notification).
	 *
	 * @param string $recipientSecretId The recipient's encrypted Secret copy ID
	 *
	 * @return ShareTarget
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 *
	 * @spec openspec/changes/implement-user-sharing/tasks.md#8.4
	 */
	public function findByRecipientSecret(string $recipientSecretId): ShareTarget {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('secret_id', $qb->createNamedParameter($recipientSecretId)))
			->andWhere($qb->expr()->isNull('quarantined_at'));

		return $this->findEntity(query: $qb);
	}//end findByRecipientSecret()

	/**
	 * The live share targets whose end date falls in (from, to].
	 *
	 * @param DateTime|null $from Exclusive lower bound (null = none)
	 * @param DateTime      $to   Inclusive upper bound
	 *
	 * @return ShareTarget[]
	 *
	 * @spec openspec/specs/expiring-shares/spec.md#requirement-a-background-job-removes-expired-access
	 */
	public function findEndingBetween(?DateTime $from, DateTime $to): array {
		$qb = $this->endingBetweenQuery(from: $from, to: $to);
		$qb->andWhere($qb->expr()->isNull('quarantined_at'));

		return $this->findEntities(query: $qb);
	}//end findEndingBetween()
}//end class
