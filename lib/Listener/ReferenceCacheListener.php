<?php

/**
 * Keepiq Reference Cache Listener
 *
 * Reads Keepiq's own audit stream and drops the cached reference cards of a
 * secret, folder or application when it is written: renamed, moved,
 * shared, archived, trashed or deleted. Read events change nothing a card
 * shows, so they are ignored.
 *
 * @category Reference
 * @package  OCA\Keepiq\Reference
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Listener;

use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Reference\KeepiqLink;
use OCA\Keepiq\Reference\KeepiqReferenceCache;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Invalidates reference cards on item writes.
 *
 * @implements IEventListener<AuditEvent>
 *
 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
 */
class ReferenceCacheListener implements IEventListener {

	/**
	 * Audit object types that have a card, to their link kind.
	 */
	private const KINDS = [
		'secret' => KeepiqLink::KIND_SECRET,
		'folder' => KeepiqLink::KIND_FOLDER,
		'application' => KeepiqLink::KIND_APPLICATION,
	];

	/**
	 * Audit events that read an item without changing it.
	 */
	private const READS = [
		AuditEventTypes::SECRET_READ,
		AuditEventTypes::SECRET_USED,
		AuditEventTypes::APPLICATION_TOKEN_ISSUED,
		AuditEventTypes::APPLICATION_SECRET_RETRIEVED,
	];

	/**
	 * @param KeepiqReferenceCache $cache The reference card cache
	 */
	public function __construct(
		private KeepiqReferenceCache $cache,
	) {
	}//end __construct()

	/**
	 * Drop the cards of the item an audited write touched.
	 *
	 * @param Event $event The dispatched event
	 *
	 * @return void
	 *
	 * @spec openspec/changes/reference-provider/specs/link-references/spec.md#requirement-keepiq-links-resolve-to-cards-that-never-expose-a-secret
	 */
	public function handle(Event $event): void {
		if ($event instanceof AuditEvent === false) {
			return;
		}

		$kind = self::KINDS[$event->getObjectType()] ?? null;
		$id = $event->getObjectId();
		if ($kind === null || $id === null || in_array($event->getEventType(), self::READS, true) === true) {
			return;
		}

		$this->cache->forget(kind: $kind, id: $id);
	}//end handle()
}//end class
