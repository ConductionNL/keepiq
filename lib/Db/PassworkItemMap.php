<?php

/**
 * Keepiq Passwork Item Map Entity
 *
 * One Passwork item synced into one Keepiq secret (passwork-sync D4).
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
use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * Entity mapping a Passwork item to the Keepiq secret it was synced into, with
 * the fingerprint that tells a changed item from an unchanged one (D4) and
 * the attachment id pairs. Never a name or a value.
 *
 * @method string getVaultMapId()
 * @method void setVaultMapId(string $vaultMapId)
 * @method string getPassworkItemId()
 * @method void setPassworkItemId(string $passworkItemId)
 * @method string getSecretId()
 * @method void setSecretId(string $secretId)
 * @method string getFingerprint()
 * @method void setFingerprint(string $fingerprint)
 * @method string|null getAttachments()
 * @method void setAttachments(?string $attachments)
 * @method DateTime|null getLastRunAt()
 * @method void setLastRunAt(DateTime $lastRunAt)
 *
 * @spec openspec/changes/passwork-sync/tasks.md#task-3.2
 */
class PassworkItemMap extends Entity implements JsonSerializable {

	use StringPrimaryKey;

	/**
	 * The vault map this item came through.
	 *
	 * @var string
	 */
	protected string $vaultMapId = '';

	/**
	 * The Passwork item id.
	 *
	 * @var string
	 */
	protected string $passworkItemId = '';

	/**
	 * The Keepiq secret the item was synced into.
	 *
	 * @var string
	 */
	protected string $secretId = '';

	/**
	 * SHA-256 (hex) over the item's ciphertext and plain fields, worked out in
	 * the browser (D4).
	 *
	 * @var string
	 */
	protected string $fingerprint = '';

	/**
	 * JSON list of {passwork, keepiq} attachment id pairs.
	 *
	 * @var string|null
	 */
	protected ?string $attachments = null;

	/**
	 * When the last run wrote or confirmed this item.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $lastRunAt = null;

	/**
	 * The UUID primary key.
	 *
	 * @var string
	 */
	public $id = '';

	/**
	 * Constructor for PassworkItemMap.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function __construct() {
		$this->addType(fieldName: 'id', type: 'string');
		$this->addType(fieldName: 'vaultMapId', type: 'string');
		$this->addType(fieldName: 'passworkItemId', type: 'string');
		$this->addType(fieldName: 'secretId', type: 'string');
		$this->addType(fieldName: 'fingerprint', type: 'string');
		$this->addType(fieldName: 'attachments', type: 'string');
		$this->addType(fieldName: 'lastRunAt', type: 'datetime');
	}//end __construct()

	/**
	 * The attachment id pairs, decoded; an absent or broken value is none.
	 *
	 * @return array<int, array{passwork: string, keepiq: string}>
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-fields-totp-and-attachments-map-without-loss-req-pws-006
	 */
	public function attachmentPairs(): array {
		$decoded = json_decode((string) $this->attachments, true);
		if (is_array($decoded) === false) {
			return [];
		}

		$pairs = [];
		foreach ($decoded as $pair) {
			if (self::isPair(pair: $pair) === true) {
				$pairs[] = ['passwork' => $pair['passwork'], 'keepiq' => $pair['keepiq']];
			}
		}

		return $pairs;
	}//end attachmentPairs()

	/**
	 * Whether a decoded entry names both ids as strings.
	 *
	 * @param mixed $pair The decoded entry
	 *
	 * @return bool
	 */
	private static function isPair(mixed $pair): bool {
		return is_array($pair) === true && is_string($pair['passwork'] ?? null) === true && is_string($pair['keepiq'] ?? null) === true;
	}//end isPair()

	/**
	 * Serialize the entity to an array for the API.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-runs-are-incremental-and-passwork-wins-req-pws-007
	 */
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'vaultMapId' => $this->vaultMapId,
			'passworkItemId' => $this->passworkItemId,
			'secretId' => $this->secretId,
			'fingerprint' => $this->fingerprint,
			'attachments' => $this->attachmentPairs(),
			'lastRunAt' => $this->lastRunAt?->format('c'),
		];
	}//end jsonSerialize()
}//end class
