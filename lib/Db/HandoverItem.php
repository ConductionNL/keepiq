<?php

/**
 * Keepiq HandoverItem entity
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
 * One sealed secret version in a portal handover. `ciphertext` is the
 * AES-256-GCM payload (base64 `nonce`), `wrappedKey` its content key wrapped
 * with ICrypto; both are cleared on reveal, revoke and expiry (ADR-008).
 * `fieldLabels` is a JSON list of the sealed fields' labels, never values.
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
 * @method string|null getCiphertext()
 * @method void setCiphertext(?string $ciphertext)
 * @method string|null getNonce()
 * @method void setNonce(?string $nonce)
 * @method string|null getWrappedKey()
 * @method void setWrappedKey(?string $wrappedKey)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string|null getRevealedBy()
 * @method void setRevealedBy(?string $revealedBy)
 * @method string|null getRevealedByName()
 * @method void setRevealedByName(?string $revealedByName)
 * @method DateTime|null getRevealedAt()
 * @method void setRevealedAt(?DateTime $revealedAt)
 * @method string|null getRevokedBy()
 * @method void setRevokedBy(?string $revokedBy)
 * @method DateTime|null getRevokedAt()
 * @method void setRevokedAt(?DateTime $revokedAt)
 * @method string|null getRevokeReason()
 * @method void setRevokeReason(?string $revokeReason)
 *
 * @spec openspec/changes/portal-handover/design.md
 */
class HandoverItem extends Entity {

	use StringPrimaryKey;

	/**
	 * The handover this item belongs to.
	 *
	 * @var string
	 */
	protected string $handoverId = '';

	/**
	 * The vault item; for staff only, never sent to the portal.
	 *
	 * @var string
	 */
	protected string $secretId = '';

	/**
	 * The secret version sealed.
	 *
	 * @var int
	 */
	protected int $secretVersion = 1;

	/**
	 * Client-facing name.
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
	 * JSON list of the sealed fields' labels, no values.
	 *
	 * @var string
	 */
	protected string $fieldLabels = '[]';

	/**
	 * AES-256-GCM payload; null after reveal, revoke or expiry.
	 *
	 * @var string|null
	 */
	protected ?string $ciphertext = null;

	/**
	 * The AES-GCM nonce, base64.
	 *
	 * @var string|null
	 */
	protected ?string $nonce = null;

	/**
	 * The content key wrapped with ICrypto; null after reveal, revoke or expiry.
	 *
	 * @var string|null
	 */
	protected ?string $wrappedKey = null;

	/**
	 * sent, shown, confirmed, expired, rotation_requested or revoked.
	 *
	 * @var string
	 */
	protected string $status = 'sent';

	/**
	 * The portal subject that revealed it.
	 *
	 * @var string|null
	 */
	protected ?string $revealedBy = null;

	/**
	 * That subject's name.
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
	 * The staff uid that revoked it.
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
	 * Register the column types.
	 */
	public function __construct() {
		$this->addType(fieldName: 'id', type: 'string');
		$this->addType(fieldName: 'handoverId', type: 'string');
		$this->addType(fieldName: 'secretId', type: 'string');
		$this->addType(fieldName: 'secretVersion', type: 'integer');
		$this->addType(fieldName: 'label', type: 'string');
		$this->addType(fieldName: 'type', type: 'string');
		$this->addType(fieldName: 'fieldLabels', type: 'string');
		$this->addType(fieldName: 'ciphertext', type: 'blob');
		$this->addType(fieldName: 'nonce', type: 'string');
		$this->addType(fieldName: 'wrappedKey', type: 'string');
		$this->addType(fieldName: 'status', type: 'string');
		$this->addType(fieldName: 'revealedBy', type: 'string');
		$this->addType(fieldName: 'revealedByName', type: 'string');
		$this->addType(fieldName: 'revealedAt', type: 'datetime');
		$this->addType(fieldName: 'revokedBy', type: 'string');
		$this->addType(fieldName: 'revokedAt', type: 'datetime');
		$this->addType(fieldName: 'revokeReason', type: 'string');
	}//end __construct()
}//end class
