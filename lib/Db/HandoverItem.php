<?php

/**
 * Keepiq HandoverItem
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
use OCP\AppFramework\Db\Entity;

/**
 * One secret in a handover, with its own status. The ciphertext and wrapped key exist only while the item is sent.
 *
 * @method string getHandoverId()
 * @method void setHandoverId(string $handoverId)
 * @method string getSecretId()
 * @method void setSecretId(string $secretId)
 * @method int getSecretVersion()
 * @method void setSecretVersion(int $secretVersion)
 * @method string getLabel()
 * @method void setLabel(string $label)
 * @method string getType()
 * @method void setType(string $type)
 * @method string getFieldLabels()
 * @method void setFieldLabels(string $fieldLabels)
 * @method ?string getCiphertext()
 * @method void setCiphertext(?string $ciphertext)
 * @method ?string getNonce()
 * @method void setNonce(?string $nonce)
 * @method ?string getWrappedKey()
 * @method void setWrappedKey(?string $wrappedKey)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method ?string getStatusBefore()
 * @method void setStatusBefore(?string $statusBefore)
 * @method ?DateTime getExpiresAt()
 * @method void setExpiresAt(?DateTime $expiresAt)
 * @method ?string getRevealedBy()
 * @method void setRevealedBy(?string $revealedBy)
 * @method ?string getRevealedByName()
 * @method void setRevealedByName(?string $revealedByName)
 * @method ?DateTime getRevealedAt()
 * @method void setRevealedAt(?DateTime $revealedAt)
 * @method ?string getConfirmedBy()
 * @method void setConfirmedBy(?string $confirmedBy)
 * @method ?string getConfirmedByName()
 * @method void setConfirmedByName(?string $confirmedByName)
 * @method ?DateTime getConfirmedAt()
 * @method void setConfirmedAt(?DateTime $confirmedAt)
 * @method ?string getRevokedBy()
 * @method void setRevokedBy(?string $revokedBy)
 * @method ?DateTime getRevokedAt()
 * @method void setRevokedAt(?DateTime $revokedAt)
 * @method ?string getRevokeReason()
 * @method void setRevokeReason(?string $revokeReason)
 * @method ?DateTime getExpiredAt()
 * @method void setExpiredAt(?DateTime $expiredAt)
 * @method ?string getExpireReason()
 * @method void setExpireReason(?string $expireReason)
 * @method ?DateTime getReplacedAt()
 * @method void setReplacedAt(?DateTime $replacedAt)
 * @method ?DateTime getRemindedAt()
 * @method void setRemindedAt(?DateTime $remindedAt)
 * @method ?DateTime getClientRemindedAt()
 * @method void setClientRemindedAt(?DateTime $clientRemindedAt)
 * @method ?DateTime getStaffRemindedAt()
 * @method void setStaffRemindedAt(?DateTime $staffRemindedAt)
 * @method int getThrottledAttempts()
 * @method void setThrottledAttempts(int $throttledAttempts)
 * @method ?DateTime getCreatedAt()
 * @method void setCreatedAt(?DateTime $createdAt)
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-recipient-reveals-an-item-once-in-the-portal-without-a-vault-req-pho-004
 */
class HandoverItem extends Entity {

	use StringPrimaryKey;

	/**
	 * The handover.
	 *
	 * @var string
	 */
	protected string $handoverId = '';

	/**
	 * The vault item; never sent to the portal.
	 *
	 * @var string
	 */
	protected string $secretId = '';

	/**
	 * The version sealed.
	 *
	 * @var integer
	 */
	protected int $secretVersion = 0;

	/**
	 * The client-facing label.
	 *
	 * @var string
	 */
	protected string $label = '';

	/**
	 * api_key, client_secret, password or login.
	 *
	 * @var string
	 */
	protected string $type = '';

	/**
	 * JSON list of the sealed field labels, no values.
	 *
	 * @var string
	 */
	protected string $fieldLabels = '[]';

	/**
	 * base64 AES-256-GCM ciphertext with tag; null once ended.
	 *
	 * @var string|null
	 */
	protected ?string $ciphertext = null;

	/**
	 * base64 96-bit nonce.
	 *
	 * @var string|null
	 */
	protected ?string $nonce = null;

	/**
	 * The content key wrapped with ICrypto; null once ended.
	 *
	 * @var string|null
	 */
	protected ?string $wrappedKey = null;

	/**
	 * The status (HandoverStatus).
	 *
	 * @var string
	 */
	protected string $status = 'sent';

	/**
	 * The status before a rotation request, restored on decline.
	 *
	 * @var string|null
	 */
	protected ?string $statusBefore = null;

	/**
	 * When it expires unseen (copy of the handover expiry).
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $expiresAt = null;

	/**
	 * The portal subject who revealed it.
	 *
	 * @var string|null
	 */
	protected ?string $revealedBy = null;

	/**
	 * Their name at that moment.
	 *
	 * @var string|null
	 */
	protected ?string $revealedByName = null;

	/**
	 * When it was revealed.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $revealedAt = null;

	/**
	 * The portal subject who confirmed it.
	 *
	 * @var string|null
	 */
	protected ?string $confirmedBy = null;

	/**
	 * Their name at that moment.
	 *
	 * @var string|null
	 */
	protected ?string $confirmedByName = null;

	/**
	 * When receipt was confirmed.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $confirmedAt = null;

	/**
	 * The staff uid who revoked it.
	 *
	 * @var string|null
	 */
	protected ?string $revokedBy = null;

	/**
	 * When it was revoked.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $revokedAt = null;

	/**
	 * Why it was revoked.
	 *
	 * @var string|null
	 */
	protected ?string $revokeReason = null;

	/**
	 * When it expired.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $expiredAt = null;

	/**
	 * unseen or key_unavailable.
	 *
	 * @var string|null
	 */
	protected ?string $expireReason = null;

	/**
	 * When a rotation follow-up replaced it.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $replacedAt = null;

	/**
	 * When staff last sent a reminder.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $remindedAt = null;

	/**
	 * When the automatic client reminder went out.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $clientRemindedAt = null;

	/**
	 * When the 48-hour staff reminder went out.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $staffRemindedAt = null;

	/**
	 * Throttled reveal attempts on this item.
	 *
	 * @var integer
	 */
	protected int $throttledAttempts = 0;

	/**
	 * When it was created.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $createdAt = null;

	/**
	 * Constructor: column types.
	 *
	 * @spec exclude Entity type registration only.
	 */
	public function __construct() {
		$this->addType(fieldName: 'id', type: 'string');
		$this->addType(fieldName: 'handoverId', type: 'string');
		$this->addType(fieldName: 'secretId', type: 'string');
		$this->addType(fieldName: 'secretVersion', type: 'integer');
		$this->addType(fieldName: 'label', type: 'string');
		$this->addType(fieldName: 'type', type: 'string');
		$this->addType(fieldName: 'fieldLabels', type: 'string');
		$this->addType(fieldName: 'ciphertext', type: 'string');
		$this->addType(fieldName: 'nonce', type: 'string');
		$this->addType(fieldName: 'wrappedKey', type: 'string');
		$this->addType(fieldName: 'status', type: 'string');
		$this->addType(fieldName: 'statusBefore', type: 'string');
		$this->addType(fieldName: 'expiresAt', type: 'datetime');
		$this->addType(fieldName: 'revealedBy', type: 'string');
		$this->addType(fieldName: 'revealedByName', type: 'string');
		$this->addType(fieldName: 'revealedAt', type: 'datetime');
		$this->addType(fieldName: 'confirmedBy', type: 'string');
		$this->addType(fieldName: 'confirmedByName', type: 'string');
		$this->addType(fieldName: 'confirmedAt', type: 'datetime');
		$this->addType(fieldName: 'revokedBy', type: 'string');
		$this->addType(fieldName: 'revokedAt', type: 'datetime');
		$this->addType(fieldName: 'revokeReason', type: 'string');
		$this->addType(fieldName: 'expiredAt', type: 'datetime');
		$this->addType(fieldName: 'expireReason', type: 'string');
		$this->addType(fieldName: 'replacedAt', type: 'datetime');
		$this->addType(fieldName: 'remindedAt', type: 'datetime');
		$this->addType(fieldName: 'clientRemindedAt', type: 'datetime');
		$this->addType(fieldName: 'staffRemindedAt', type: 'datetime');
		$this->addType(fieldName: 'throttledAttempts', type: 'integer');
		$this->addType(fieldName: 'createdAt', type: 'datetime');
	}//end __construct()

	/**
	 * The sealed field labels.
	 *
	 * @return array<int, mixed>
	 *
	 * @spec exclude Entity accessor only.
	 */
	public function getFieldLabelsList(): array {
		$decoded = json_decode((string)$this->fieldLabels, true);
		if (is_array($decoded) === false) {
			return [];
		}

		return array_values($decoded);
	}//end getFieldLabelsList()
}//end class
