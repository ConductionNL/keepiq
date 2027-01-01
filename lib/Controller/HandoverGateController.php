<?php

/**
 * Keepiq admin API: the client handover release gate
 *
 * Client handovers stay off until every gate item of handover-hardening D2
 * has recorded evidence and the acceptance of the gate is recorded. Turning
 * them off is always possible and stops reveals at once. Guarded by the
 * People and offboarding admin area.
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
use Throwable;

/**
 * The release gate, staff groups and the trust floor.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
 */
class HandoverGateController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest          $request     The request
	 * @param IUserSession      $userSession The session
	 * @param HandoverSettings  $settings    The gate and staff settings
	 * @param AuditEventFactory $events      Audit events
	 * @param IEventDispatcher  $dispatcher  The dispatcher
	 */
	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private HandoverSettings $settings,
		private AuditEventFactory $events,
		private IEventDispatcher $dispatcher,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * The gate: switch, staff groups, trust floor, items with evidence, acceptance.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function show(): JSONResponse {
		return new JSONResponse(data: $this->settings->gate());
	}//end show()

	/**
	 * Staff groups and the trust floor (substantial or high, never lower).
	 *
	 * @param array<int, string> $staffGroups The groups whose members may hand over
	 * @param string             $minTrust    substantial or high
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400
	 *
	 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-named-staff-can-hand-over-req-cos-006
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function update(array $staffGroups=[], string $minTrust='substantial'): JSONResponse {
		return $this->run(
			change: fn () => $this->settings->update(groups: $staffGroups, minTrust: $minTrust),
			metadata: ['change' => 'settings']
		);
	}//end update()

	/**
	 * Record the evidence of one gate item.
	 *
	 * @param string $item The gate item
	 * @param string $link Where the evidence is
	 * @param string $note A short note
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function evidence(string $item='', string $link='', string $note=''): JSONResponse {
		return $this->run(
			change: fn () => $this->settings->recordEvidence(item: $item, link: $link, note: $note, uid: $this->uid()),
			metadata: ['change' => 'evidence', 'gateItem' => $item]
		);
	}//end evidence()

	/**
	 * Clear the evidence of one gate item; this also turns handovers off.
	 *
	 * @param string $item The gate item
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status none
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function clearEvidence(string $item): JSONResponse {
		return $this->run(
			change: fn () => $this->settings->clearEvidence(item: $item),
			metadata: ['change' => 'evidence_cleared', 'gateItem' => $item]
		);
	}//end clearEvidence()

	/**
	 * Record who accepted the gate, with their statement.
	 *
	 * @param string $acceptedBy Who accepts (Ruben, by design D2)
	 * @param string $statement  The statement, including accepted findings
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function acceptance(string $acceptedBy='', string $statement=''): JSONResponse {
		return $this->run(
			change: fn () => $this->settings->recordAcceptance(acceptedBy: $acceptedBy, statement: $statement, uid: $this->uid()),
			metadata: ['change' => 'acceptance']
		);
	}//end acceptance()

	/**
	 * Turn client handovers on; refused while the gate is open.
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 409
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function enable(): JSONResponse {
		return $this->run(change: fn () => $this->settings->enable(), metadata: ['change' => 'enabled']);
	}//end enable()

	/**
	 * Turn client handovers off; always possible, stops reveals at once.
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status none
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
	 */
	#[AuthorizedAdminSetting(PeopleAdminSettings::class)]
	public function disable(): JSONResponse {
		return $this->run(change: fn () => $this->settings->disable(), metadata: ['change' => 'disabled']);
	}//end disable()

	/**
	 * Run a change, audit it, and answer the gate or the refusal.
	 *
	 * @param callable             $change   The change
	 * @param array<string, mixed> $metadata What changed, for the audit
	 *
	 * @return JSONResponse
	 */
	private function run(callable $change, array $metadata): JSONResponse {
		try {
			$change();
		} catch (HandoverException $exception) {
			return new JSONResponse(
				data: [
					'message' => $exception->getMessage(),
					'check' => $exception->getCheck(),
					'openItems' => $this->settings->gate()['openItems'],
				],
				statusCode: $exception->getStatus()
			);
		}

		try {
			$this->dispatcher->dispatchTyped(
				$this->events->forUser(
					actorId: $this->uid(),
					eventType: AuditEventTypes::HANDOVER_GATE_CHANGED,
					objectType: 'handover_gate',
					metadata: $metadata + ['enabled' => $this->settings->isEnabled()]
				)
			);
		} catch (Throwable) {
			// The audit is fail-soft (secret-audit-trail); the nightly reconciliation covers items, not settings.
		}

		return new JSONResponse(data: $this->settings->gate());
	}//end run()

	/**
	 * The acting admin.
	 *
	 * @return string
	 */
	private function uid(): string {
		return (string)$this->userSession->getUser()?->getUID();
	}//end uid()
}//end class
