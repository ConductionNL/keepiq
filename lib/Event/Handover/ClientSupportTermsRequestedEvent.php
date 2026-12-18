<?php

/**
 * Keepiq ClientSupportTermsRequestedEvent
 *
 * @category Event
 * @package  OCA\Keepiq\Event\Handover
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

namespace OCA\Keepiq\Event\Handover;

use OCP\EventDispatcher\Event;

/**
 * Which deadline does the client's support agreement set for a rotation
 * request? Answered by the owner of support agreements (pipelinq contracts)
 * with an ISO 8601 deadline and the agreement's label. Unanswered or
 * malformed means no deadline; keepiq never invents one.
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-client-s-agreement-or-none-req-crr-003
 */
class ClientSupportTermsRequestedEvent extends Event {
	/**
	 * The deadline, once answered.
	 *
	 * @var string|null
	 */
	private ?string $deadlineAt = null;

	/**
	 * The agreement's label, once answered.
	 *
	 * @var string|null
	 */
	private ?string $agreementLabel = null;

	/**
	 * Constructor.
	 *
	 * @param string $clientOrganisationId The pipelinq client uuid
	 * @param string $reason               The rotation reason
	 * @param string $urgency              `today` or `maintenance_window`
	 * @param string $requestedAt          When the client asked, ISO 8601
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private string $clientOrganisationId,
		private string $reason,
		private string $urgency,
		private string $requestedAt,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The client organisation asked for.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-client-s-agreement-or-none-req-crr-003
	 */
	public function getClientOrganisationId(): string {
		return $this->clientOrganisationId;
	}//end getClientOrganisationId()

	/**
	 * The rotation reason.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-client-s-agreement-or-none-req-crr-003
	 */
	public function getReason(): string {
		return $this->reason;
	}//end getReason()

	/**
	 * The urgency the client chose.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-client-s-agreement-or-none-req-crr-003
	 */
	public function getUrgency(): string {
		return $this->urgency;
	}//end getUrgency()

	/**
	 * When the client asked, ISO 8601.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-client-s-agreement-or-none-req-crr-003
	 */
	public function getRequestedAt(): string {
		return $this->requestedAt;
	}//end getRequestedAt()

	/**
	 * Answer with a deadline and the agreement's label. A deadline that does
	 * not parse is ignored, so the request stays without one.
	 *
	 * @param string $deadlineAt     The deadline, ISO 8601
	 * @param string $agreementLabel The agreement, for example "SLA Plus: 4 kantooruren"
	 *
	 * @return void
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-client-s-agreement-or-none-req-crr-003
	 */
	public function answer(string $deadlineAt, string $agreementLabel): void {
		if (strtotime($deadlineAt) === false || trim($agreementLabel) === '') {
			return;
		}

		$this->deadlineAt     = $deadlineAt;
		$this->agreementLabel = mb_substr(trim($agreementLabel), 0, 255);
	}//end answer()

	/**
	 * The deadline, or null when nobody answered.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-client-s-agreement-or-none-req-crr-003
	 */
	public function getDeadlineAt(): ?string {
		return $this->deadlineAt;
	}//end getDeadlineAt()

	/**
	 * The agreement's label, or null when nobody answered.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-client-s-agreement-or-none-req-crr-003
	 */
	public function getAgreementLabel(): ?string {
		return $this->agreementLabel;
	}//end getAgreementLabel()
}//end class
