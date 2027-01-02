<?php

/**
 * Keepiq SIEM Audit Trail
 *
 * The one place that knows which audit event each SIEM sink
 * administration action emits. Extracted from SiemService so sink CRUD no
 * longer carries the audit vocabulary (AuditEventFactory, AuditEventTypes
 * and the dispatcher) alongside its own collaborators.
 *
 * Every event carries identifiers only — never endpoint credentials and
 * never the HMAC secret.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Records the audit trail of SIEM sink administration.
 */
class SiemAuditTrail {
	/**
	 * Constructor for SiemAuditTrail.
	 *
	 * @param IEventDispatcher|null $eventDispatcher The audit dispatcher
	 * @param AuditEventFactory $auditEvents The audit-event factory
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; the recorded actions carry the spec anchors.
	 */
	public function __construct(
		private ?IEventDispatcher $eventDispatcher = null,
		private AuditEventFactory $auditEvents = new AuditEventFactory(),
	) {
	}//end __construct()

	/**
	 * Record the creation of a sink.
	 *
	 * @param string $actorId The admin actor
	 * @param string $sinkId The sink id
	 * @param string $type The sink transport type
	 *
	 * @return void
	 *
	 * @spec openspec/specs/siem-audit-export/spec.md#requirement-admin-configured-syslog-and-webhook-sinks
	 */
	public function recordSinkCreated(string $actorId, string $sinkId, string $type): void {
		$this->dispatch(actorId: $actorId, event: ['eventType' => AuditEventTypes::SIEM_SINK_CREATED, 'sinkId' => $sinkId, 'type' => $type]);
	}//end recordSinkCreated()

	/**
	 * Record an update of a sink.
	 *
	 * @param string $actorId The admin actor
	 * @param string $sinkId The sink id
	 * @param string $type The sink's connector type
	 *
	 * @return void
	 *
	 * @spec openspec/specs/siem-audit-export/spec.md#requirement-admin-configured-syslog-and-webhook-sinks
	 */
	public function recordSinkUpdated(string $actorId, string $sinkId, string $type = ''): void {
		$event = ['eventType' => AuditEventTypes::SIEM_SINK_UPDATED, 'sinkId' => $sinkId];
		if ($type !== '') {
			// The connector type is an identifier; the credential never is.
			$event['type'] = $type;
		}

		$this->dispatch(actorId: $actorId, event: $event);
	}//end recordSinkUpdated()

	/**
	 * Record the deletion of a sink.
	 *
	 * @param string $actorId The admin actor
	 * @param string $sinkId The sink id
	 *
	 * @return void
	 *
	 * @spec openspec/specs/siem-audit-export/spec.md#requirement-admin-configured-syslog-and-webhook-sinks
	 */
	public function recordSinkDeleted(string $actorId, string $sinkId): void {
		$this->dispatch(actorId: $actorId, event: ['eventType' => AuditEventTypes::SIEM_SINK_DELETED, 'sinkId' => $sinkId]);
	}//end recordSinkDeleted()

	/**
	 * Record an admin test-fire of a sink and its outcome.
	 *
	 * @param string $actorId The admin actor
	 * @param string $sinkId The sink id
	 * @param string $outcome The delivery outcome (ok|failed)
	 *
	 * @return void
	 *
	 * @spec openspec/specs/siem-audit-export/spec.md#requirement-backpressure-and-observability
	 */
	public function recordSinkTested(string $actorId, string $sinkId, string $outcome): void {
		$this->dispatch(actorId: $actorId, event: ['eventType' => AuditEventTypes::SIEM_SINK_TESTED, 'sinkId' => $sinkId, 'outcome' => $outcome]);
	}//end recordSinkTested()

	/**
	 * Dispatch a SIEM audit event (identifiers only), fail-soft.
	 *
	 * The event names its type and its sink; every other key is whitelisted
	 * metadata, recorded after the sink id.
	 *
	 * @param string $actorId The admin actor
	 * @param array{eventType: string, sinkId: string}&array<string,mixed> $event The event type, the sink id and extra metadata
	 *
	 * @return void
	 */
	private function dispatch(string $actorId, array $event): void {
		$eventType = $event['eventType'];
		unset($event['eventType']);
		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forUser(
				actorId: $actorId,
				eventType: $eventType,
				objectType: 'siem_sink',
				objectId: $event['sinkId'],
				objectName: '',
				metadata: $event,
			)
		);
	}//end dispatch()
}//end class
