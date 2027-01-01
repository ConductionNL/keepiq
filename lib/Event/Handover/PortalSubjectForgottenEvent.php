<?php

/**
 * Keepiq PortalSubjectForgottenEvent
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
 * Dispatched by the client portal when a portal account is deleted, so keepiq
 * anonymises that subject's name on handovers and in the audit.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
 */
class PortalSubjectForgottenEvent extends Event {
	/**
	 * Constructor.
	 *
	 * @param string $subjectRef The deleted portal account's subject ref
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private string $subjectRef,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The deleted portal account's subject ref.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function getSubjectRef(): string {
		return $this->subjectRef;
	}//end getSubjectRef()
}//end class
