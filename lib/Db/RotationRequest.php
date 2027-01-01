<?php

/**
 * Keepiq RotationRequest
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
 * A client request to rotate a handed-over secret, with the three approval steps.
 *
 * @method string getReference()
 * @method void setReference(string $reference)
 * @method string getItemId()
 * @method void setItemId(string $itemId)
 * @method string getSecretId()
 * @method void setSecretId(string $secretId)
 * @method string getClientOrganisationId()
 * @method void setClientOrganisationId(string $clientOrganisationId)
 * @method string getRequestedBy()
 * @method void setRequestedBy(string $requestedBy)
 * @method string getRequestedByName()
 * @method void setRequestedByName(string $requestedByName)
 * @method string getReason()
 * @method void setReason(string $reason)
 * @method string getUrgency()
 * @method void setUrgency(string $urgency)
 * @method string getNote()
 * @method void setNote(string $note)
 * @method string getNotify()
 * @method void setNotify(string $notify)
 * @method ?DateTime getDeadlineAt()
 * @method void setDeadlineAt(?DateTime $deadlineAt)
 * @method ?string getAgreementLabel()
 * @method void setAgreementLabel(?string $agreementLabel)
 * @method string getState()
 * @method void setState(string $state)
 * @method bool getIncident()
 * @method void setIncident(bool $incident)
 * @method ?DateTime getStepVaultAt()
 * @method void setStepVaultAt(?DateTime $stepVaultAt)
 * @method ?string getStepVaultBy()
 * @method void setStepVaultBy(?string $stepVaultBy)
 * @method ?DateTime getStepTargetAt()
 * @method void setStepTargetAt(?DateTime $stepTargetAt)
 * @method ?string getStepTargetBy()
 * @method void setStepTargetBy(?string $stepTargetBy)
 * @method bool getStepsSkipped()
 * @method void setStepsSkipped(bool $stepsSkipped)
 * @method ?DateTime getStepHandoverAt()
 * @method void setStepHandoverAt(?DateTime $stepHandoverAt)
 * @method ?string getFollowUpHandoverId()
 * @method void setFollowUpHandoverId(?string $followUpHandoverId)
 * @method ?string getDeclineReason()
 * @method void setDeclineReason(?string $declineReason)
 * @method ?string getDeclinedBy()
 * @method void setDeclinedBy(?string $declinedBy)
 * @method ?DateTime getCreatedAt()
 * @method void setCreatedAt(?DateTime $createdAt)
 * @method ?DateTime getClosedAt()
 * @method void setClosedAt(?DateTime $closedAt)
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-client-administrator-requests-rotation-of-a-received-item-req-crr-001
 */
class RotationRequest extends Entity {

	use StringPrimaryKey;

	/**
	 * RV-<year>-<seq>, shown to both sides.
	 *
	 * @var string
	 */
	protected string $reference = '';

	/**
	 * The handover item the client received.
	 *
	 * @var string
	 */
	protected string $itemId = '';

	/**
	 * The secret behind it; never sent to the portal.
	 *
	 * @var string
	 */
	protected string $secretId = '';

	/**
	 * The pipelinq client uuid.
	 *
	 * @var string
	 */
	protected string $clientOrganisationId = '';

	/**
	 * The portal subject.
	 *
	 * @var string
	 */
	protected string $requestedBy = '';

	/**
	 * Their name at that moment.
	 *
	 * @var string
	 */
	protected string $requestedByName = '';

	/**
	 * The reason.
	 *
	 * @var string
	 */
	protected string $reason = '';

	/**
	 * today or maintenance_window.
	 *
	 * @var string
	 */
	protected string $urgency = '';

	/**
	 * The client's words; never a secret.
	 *
	 * @var string
	 */
	protected string $note = '';

	/**
	 * JSON list of {subjectRef, name} who are told and receive the follow-up.
	 *
	 * @var string
	 */
	protected string $notify = '[]';

	/**
	 * The deadline from the agreement, or null.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $deadlineAt = null;

	/**
	 * The agreement's label, or null.
	 *
	 * @var string|null
	 */
	protected ?string $agreementLabel = null;

	/**
	 * open, in_progress, handed_over, closed or declined.
	 *
	 * @var string
	 */
	protected string $state = 'open';

	/**
	 * Whether the reason was suspected misuse.
	 *
	 * @var boolean
	 */
	protected bool $incident = false;

	/**
	 * Step 1 done: a new version in the vault.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $stepVaultAt = null;

	/**
	 * Who recorded step 1.
	 *
	 * @var string|null
	 */
	protected ?string $stepVaultBy = null;

	/**
	 * Step 2 done: replaced on the target system.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $stepTargetAt = null;

	/**
	 * Who recorded step 2.
	 *
	 * @var string|null
	 */
	protected ?string $stepTargetBy = null;

	/**
	 * Steps 1 and 2 skipped because the old value was never seen.
	 *
	 * @var boolean
	 */
	protected bool $stepsSkipped = false;

	/**
	 * Step 3 done: the follow-up handover.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $stepHandoverAt = null;

	/**
	 * The follow-up handover.
	 *
	 * @var string|null
	 */
	protected ?string $followUpHandoverId = null;

	/**
	 * Why staff declined; read by the client.
	 *
	 * @var string|null
	 */
	protected ?string $declineReason = null;

	/**
	 * Who declined.
	 *
	 * @var string|null
	 */
	protected ?string $declinedBy = null;

	/**
	 * When it was requested.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $createdAt = null;

	/**
	 * When it closed or was declined.
	 *
	 * @var DateTime|null
	 */
	protected ?DateTime $closedAt = null;

	/**
	 * Constructor: column types.
	 *
	 * @spec exclude Entity type registration only.
	 */
	public function __construct() {
		$this->addType(fieldName: 'id', type: 'string');
		$this->addType(fieldName: 'reference', type: 'string');
		$this->addType(fieldName: 'itemId', type: 'string');
		$this->addType(fieldName: 'secretId', type: 'string');
		$this->addType(fieldName: 'clientOrganisationId', type: 'string');
		$this->addType(fieldName: 'requestedBy', type: 'string');
		$this->addType(fieldName: 'requestedByName', type: 'string');
		$this->addType(fieldName: 'reason', type: 'string');
		$this->addType(fieldName: 'urgency', type: 'string');
		$this->addType(fieldName: 'note', type: 'string');
		$this->addType(fieldName: 'notify', type: 'string');
		$this->addType(fieldName: 'deadlineAt', type: 'datetime');
		$this->addType(fieldName: 'agreementLabel', type: 'string');
		$this->addType(fieldName: 'state', type: 'string');
		$this->addType(fieldName: 'incident', type: 'boolean');
		$this->addType(fieldName: 'stepVaultAt', type: 'datetime');
		$this->addType(fieldName: 'stepVaultBy', type: 'string');
		$this->addType(fieldName: 'stepTargetAt', type: 'datetime');
		$this->addType(fieldName: 'stepTargetBy', type: 'string');
		$this->addType(fieldName: 'stepsSkipped', type: 'boolean');
		$this->addType(fieldName: 'stepHandoverAt', type: 'datetime');
		$this->addType(fieldName: 'followUpHandoverId', type: 'string');
		$this->addType(fieldName: 'declineReason', type: 'string');
		$this->addType(fieldName: 'declinedBy', type: 'string');
		$this->addType(fieldName: 'createdAt', type: 'datetime');
		$this->addType(fieldName: 'closedAt', type: 'datetime');
	}//end __construct()

	/**
	 * The notified administrators.
	 *
	 * @return array<int, mixed>
	 *
	 * @spec exclude Entity accessor only.
	 */
	public function getNotifyList(): array {
		$decoded = json_decode((string)$this->notify, true);
		if (is_array($decoded) === false) {
			return [];
		}

		return array_values($decoded);
	}//end getNotifyList()
}//end class
