<?php

/**
 * Keepiq Secret Edit
 *
 * One owner edit of a secret as a share-save writes it: the fields, the
 * requesting user, the version the share-save already locked in and whether
 * the fields are a version being restored. SecretService::update() builds a
 * plain one; ShareSaveService passes its own to updateEdit().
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

use DateTime;
use OCA\Keepiq\Db\Secret;

/**
 * The fields, caller and version of one owner edit of a secret.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
 */
final class SecretEdit {

	/**
	 * Capture the edit.
	 *
	 * @param array<string,mixed> $data      The fields to update
	 * @param string              $userId    The requesting Nextcloud user ID
	 * @param DateTime|null       $savedAt   The new version; a share-save passes the one it already locked in
	 * @param bool                $restoring Whether the data is a version being restored (a share-save restore)
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) `$restoring` only tells the
	 *   compromise rule that the totp and passkeys written are old values; the
	 *   write itself is the same.
	 */
	public function __construct(
		public readonly array $data,
		public readonly string $userId,
		public readonly ?DateTime $savedAt = null,
		public readonly bool $restoring = false,
	) {
	}//end __construct()

	/**
	 * The update run of this edit on the loaded row.
	 *
	 * @param Secret $secret The row, loaded for update
	 *
	 * @return SecretUpdateRun
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-a-shared-secret-and-every-copy-save-in-one-transaction
	 */
	public function runOn(Secret $secret): SecretUpdateRun {
		return new SecretUpdateRun(
			secret: $secret,
			data: $this->data,
			userId: $this->userId,
			savedAt: $this->savedAt,
			restoring: $this->restoring
		);
	}//end runOn()
}//end class
