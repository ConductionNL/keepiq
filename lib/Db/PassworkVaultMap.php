<?php

/**
 * Keepiq Passwork Vault Map Entity
 *
 * One Passwork vault synced into one Keepiq team folder (passwork-sync D4).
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
 * Entity mapping a Passwork vault to a Keepiq team folder. Ids only: no vault
 * name, no secret value.
 *
 * @method string getPassworkVaultId()
 * @method void setPassworkVaultId(string $passworkVaultId)
 * @method string getTeamFolderId()
 * @method void setTeamFolderId(string $teamFolderId)
 * @method string getSyncOwner()
 * @method void setSyncOwner(string $syncOwner)
 * @method bool getEnabled()
 * @method void setEnabled(bool $enabled)
 * @method DateTime|null getCreatedAt()
 * @method void setCreatedAt(DateTime $createdAt)
 * @method DateTime|null getUpdatedAt()
 * @method void setUpdatedAt(?DateTime $updatedAt)
 *
 * @spec openspec/changes/passwork-sync/tasks.md#task-3.2
 */
class PassworkVaultMap extends Entity implements JsonSerializable {

	use StringPrimaryKey;

	/**
	 * The Passwork vault id.
	 *
	 * @var string
	 */
	protected string $passworkVaultId = '';

	/**
	 * The Keepiq team folder the vault syncs into.
	 *
	 * @var string
	 */
	protected string $teamFolderId = '';

	/**
	 * The sync owner (Nextcloud user id) whose runs write this vault.
	 *
	 * @var string
	 */
	protected string $syncOwner = '';

	/**
	 * Whether runs sync this vault.
	 *
	 * @var boolean
	 */
	protected bool $enabled = true;

	/**
	 * When the mapping was made.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $createdAt = null;

	/**
	 * When the mapping last changed.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $updatedAt = null;

	/**
	 * The UUID primary key.
	 *
	 * @var string
	 */
	public $id = '';

	/**
	 * Constructor for PassworkVaultMap.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function __construct() {
		$this->addType(fieldName: 'id', type: 'string');
		$this->addType(fieldName: 'passworkVaultId', type: 'string');
		$this->addType(fieldName: 'teamFolderId', type: 'string');
		$this->addType(fieldName: 'syncOwner', type: 'string');
		$this->addType(fieldName: 'enabled', type: 'boolean');
		$this->addType(fieldName: 'createdAt', type: 'datetime');
		$this->addType(fieldName: 'updatedAt', type: 'datetime');
	}//end __construct()

	/**
	 * Serialize the entity to an array for the API.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-each-passwork-vault-lands-in-a-keepiq-team-folder-req-pws-005
	 */
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'passworkVaultId' => $this->passworkVaultId,
			'teamFolderId' => $this->teamFolderId,
			'syncOwner' => $this->syncOwner,
			'enabled' => $this->enabled,
			'createdAt' => $this->createdAt?->format('c'),
			'updatedAt' => $this->updatedAt?->format('c'),
		];
	}//end jsonSerialize()
}//end class
