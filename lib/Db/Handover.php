<?php

/**
 * Keepiq Handover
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
 * One handover: one client organisation and one environment, its recipients and conditions. The items are HandoverItem rows.
 *
 * @method string getClientOrganisationId()
 * @method void setClientOrganisationId(string $clientOrganisationId)
 * @method string getClientOrganisationName()
 * @method void setClientOrganisationName(string $clientOrganisationName)
 * @method string getEnvironmentRef()
 * @method void setEnvironmentRef(string $environmentRef)
 * @method string getEnvironmentLabel()
 * @method void setEnvironmentLabel(string $environmentLabel)
 * @method string getRecipients()
 * @method void setRecipients(string $recipients)
 * @method string getNote()
 * @method void setNote(string $note)
 * @method ?DateTime getExpiresAt()
 * @method void setExpiresAt(?DateTime $expiresAt)
 * @method bool getConfirmationRequired()
 * @method void setConfirmationRequired(bool $confirmationRequired)
 * @method bool getRotationAllowed()
 * @method void setRotationAllowed(bool $rotationAllowed)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 * @method string getCreatedByName()
 * @method void setCreatedByName(string $createdByName)
 * @method ?DateTime getCreatedAt()
 * @method void setCreatedAt(?DateTime $createdAt)
 * @method ?string getResendOf()
 * @method void setResendOf(?string $resendOf)
 * @method ?string getRotationRequestId()
 * @method void setRotationRequestId(?string $rotationRequestId)
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
 *
 * @SuppressWarnings(PHPMD.LongVariable) Property names mirror the columns.
 */
class Handover extends Entity {

	use StringPrimaryKey;

	/**
	 * The pipelinq client uuid.
	 *
	 * @var string
	 */
	protected string $clientOrganisationId = '';

	/**
	 * The client name at handover time.
	 *
	 * @var string
	 */
	protected string $clientOrganisationName = '';

	/**
	 * The stackiq installation reference.
	 *
	 * @var string
	 */
	protected string $environmentRef = '';

	/**
	 * The environment label as stackiq answered it.
	 *
	 * @var string
	 */
	protected string $environmentLabel = '';

	/**
	 * JSON list of {subjectRef, name}.
	 *
	 * @var string
	 */
	protected string $recipients = '[]';

	/**
	 * The note for the client; never a secret.
	 *
	 * @var string
	 */
	protected string $note = '';

	/**
	 * When unseen items expire.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $expiresAt = null;

	/**
	 * Whether the client confirms receipt.
	 *
	 * @var boolean
	 */
	protected bool $confirmationRequired = false;

	/**
	 * Whether the client may request rotation.
	 *
	 * @var boolean
	 */
	protected bool $rotationAllowed = false;

	/**
	 * The staff uid.
	 *
	 * @var string
	 */
	protected string $createdBy = '';

	/**
	 * The staff display name at handover time.
	 *
	 * @var string
	 */
	protected string $createdByName = '';

	/**
	 * When it was created.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $createdAt = null;

	/**
	 * The item this handover replaces, if any.
	 *
	 * @var string|null
	 */
	protected ?string $resendOf = null;

	/**
	 * The rotation request this handover follows up, if any.
	 *
	 * @var string|null
	 */
	protected ?string $rotationRequestId = null;

	/**
	 * Constructor: column types.
	 *
	 * @spec exclude Entity type registration only.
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
		$this->addType(fieldName: 'createdByName', type: 'string');
		$this->addType(fieldName: 'createdAt', type: 'datetime');
		$this->addType(fieldName: 'resendOf', type: 'string');
		$this->addType(fieldName: 'rotationRequestId', type: 'string');
	}//end __construct()

	/**
	 * The recipients as a list of {subjectRef, name}.
	 *
	 * @return array<int, mixed>
	 *
	 * @spec exclude Entity accessor only.
	 */
	public function getRecipientsList(): array {
		$decoded = json_decode((string)$this->recipients, true);
		if (is_array($decoded) === false) {
			return [];
		}

		return array_values($decoded);
	}//end getRecipientsList()
}//end class
