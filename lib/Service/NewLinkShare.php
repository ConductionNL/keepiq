<?php

/**
 * Keepiq New Link Share
 *
 * One public link share a user asks to create for a secret.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\LinkShare;
use Ramsey\Uuid\Uuid;

/**
 * The secret, the browser-encrypted snapshot and its Argon2id salt, the suite
 * it was taken under, the usage limit, the optional expiry and the creator.
 *
 * @spec openspec/specs/link-sharing/spec.md#requirement-who-may-create-a-link-share
 */
final class NewLinkShare {
	/**
	 * Constructor for NewLinkShare.
	 *
	 * @param string $secretId The secret ID the snapshot is taken from
	 * @param string $encryptedSnapshot The AES-256-GCM encrypted snapshot blob (base64)
	 * @param string $salt The base64-encoded Argon2id salt
	 * @param string $encryptionSuiteId The active encryption suite ID at creation
	 * @param int $usageLimit The usage limit (1-10)
	 * @param DateTime|null $expiresAt Optional expiry timestamp
	 * @param string $userId The owning Nextcloud user ID
	 * @param string|null $recipientName The recipient's name, shown on the link page and in the mail
	 * @param string|null $recipientEmail The address the share mail goes to
	 * @param string|null $environment The environment the access belongs to
	 * @param string|null $note A note for the recipient
	 * @param string|null $passphraseDelivery How the sender passes the passphrase on (`phone`, `known`), or null when not said
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) A value object: each argument is
	 * one column of the link-share row the request carries (the four recipient fields
	 * of keepiq-share-recipient are optional and default to null).
	 */
	public function __construct(
		public readonly string $secretId,
		public readonly string $encryptedSnapshot,
		public readonly string $salt,
		public readonly string $encryptionSuiteId,
		public readonly int $usageLimit,
		public readonly ?DateTime $expiresAt,
		public readonly string $userId,
		public readonly ?string $recipientName = null,
		public readonly ?string $recipientEmail = null,
		public readonly ?string $environment = null,
		public readonly ?string $note = null,
		public readonly ?string $passphraseDelivery = null,
	) {
	}//end __construct()

	/**
	 * Refuse a link share without its secret, snapshot or salt, with a
	 * usage limit outside 1-10, or with an end date that has already passed.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When validation fails
	 *
	 * @spec openspec/specs/link-sharing/spec.md#requirement-who-may-create-a-link-share
	 * @spec openspec/changes/archive/2026-11-17-capability-requirements-from-the-matrix/tasks.md#task-2.2
	 */
	public function assertValid(): void {
		$this->assertRequiredFields();
		$this->assertUsageLimit();
		$this->assertPassphraseDelivery();
		$this->assertRecipientEmail();
		$this->assertNotExpired();
	}//end assertValid()

	/**
	 * Refuse a link share without its secret, snapshot or salt.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When one of them is empty
	 */
	private function assertRequiredFields(): void {
		if ($this->secretId === '' || $this->encryptedSnapshot === '' || $this->salt === '') {
			throw new InvalidArgumentException('Missing required link share fields');
		}
	}//end assertRequiredFields()

	/**
	 * Refuse an end date that has already passed.
	 *
	 * The dialog's date picker only hints at a future date; the server is
	 * where a past end date is refused, so a link is never created already expired.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the end date is not in the future
	 */
	private function assertNotExpired(): void {
		if ($this->expiresAt !== null && $this->expiresAt <= new DateTime()) {
			throw new InvalidArgumentException('The end date must lie in the future');
		}
	}//end assertNotExpired()

	/**
	 * Refuse a usage limit outside 1-10.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the limit is out of range
	 *
	 * @spec openspec/specs/link-sharing/spec.md#requirement-who-may-create-a-link-share
	 */
	private function assertUsageLimit(): void {
		if ($this->usageLimit < LinkShareService::MIN_USAGE_LIMIT || $this->usageLimit > LinkShareService::MAX_USAGE_LIMIT) {
			throw new InvalidArgumentException(
				'Usage limit must be between ' . LinkShareService::MIN_USAGE_LIMIT . ' and ' . LinkShareService::MAX_USAGE_LIMIT
			);
		}
	}//end assertUsageLimit()

	/**
	 * Refuse a way to pass on the passphrase that is not one of the known ones.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the way is unknown
	 *
	 * @spec openspec/specs/link-sharing/spec.md#requirement-who-may-create-a-link-share
	 */
	private function assertPassphraseDelivery(): void {
		if ($this->passphraseDelivery !== null && in_array($this->passphraseDelivery, LinkShare::PASSPHRASE_DELIVERIES, true) === false) {
			throw new InvalidArgumentException('Unknown way to pass on the passphrase');
		}
	}//end assertPassphraseDelivery()

	/**
	 * Refuse a recipient address that is not one: it gets the share mail (REQ-KSR-001).
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the address is not valid
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md
	 */
	private function assertRecipientEmail(): void {
		$email = trim((string) $this->recipientEmail);
		if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
			throw new InvalidArgumentException('The recipient e-mail address is not valid');
		}
	}//end assertRecipientEmail()

	/**
	 * The link-share row, unused and with no failed attempts, created now.
	 *
	 * @param string $token The access token
	 *
	 * @return LinkShare
	 *
	 * @spec openspec/specs/link-sharing/spec.md#requirement-who-may-create-a-link-share
	 */
	public function toRow(string $token): LinkShare {
		$linkShare = new LinkShare();
		$linkShare->setId(Uuid::uuid4()->toString());
		$linkShare->setSecretId($this->secretId);
		$linkShare->setToken($token);
		$linkShare->setEncryptedSecretSnapshot($this->encryptedSnapshot);
		$linkShare->setArgon2idSalt($this->salt);
		$linkShare->setEncryptionSuiteId($this->encryptionSuiteId);
		$linkShare->setUsageLimit($this->usageLimit);
		$linkShare->setUsageCount(0);
		$linkShare->setFailedAttempts(0);
		$linkShare->setCreatedBy($this->userId);
		$linkShare->setCreatedAt(new DateTime());
		$linkShare->setExpiresAt($this->expiresAt);
		// Plain-text metadata the recipient reads before the passphrase (REQ-KSR-002).
		$linkShare->setRecipientName($this->plain(value: $this->recipientName));
		$linkShare->setRecipientEmail($this->plain(value: $this->recipientEmail));
		$linkShare->setEnvironment($this->plain(value: $this->environment));
		$linkShare->setNote($this->plain(value: $this->note));
		$linkShare->setPassphraseDelivery($this->passphraseDelivery);

		return $linkShare;
	}//end toRow()

	/**
	 * A metadata value as stored: trimmed, null when empty.
	 *
	 * @param string|null $value The submitted value
	 *
	 * @return string|null
	 */
	private function plain(?string $value): ?string {
		$value = trim((string) $value);
		if ($value === '') {
			return null;
		}

		return $value;
	}//end plain()
}//end class
