<?php

/**
 * Keepiq Recently Used Service
 *
 * The source of the dashboard's Recently used widget: the secrets a user read
 * last, one row per secret, only secrets that user still owns.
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

use DateTimeInterface;
use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Kernel\Contracts\RecentlyUsedServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;

/**
 * Turns the secret.read audit rows into a short list of distinct, live secrets.
 *
 * @spec openspec/specs/vault-recently-used/spec.md#requirement-recently-used-on-the-dashboard
 */
class RecentlyUsedService implements RecentlyUsedServiceInterface {

	/**
	 * How many read events are scanned to find the distinct secrets. A secret
	 * opened many times in a row takes one row of the widget, not many.
	 *
	 * @var int
	 */
	public const SCAN_WINDOW = 50;

	/**
	 * How many secrets the widget shows.
	 *
	 * @var int
	 */
	public const SHOWN = 5;

	/**
	 * Constructor for RecentlyUsedService.
	 *
	 * @param AuditService $auditService The audit trail
	 * @param SecretMapper $secretMapper The secret mapper (ownership check)
	 *
	 * @return void
	 */
	public function __construct(
		private AuditService $auditService,
		private SecretMapper $secretMapper,
	) {
	}//end __construct()

	/**
	 * The secrets a user read most recently, newest first, one row per secret.
	 *
	 * A secret that no longer exists, that another user now owns or that was
	 * tombstoned is left out, so a row always opens something.
	 *
	 * @param string $userId The user
	 *
	 * @return list<array{id: string, name: string, typeId: string, lastUsedAt: string}>
	 *
	 * @spec openspec/specs/vault-recently-used/spec.md#requirement-recently-used-on-the-dashboard
	 */
	public function forUser(string $userId): array {
		$rows = [];
		$seen = [];
		foreach ($this->auditService->recentlyAccessed($userId, self::SCAN_WINDOW) as $entry) {
			$row = $this->rowFor(entry: $entry, userId: $userId, seen: $seen);
			if ($row === null) {
				continue;
			}

			$rows[] = $row;
			if (count($rows) === self::SHOWN) {
				break;
			}
		}//end foreach

		return $rows;
	}//end forUser()

	/**
	 * The row for an audit entry, or null when its secret was already listed, is gone or is not the user's.
	 *
	 * @param AuditEntry $entry The audit entry
	 * @param string $userId The user
	 * @param array<bool> $seen The secret ids listed so far, which this adds to
	 *
	 * @return array{id: string, name: string, typeId: string, lastUsedAt: string}|null
	 */
	private function rowFor(AuditEntry $entry, string $userId, array &$seen): ?array {
		$secretId = $entry->getObjectId();
		if ($secretId === null || isset($seen[$secretId]) === true) {
			return null;
		}

		$seen[$secretId] = true;
		$secret = $this->heldSecret(secretId: $secretId, userId: $userId);
		if ($secret === null) {
			return null;
		}

		return [
			'id' => $secretId,
			'name' => $secret->getName(),
			'typeId' => $secret->getTypeId(),
			'lastUsedAt' => $entry->getOccurredAt()->format(DateTimeInterface::ATOM),
		];
	}//end rowFor()

	/**
	 * The secret when it still exists, the user owns it and it is not
	 * tombstoned; null otherwise.
	 *
	 * @param string $secretId The secret id from the audit entry
	 * @param string $userId   The user
	 *
	 * @return Secret|null
	 *
	 * @spec openspec/specs/vault-recently-used/spec.md#requirement-recently-used-on-the-dashboard
	 */
	private function heldSecret(string $secretId, string $userId): ?Secret {
		try {
			$secret = $this->secretMapper->findById($secretId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		}

		if ($this->isHeldBy(secret: $secret, userId: $userId) === false) {
			return null;
		}

		return $secret;
	}//end heldSecret()

	/**
	 * Whether the user owns the secret and it is not tombstoned.
	 *
	 * @param Secret $secret The secret
	 * @param string $userId The user
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/vault-recently-used/spec.md#requirement-recently-used-on-the-dashboard
	 */
	private function isHeldBy(Secret $secret, string $userId): bool {
		return $secret->getOwnerType() === 'user'
			&& $secret->getOwnerId() === $userId
			&& $secret->getTombstonedAt() === null;
	}//end isHeldBy()
}//end class
