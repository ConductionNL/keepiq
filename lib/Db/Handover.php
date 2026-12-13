<?php

/**
 * Keepiq Handover entity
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
 * A portal handover: what a staff member hands to a client organisation for
 * one environment, to whom, and until when. Holds no secret; the sealed
 * values are its items ({@see HandoverItem}). `recipients` is a JSON list of
 * `{subjectRef, name}`.
 *
 * @method string getClientOrganisationId()
 * @method void setClientOrganisationId(string $clientOrganisationId)
 * @method string|null getClientOrganisationName()
 * @method void setClientOrganisationName(?string $clientOrganisationName)
 * @method string getEnvironmentRef()
 * @method void setEnvironmentRef(string $environmentRef)
 * @method string|null getEnvironmentLabel()
 * @method void setEnvironmentLabel(?string $environmentLabel)
 * @method string getRecipients()
 * @method void setRecipients(string $recipients)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 * @method DateTime|null getExpiresAt()
 * @method void setExpiresAt(?DateTime $expiresAt)
 * @method bool getConfirmationRequired()
 * @method void setConfirmationRequired(bool $confirmationRequired)
 * @method bool getRotationAllowed()
 * @method void setRotationAllowed(bool $rotationAllowed)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method DateTime|null getCreatedAt()
 * @method void setCreatedAt(?DateTime $createdAt)
 * @method string|null getResendOf()
 * @method void setResendOf(?string $resendOf)
 *
 * @spec openspec/changes/portal-handover/design.md
 */
class Handover extends Entity {

	use StringPrimaryKey;

	/**
	 * The pipelinq client uuid the handover is for.
	 *
	 * @var string
	 */
	protected string $clientOrganisationId = '';

	/**
	 * The client name at handover time, for the log.
	 *
	 * @var string|null
	 */
	protected ?string $clientOrganisationName = null;

	/**
	 * The stackiq installation reference.
	 *
	 * @var string
	 */
	protected string $environmentRef = '';

	/**
	 * The environment label as stackiq answered it.
	 *
	 * @var string|null
	 */
	protected ?string $environmentLabel = null;

	/**
	 * JSON list of {subjectRef, name}.
	 *
	 * @var string
	 */
	protected string $recipients = '[]';

	/**
	 * Shown to the client before reveal; never a secret.
	 *
	 * @var string|null
	 */
	protected ?string $note = null;

	/**
	 * When the handover expires.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $expiresAt = null;

	/**
	 * Whether the client must confirm receipt.
	 *
	 * @var bool
	 */
	protected bool $confirmationRequired = false;

	/**
	 * Whether the client may ask for rotation.
	 *
	 * @var bool
	 */
	protected bool $rotationAllowed = false;

	/**
	 * The staff uid that created it.
	 *
	 * @var string
	 */
	protected string $createdBy = '';

	/**
	 * When it was created.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $createdAt = null;

	/**
	 * The handover this one replaces, if any.
	 *
	 * @var string|null
	 */
	protected ?string $resendOf = null;

	/**
	 * Register the column types.
	 */
	public function __construct() {
		$this->addType(fieldName: 'id', type: 'string');
		$this->addType(fieldName: 'clientOrganisationId', type: 'string');
		$this->addType(fieldName: 'clientOrganisationName', type: 'string');
		$this->addType(fieldName: 'environmentRef', type: 'string');
		$this->addType(fieldName: 'environmentLabel', type: 'string');
		$this->addType(fieldName: 'recipients', type: 'string');
		$this->addType(fieldName: 'note', type: 'string');
		$this->addType(fieldName: 'expiresAt', type: 'datetime');
		$this->addType(fieldName: 'confirmationRequired', type: 'boolean');
		$this->addType(fieldName: 'rotationAllowed', type: 'boolean');
		$this->addType(fieldName: 'createdBy', type: 'string');
		$this->addType(fieldName: 'createdAt', type: 'datetime');
		$this->addType(fieldName: 'resendOf', type: 'string');
	}//end __construct()
}//end class
