<?php

/**
 * Keepiq HandoverAdminController
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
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

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\Handover\HandoverSettings;
use OCA\Keepiq\Settings\PeopleAdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The client handover settings and release gate, in the People and
 * offboarding admin area: handover staff groups, the trust floor, evidence
 * per gate item, the recorded acceptance and the switch. Every change is
 * audited.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
 */
class HandoverAdminController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest          $request    The request
	 * @param HandoverSettings  $settings   The settings and gate
	 * @param IUserSession      $session    The user session
	 * @param IEventDispatcher  $dispatcher The event dispatcher
	 * @param AuditEventFactory $events     Builds audit events
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		IRequest $request,
		private HandoverSettings $settings,
		private IUserSession $session,
		private IEventDispatcher $dispatcher,
		private AuditEventFactory $events = new AuditEventFactory(),
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The settings and the gate.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(settings: PeopleAdminSettings::class)]
	public function show(): JSONResponse {
		return new JSONResponse(data: $this->settings->gate());
	}//end show()

	/**
	 * Store the staff groups and the trust floor.
	 *
	 * @param array<int, string> $staffGroups The groups
	 * @param string             $minTrust    substantial or high
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	#[AuthorizedAdminSetting(settings: PeopleAdminSettings::class)]
	public function update(array $staffGroups = [], string $minTrust = HandoverSettings::TRUST_FLOOR): JSONResponse {
		return $this->run(change: 'settings', item: '', action: fn () => $this->settings->update(groups: $staffGroups, minTrust: $minTrust));
	}//end update()

	/**
	 * Record evidence for a gate item.
	 *
	 * @param string $item The gate item
	 * @param string $link Where the evidence is
	 * @param string $note What it shows
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(settings: PeopleAdminSettings::class)]
	public function evidence(string $item, string $link = '', string $note = ''): JSONResponse {
		return $this->run(change: 'evidence', item: $item, action: fn () => $this->settings->recordEvidence(item: $item, link: $link, note: $note, uid: $this->uid()));
	}//end evidence()

	/**
	 * Remove a gate item's evidence; turns handovers off.
	 *
	 * @param string $item The gate item
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(settings: PeopleAdminSettings::class)]
	public function clearEvidence(string $item): JSONResponse {
		return $this->run(change: 'evidence_cleared', item: $item, action: fn () => $this->settings->clearEvidence(item: $item));
	}//end clearEvidence()

	/**
	 * Record the acceptance of the gate.
	 *
	 * @param string $acceptedBy Who accepts
	 * @param string $statement  The acceptance
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(settings: PeopleAdminSettings::class)]
	public function acceptance(string $acceptedBy = '', string $statement = ''): JSONResponse {
		return $this->run(change: 'acceptance', item: '', action: fn () => $this->settings->recordAcceptance(acceptedBy: $acceptedBy, statement: $statement, uid: $this->uid()));
	}//end acceptance()

	/**
	 * Turn client handovers on; refused while the gate is open.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(settings: PeopleAdminSettings::class)]
	public function enable(): JSONResponse {
		return $this->run(change: 'enabled', item: '', action: fn () => $this->settings->enable());
	}//end enable()

	/**
	 * Turn client handovers off; always possible.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(settings: PeopleAdminSettings::class)]
	public function disable(): JSONResponse {
		return $this->run(change: 'disabled', item: '', action: fn () => $this->settings->disable());
	}//end disable()

	/**
	 * Run a change, audit it and answer the gate, or the refusal.
	 *
	 * @param string   $change What changed
	 * @param string   $item   The gate item, or ''
	 * @param callable $action The change
	 *
	 * @return JSONResponse
	 */
	private function run(string $change, string $item, callable $action): JSONResponse {
		try {
			$action();
		} catch (HandoverException $refusal) {
			return new JSONResponse(data: ['message' => $refusal->getMessage(), 'gate' => $this->settings->gate()], statusCode: $refusal->getStatus());
		}

		$this->dispatcher->dispatchTyped(
			$this->events->forUser(
				actorId: $this->uid(),
				eventType: AuditEventTypes::HANDOVER_GATE_CHANGED,
				objectType: 'handover_gate',
				objectId: 'client_handover',
				objectName: null,
				metadata: ['change' => $change, 'gateItem' => $item, 'enabled' => $this->settings->isEnabled()]
			)
		);

		return new JSONResponse(data: $this->settings->gate());
	}//end run()

	/**
	 * The acting admin's uid.
	 *
	 * @return string
	 */
	private function uid(): string {
		return (string)$this->session->getUser()?->getUID();
	}//end uid()
}//end class
