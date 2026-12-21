<?php

/**
 * Keepiq HandoverAudit
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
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

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Writes the handover audit lines. A created handover is one entry on the
 * handover; everything that happens to an item is an entry on its secret,
 * carrying the item id, so the secret's own audit shows it and the item log
 * can be rebuilt from it. Names and labels only: never a value, a key or an
 * assertion.
 *
 * @spec openspec/changes/portal-handover/specs/secret-audit-trail/spec.md#requirement-handover-events-are-captured
 */
class HandoverAudit {
	public const ACTOR_STAFF = 'staff';
	public const ACTOR_PORTAL = 'portal';
	public const ACTOR_SYSTEM = 'system';

	/**
	 * Constructor.
	 *
	 * @param IEventDispatcher  $dispatcher The event dispatcher
	 * @param AuditEventFactory $events     Builds audit events
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private IEventDispatcher $dispatcher,
		private AuditEventFactory $events = new AuditEventFactory(),
	) {
	}//end __construct()

	/**
	 * One `handover.created` entry naming the client, environment, recipients and labels.
	 *
	 * @param Handover                $handover The handover
	 * @param array<int, HandoverItem> $items    Its items
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portal-handover/specs/secret-audit-trail/spec.md#requirement-handover-events-are-captured
	 */
	public function created(Handover $handover, array $items): void {
		$this->dispatcher->dispatchTyped(
			$this->events->forUser(
				actorId: $handover->getCreatedBy(),
				eventType: AuditEventTypes::HANDOVER_CREATED,
				objectType: 'handover',
				objectId: $handover->getId(),
				objectName: $handover->getClientOrganisationName(),
				metadata: [
					'handoverId' => $handover->getId(),
					'clientOrganisationId' => $handover->getClientOrganisationId(),
					'clientOrganisationName' => $handover->getClientOrganisationName(),
					'environmentLabel' => $handover->getEnvironmentLabel(),
					'recipientNames' => array_map(static fn (array $r): string => (string)($r['name'] ?? ''), $handover->getRecipientsList()),
					'labels' => array_map(static fn (HandoverItem $i): string => $i->getLabel(), $items),
					'itemIds' => array_map(static fn (HandoverItem $i): string => $i->getId(), $items),
					'actorName' => $handover->getCreatedByName(),
					'expiresAt' => $handover->getExpiresAt()?->format(DATE_ATOM),
				],
			)
		);
	}//end created()

	/**
	 * An entry about one item, on its secret.
	 *
	 * @param string               $eventType One of the handover_item / rotation_request event types
	 * @param HandedItem           $handed    The item and its handover
	 * @param array<string, mixed> $actor     ['kind' => staff|portal|system, 'id' => ?string, 'name' => string]
	 * @param array<string, mixed> $extra     Extra whitelisted metadata
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portal-handover/specs/secret-audit-trail/spec.md#requirement-handover-audit-entries-name-the-portal-subject-and-hold-no-secret-material
	 */
	public function item(string $eventType, HandedItem $handed, array $actor, array $extra = []): void {
		$metadata = $this->itemMetadata(handed: $handed, actor: $actor, extra: $extra);
		$event    = $this->itemEvent(eventType: $eventType, handed: $handed, actor: $actor, metadata: $metadata);
		$this->dispatcher->dispatchTyped($event);
	}//end item()

	/**
	 * The metadata of an entry about one item.
	 *
	 * @param HandedItem           $handed The item and its handover
	 * @param array<string, mixed> $actor  The actor
	 * @param array<string, mixed> $extra  Extra whitelisted metadata
	 *
	 * @return array<string, mixed> The metadata
	 */
	private function itemMetadata(HandedItem $handed, array $actor, array $extra): array {
		return array_merge(
			[
				'itemId' => $handed->item->getId(),
				'handoverId' => $handed->handover->getId(),
				'clientOrganisationId' => $handed->handover->getClientOrganisationId(),
				'clientOrganisationName' => $handed->handover->getClientOrganisationName(),
				'environmentLabel' => $handed->handover->getEnvironmentLabel(),
				'actorName' => (string)($actor['name'] ?? ''),
				'label' => $handed->item->getLabel(),
			],
			$extra
		);
	}//end itemMetadata()

	/**
	 * The audit event of an entry about one item, attributed to the portal subject or the staff user, else to the system.
	 *
	 * @param string               $eventType The event type
	 * @param HandedItem           $handed    The item and its handover
	 * @param array<string, mixed> $actor     The actor
	 * @param array<string, mixed> $metadata  The entry's metadata
	 *
	 * @return AuditEvent The event to dispatch
	 */
	private function itemEvent(string $eventType, HandedItem $handed, array $actor, array $metadata): AuditEvent {
		$actorId = (string)($actor['id'] ?? '');
		$kind    = (string)($actor['kind'] ?? self::ACTOR_SYSTEM);
		$secret  = ['objectType' => 'secret', 'objectId' => $handed->item->getSecretId(), 'objectName' => $handed->item->getLabel()];

		if ($kind === self::ACTOR_PORTAL && $actorId !== '') {
			return $this->events->forPortalSubject(...$secret, subjectRef: $actorId, eventType: $eventType, metadata: $metadata);
		}

		if ($kind === self::ACTOR_STAFF && $actorId !== '') {
			return $this->events->forUser(...$secret, actorId: $actorId, eventType: $eventType, metadata: $metadata);
		}

		return $this->events->forSystem(...$secret, eventType: $eventType, metadata: $metadata);
	}//end itemEvent()
}//end class
