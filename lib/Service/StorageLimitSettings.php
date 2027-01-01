<?php

/**
 * Keepiq storage limit settings
 *
 * The administrator limits on attachments and on how long trashed secrets are kept.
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
 *
 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use InvalidArgumentException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * Validates and persists the attachment size limits and the trash retention.
 *
 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
 */
class StorageLimitSettings {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig The app config
	 */
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * Attachment limits (encrypted-attachments §2.5), in stored CIPHERTEXT
	 * bytes, which is what actually consumes disk.
	 *
	 * @param array<string,mixed> $data The admin-settings input
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException On a non-positive byte count.
	 *
	 * @spec openspec/specs/encrypted-attachments/spec.md#requirement-per-attachment-size-limit-and-per-user-quota
	 */
	public function updateAttachments(array $data): void {
		$this->storePositiveBytes(data: $data, key: 'attachment_max_bytes');
		$this->storePositiveBytes(data: $data, key: 'attachment_user_quota_bytes');
	}//end updateAttachments()

	/**
	 * Persist one byte count of the input when it is present.
	 *
	 * @param array<string,mixed> $data The admin-settings input
	 * @param string              $key  The setting key
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException On a non-positive byte count.
	 */
	private function storePositiveBytes(array $data, string $key): void {
		if (isset($data[$key]) === false) {
			return;
		}

		$bytes = (int)$data[$key];
		if ($bytes < 1) {
			throw new InvalidArgumentException($key.' must be a positive byte count');
		}

		$this->appConfig->setValueInt(AppIdentity::APP_ID, $key, $bytes);
	}//end storePositiveBytes()

	/**
	 * Validate and persist the trash retention (vault-trash-and-archive D4).
	 *
	 * @param array<string,mixed> $data The input data
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the retention is outside 1 to 365 days.
	 *
	 * @spec openspec/specs/vault-trash-and-archive/spec.md#requirement-restoring-and-purging-trashed-secrets
	 */
	public function updateTrash(array $data): void {
		if (isset($data['trash_retention_days']) === false) {
			return;
		}

		$days = (int)$data['trash_retention_days'];
		if ($days < SecretTrashService::RETENTION_MIN || $days > SecretTrashService::RETENTION_MAX) {
			throw new InvalidArgumentException('trash_retention_days must be between 1 and 365');
		}

		$this->appConfig->setValueInt(AppIdentity::APP_ID, 'trash_retention_days', $days);
	}//end updateTrash()
}//end class
