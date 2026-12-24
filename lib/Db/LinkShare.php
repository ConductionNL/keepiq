<?php

/**
 * Keepiq Link Share Entity
 *
 * Database entity representing a password-protected link share of a
 * point-in-time encrypted snapshot of a secret.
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
use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * Entity representing a password-protected link share.
 *
 * @method string getSecretId()
 * @method void setSecretId(string $secretId)
 * @method string getToken()
 * @method void setToken(string $token)
 * @method string getEncryptedSecretSnapshot()
 * @method void setEncryptedSecretSnapshot(string $encryptedSecretSnapshot)
 * @method string getArgon2idSalt()
 * @method void setArgon2idSalt(string $argon2idSalt)
 * @method string getEncryptionSuiteId()
 * @method void setEncryptionSuiteId(string $encryptionSuiteId)
 * @method int getUsageLimit()
 * @method void setUsageLimit(int $usageLimit)
 * @method int getUsageCount()
 * @method void setUsageCount(int $usageCount)
 * @method int getFailedAttempts()
 * @method void setFailedAttempts(int $failedAttempts)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method string|null getOriginalCreatedBy()
 * @method void setOriginalCreatedBy(?string $originalCreatedBy)
 * @method DateTime|null getCreatedAt()
 * @method void setCreatedAt(DateTime $createdAt)
 * @method DateTime|null getExpiresAt()
 * @method void setExpiresAt(?DateTime $expiresAt)
 * @method string|null getRecipientName()
 * @method void setRecipientName(?string $recipientName)
 * @method string|null getRecipientEmail()
 * @method void setRecipientEmail(?string $recipientEmail)
 * @method string|null getEnvironment()
 * @method void setEnvironment(?string $environment)
 * @method string|null getPassphraseDelivery()
 * @method void setPassphraseDelivery(?string $passphraseDelivery)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 *
 * @SuppressWarnings(PHPMD.LongVariable) Property names mirror the spec-mandated DB columns.
 */
class LinkShare extends Entity implements JsonSerializable {

	use StringPrimaryKey;

	/**
	 * The ways a passphrase is passed on (keepiq-share-sender design D1).
	 */
	public const PASSPHRASE_DELIVERIES = ['phone', 'known'];

	/**
	 * The ID of the secret this link share snapshots.
	 *
	 * @var string
	 */
	protected string $secretId = '';

	/**
	 * The public URL-safe access token.
	 *
	 * @var string
	 */
	protected string $token = '';

	/**
	 * The AES-256-GCM encrypted snapshot blob (base64).
	 *
	 * @var string
	 */
	protected string $encryptedSecretSnapshot = '';

	/**
	 * The base64-encoded Argon2id salt.
	 *
	 * @var string
	 */
	protected string $argon2idSalt = '';

	/**
	 * The encryption suite active at creation time.
	 *
	 * @var string
	 */
	protected string $encryptionSuiteId = '';

	/**
	 * The maximum number of successful accesses (1-10).
	 *
	 * @var integer
	 */
	protected int $usageLimit = 1;

	/**
	 * The number of successful accesses so far.
	 *
	 * @var integer
	 */
	protected int $usageCount = 0;

	/**
	 * The number of consecutive failed password attempts.
	 *
	 * @var integer
	 */
	protected int $failedAttempts = 0;

	/**
	 * The Nextcloud user ID of the user who lists and revokes the link: its
	 * maker, until an ownership transfer hands it to the secret's new owner.
	 *
	 * @var string
	 */
	protected string $createdBy = '';

	/**
	 * The user who made the link, set once it is handed to another user;
	 * their compromise revoke cuts it. Null means the holder made it, and
	 * LinkShareMapper::DELETED_ACCOUNT_MARKER that the maker's account is
	 * deleted.
	 *
	 * @var string|null
	 */
	protected ?string $originalCreatedBy = null;

	/**
	 * When the link share was created.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $createdAt = null;

	/**
	 * When the link share expires (nullable).
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $expiresAt = null;

	/**
	 * The recipient's name, shown on the link page (plain text, not a secret).
	 * @var string|null
	 */
	protected ?string $recipientName = null;

	/**
	 * The recipient's e-mail address the share mail goes to (plain text).
	 * @var string|null
	 */
	protected ?string $recipientEmail = null;

	/**
	 * The environment the credential is for, e.g. "Zuiddrecht productie".
	 * @var string|null
	 */
	protected ?string $environment = null;

	/**
	 * How the sender passes the passphrase on: `phone` (read out by phone) or
	 * `known` (the recipient knows it already); null for shares made before.
	 * @var string|null
	 */
	protected ?string $passphraseDelivery = null;

	/**
	 * The sender's note for the recipient (plain text, never the value).
	 * @var string|null
	 */
	protected ?string $note = null;

	/**
	 * The UUID primary key.
	 *
	 * @var string
	 */
	public $id = '';

	/**
	 * Constructor for LinkShare.
	 *
	 * @return void
	 */
	public function __construct() {
		$this->addType(fieldName: 'id', type: 'string');
		$this->addType(fieldName: 'secretId', type: 'string');
		$this->addType(fieldName: 'token', type: 'string');
		$this->addType(fieldName: 'encryptedSecretSnapshot', type: 'string');
		$this->addType(fieldName: 'argon2idSalt', type: 'string');
		$this->addType(fieldName: 'encryptionSuiteId', type: 'string');
		$this->addType(fieldName: 'usageLimit', type: 'integer');
		$this->addType(fieldName: 'usageCount', type: 'integer');
		$this->addType(fieldName: 'failedAttempts', type: 'integer');
		$this->addType(fieldName: 'createdBy', type: 'string');
		$this->addType(fieldName: 'originalCreatedBy', type: 'string');
		$this->addType(fieldName: 'createdAt', type: 'datetime');
		$this->addType(fieldName: 'expiresAt', type: 'datetime');
		$this->addType(fieldName: 'recipientName', type: 'string');
		$this->addType(fieldName: 'recipientEmail', type: 'string');
		$this->addType(fieldName: 'environment', type: 'string');
		$this->addType(fieldName: 'passphraseDelivery', type: 'string');
		$this->addType(fieldName: 'note', type: 'string');
	}//end __construct()

	/**
	 * Serialize the entity to an array for the authenticated management API.
	 *
	 * The encrypted snapshot blob and the Argon2id salt are intentionally
	 * OMITTED — they are only ever returned by the public access endpoint
	 * (Phase 1), never by the owner's management list, to minimise exposure.
	 *
	 * @return array<string,mixed>
	 */
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'secretId' => $this->secretId,
			'token' => $this->token,
			'encryptionSuiteId' => $this->encryptionSuiteId,
			'usageLimit' => $this->usageLimit,
			'usageCount' => $this->usageCount,
			'remaining' => max(0, ($this->usageLimit - $this->usageCount)),
			'failedAttempts' => $this->failedAttempts,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt?->format('c'),
			'expiresAt' => $this->expiresAt?->format('c'),
			'recipientName' => $this->recipientName,
			'recipientEmail' => $this->recipientEmail,
			'environment' => $this->environment,
			'note' => $this->note,
			'passphraseDelivery' => $this->passphraseDelivery,
		];
	}//end jsonSerialize()

	/**
	 * Whether the last use or attempt was served and the snapshot wiped: the
	 * row only waits for the recipient's confirm.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-a-used-up-link-waits-briefly-for-the-confirm-req-ksr-006
	 */
	public function isBurnt(): bool {
		// A share is always created with a snapshot (NewLinkShare::assertValid).
		return $this->encryptedSecretSnapshot === '';
	}//end isBurnt()

	/**
	 * Serialize only the public access payload (Phase 1).
	 *
	 * Returns the encrypted blob and salt required for client-side
	 * decryption, plus usage metadata. Never exposes owner identity.
	 *
	 * @return array<string,mixed>
	 */
	public function jsonSerializePublic(): array {
		return [
			'encryptedSecretSnapshot' => $this->encryptedSecretSnapshot,
			'argon2idSalt' => $this->argon2idSalt,
			'usageLimit' => $this->usageLimit,
			'usageCount' => $this->usageCount,
		];
	}//end jsonSerializePublic()
}//end class
