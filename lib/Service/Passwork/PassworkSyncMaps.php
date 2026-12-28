<?php

/**
 * Keepiq PassworkSyncMaps
 *
 * The sync owner's vault map and item map (passwork-sync design D4).
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Passwork
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service\Passwork;

use DateTime;
use OCA\Keepiq\Db\PassworkItemMap;
use OCA\Keepiq\Db\PassworkItemMapMapper;
use OCA\Keepiq\Db\PassworkVaultMap;
use OCA\Keepiq\Db\PassworkVaultMapMapper;
use OCA\Keepiq\Exception\PassworkSyncException;
use OCP\AppFramework\Db\DoesNotExistException;
use Ramsey\Uuid\Uuid;

/**
 * Reads and writes the mapping a sync run keeps.
 *
 * Every call needs a sync owner. Writes are refused once an administrator
 * stopped the sync, because the mapping then stays as the record of where
 * each secret came from (REQ-PWS-009); reads keep working. The tables hold
 * ids and fingerprints only, never a name (design D4).
 */
class PassworkSyncMaps {

	/**
	 * Longest id, fingerprint or attachment id accepted.
	 */
	private const MAX_ID = 128;

	/**
	 * Constructor.
	 *
	 * @param PassworkSyncSettings   $settings    Sync owners and the stop flag.
	 * @param PassworkVaultMapMapper $vaultMaps   The vault map table.
	 * @param PassworkItemMapMapper  $itemMaps    The item map table.
	 * @param PassworkTeamFolderCheck $folders  Whether the owner may fill a team folder.
	 */
	public function __construct(
		private PassworkSyncSettings $settings,
		private PassworkVaultMapMapper $vaultMaps,
		private PassworkItemMapMapper $itemMaps,
		private PassworkTeamFolderCheck $folders,
	) {
	}//end __construct()

	/**
	 * Every vault map.
	 *
	 * @param string $uid The caller.
	 *
	 * @return PassworkVaultMap[]
	 *
	 * @throws PassworkSyncException 403 for a caller who is not a sync owner.
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function vaultMaps(string $uid): array {
		$this->assertOwner(uid: $uid);
		return $this->vaultMaps->findAllMaps();
	}//end vaultMaps()

	/**
	 * Mark the list rows that came from Passwork with `passworkSyncedAt` (REQ-PWS-009).
	 *
	 * @param array<int, array<string, mixed>> $items The list rows of one page
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	public function withOrigin(array $items): array {
		$synced = $this->syncedAtBySecret(
			secretIds: array_map(static fn (array $item): string => (string) ($item['id'] ?? ''), $items)
		);
		foreach ($items as $index => $item) {
			$id = (string) ($item['id'] ?? '');
			if (isset($synced[$id]) === true) {
				$items[$index]['passworkSyncedAt'] = $synced[$id];
			}
		}

		return $items;
	}//end withOrigin()

	/**
	 * When each of these secrets last synced from Passwork, for the From Passwork marker.
	 *
	 * Not owner-gated: the caller already reads these secrets, and the answer holds
	 * only their own ids and a time (REQ-PWS-009 keeps the origin visible after cutover).
	 *
	 * @param array<int, string> $secretIds The secret UUIDs of one list page
	 *
	 * @return array<string, string> Secret UUID => last run (ISO 8601)
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	public function syncedAtBySecret(array $secretIds): array {
		$ids = array_values(array_filter($secretIds, static fn (string $id): bool => $id !== ''));
		if ($ids === []) {
			return [];
		}

		return $this->itemMaps->syncedAtBySecret(secretIds: $ids);
	}//end syncedAtBySecret()

	/**
	 * Map a Passwork vault to a team folder, or switch it off; creates the map on first use.
	 *
	 * @param string $uid             The caller, recorded as the map's sync owner.
	 * @param string $passworkVaultId The Passwork vault id.
	 * @param array  $map             `teamFolderId` (the team folder the vault lands in) and
	 *                                `enabled` (false leaves the vault out of a run; default true).
	 *
	 * @return PassworkVaultMap
	 *
	 * @throws PassworkSyncException 403 not an owner or no write grade on the folder, 409 stopped, 400 bad id, 404 no folder.
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function saveVaultMap(string $uid, string $passworkVaultId, array $map): PassworkVaultMap {
		$this->assertWritable(uid: $uid);
		$passworkVaultId = $this->requiredId(value: $passworkVaultId, field: 'passworkVaultId');
		$teamFolderId    = $this->requiredId(value: (string) ($map['teamFolderId'] ?? ''), field: 'teamFolderId');
		$enabled         = (($map['enabled'] ?? true) !== false);
		$this->folders->assertMayFill(uid: $uid, teamFolderId: $teamFolderId);

		$now = new DateTime();
		try {
			$saved = $this->vaultMaps->findByPassworkVault(passworkVaultId: $passworkVaultId);
			$saved->setTeamFolderId($teamFolderId);
			$saved->setSyncOwner($uid);
			$saved->setEnabled($enabled);
			$saved->setUpdatedAt($now);
			return $this->vaultMaps->update(entity: $saved);
		} catch (DoesNotExistException) {
			$saved = new PassworkVaultMap();
			$saved->setId(Uuid::uuid4()->toString());
			$saved->setPassworkVaultId($passworkVaultId);
			$saved->setTeamFolderId($teamFolderId);
			$saved->setSyncOwner($uid);
			$saved->setEnabled($enabled);
			$saved->setCreatedAt($now);
			return $this->vaultMaps->insert(entity: $saved);
		}
	}//end saveVaultMap()

	/**
	 * The item maps of one vault map.
	 *
	 * @param string $uid        The caller.
	 * @param string $vaultMapId The vault map id.
	 *
	 * @return PassworkItemMap[]
	 *
	 * @throws PassworkSyncException 403 not an owner, 404 unknown vault map.
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function itemMaps(string $uid, string $vaultMapId): array {
		$this->assertOwner(uid: $uid);
		$this->vaultMap(id: $vaultMapId);
		return $this->itemMaps->findByVaultMap(vaultMapId: $vaultMapId);
	}//end itemMaps()

	/**
	 * Write one synced item: its Keepiq secret, fingerprint and attachment id pairs.
	 *
	 * Written per item, so an interrupted run resumes after the last one (REQ-PWS-008).
	 *
	 * @param string               $uid            The caller.
	 * @param string               $passworkItemId The Passwork item id.
	 * @param array<string, mixed> $item           `vaultMapId`, `secretId`, `fingerprint`, `attachments`.
	 *
	 * @return PassworkItemMap
	 *
	 * @throws PassworkSyncException 403 not an owner, 409 stopped, 400 bad field, 404 unknown vault map.
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function saveItemMap(string $uid, string $passworkItemId, array $item): PassworkItemMap {
		$this->assertWritable(uid: $uid);
		$passworkItemId = $this->requiredId(value: $passworkItemId, field: 'passworkItemId');
		$vaultMapId     = $this->requiredId(value: (string) ($item['vaultMapId'] ?? ''), field: 'vaultMapId');
		$secretId       = $this->requiredId(value: (string) ($item['secretId'] ?? ''), field: 'secretId');
		$fingerprint    = $this->requiredId(value: (string) ($item['fingerprint'] ?? ''), field: 'fingerprint');
		$attachments    = $this->attachments(pairs: ($item['attachments'] ?? []));
		$this->vaultMap(id: $vaultMapId);

		try {
			$map    = $this->itemMaps->findByPassworkItem(passworkItemId: $passworkItemId);
			$insert = false;
		} catch (DoesNotExistException) {
			$map = new PassworkItemMap();
			$map->setId(Uuid::uuid4()->toString());
			$map->setPassworkItemId($passworkItemId);
			$insert = true;
		}

		$map->setVaultMapId($vaultMapId);
		$map->setSecretId($secretId);
		$map->setFingerprint($fingerprint);
		$map->setAttachments($attachments);
		$map->setLastRunAt(new DateTime());

		if ($insert === true) {
			return $this->itemMaps->insert(entity: $map);
		}

		return $this->itemMaps->update(entity: $map);
	}//end saveItemMap()

	/**
	 * Refuse a caller who is not a sync owner.
	 *
	 * @param string $uid The caller.
	 *
	 * @return void
	 *
	 * @throws PassworkSyncException 403.
	 */
	private function assertOwner(string $uid): void {
		if ($this->settings->isSyncOwner(uid: $uid) === false) {
			throw new PassworkSyncException(message: 'Only a Passwork sync owner may do this', status: 403, check: 'forbidden');
		}
	}//end assertOwner()

	/**
	 * Refuse a write by a non-owner, or after the sync was stopped.
	 *
	 * @param string $uid The caller.
	 *
	 * @return void
	 *
	 * @throws PassworkSyncException 403 or 409.
	 */
	private function assertWritable(string $uid): void {
		$this->assertOwner(uid: $uid);
		if ($this->settings->isStopped() === true) {
			throw new PassworkSyncException(message: 'The Passwork sync was stopped; its mapping is kept as it is', status: 409, check: 'stopped');
		}
	}//end assertWritable()

	/**
	 * A vault map by id.
	 *
	 * @param string $id The vault map id.
	 *
	 * @return PassworkVaultMap
	 *
	 * @throws PassworkSyncException 404.
	 */
	private function vaultMap(string $id): PassworkVaultMap {
		try {
			return $this->vaultMaps->findById(id: $id);
		} catch (DoesNotExistException) {
			throw new PassworkSyncException(message: 'Vault map not found', status: 404, check: 'vaultMapId');
		}
	}//end vaultMap()

	/**
	 * A required id-like field: non-empty, printable, without spaces, bounded.
	 *
	 * @param string $value The value.
	 * @param string $field The field name, for the refusal.
	 *
	 * @return string
	 *
	 * @throws PassworkSyncException 400.
	 */
	private function requiredId(string $value, string $field): string {
		$value = trim($value);
		if ($value === '' || strlen($value) > self::MAX_ID || preg_match('/^[\x21-\x7E]+$/', $value) !== 1) {
			throw new PassworkSyncException(message: $field . ' must be a non-empty id', status: 400, check: $field);
		}

		return $value;
	}//end requiredId()

	/**
	 * The attachment id pairs as stored: a JSON list of `{ passwork, keepiq }`
	 * (the shape PassworkItemMap::attachmentPairs() reads).
	 *
	 * @param mixed $pairs The pairs.
	 *
	 * @return string|null Null for no attachments.
	 *
	 * @throws PassworkSyncException 400 for anything but a list of id pairs.
	 */
	private function attachments(mixed $pairs): ?string {
		if ($pairs === null || $pairs === []) {
			return null;
		}

		$this->assertPairList(pairs: $pairs);

		$clean = [];
		foreach ($pairs as $pair) {
			$clean[] = $this->attachmentPair(pair: $pair);
		}

		return (string) json_encode($clean);
	}//end attachments()

	/**
	 * Refuse attachments that are not a list.
	 *
	 * @param mixed $pairs The pairs.
	 *
	 * @return void
	 *
	 * @throws PassworkSyncException 400 for anything but a list.
	 */
	private function assertPairList(mixed $pairs): void {
		if (is_array($pairs) === false || array_is_list($pairs) === false) {
			throw new PassworkSyncException(message: 'attachments must be a list of { passwork, keepiq } id pairs', status: 400, check: 'attachments');
		}
	}//end assertPairList()

	/**
	 * One attachment id pair, with both ids checked.
	 *
	 * @param mixed $pair The pair.
	 *
	 * @return array{passwork: string, keepiq: string} The checked pair.
	 *
	 * @throws PassworkSyncException 400 for anything but a pair of ids.
	 */
	private function attachmentPair(mixed $pair): array {
		if (is_array($pair) === false) {
			throw new PassworkSyncException(message: 'attachments must be a list of { passwork, keepiq } id pairs', status: 400, check: 'attachments');
		}

		return [
			'passwork' => $this->requiredId(value: (string) ($pair['passwork'] ?? ''), field: 'attachments'),
			'keepiq'   => $this->requiredId(value: (string) ($pair['keepiq'] ?? ''), field: 'attachments'),
		];
	}//end attachmentPair()
}//end class
