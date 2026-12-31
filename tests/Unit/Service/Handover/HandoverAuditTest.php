<?php

/**
 * Unit tests for HandoverAudit.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\Handover\HandedItem;
use OCA\Keepiq\Service\Handover\HandoverAudit;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Audit events for handovers carry names and ids, never a value.
 */
#[AllowMockObjectsWithoutExpectations]
class HandoverAuditTest extends TestCase {
	/**
	 * Build a handover and item.
	 *
	 * @return array{0: Handover, 1: HandoverItem}
	 */
	private function pair(): array {
		$handover = new Handover();
		$handover->setId('h-1');
		$handover->setClientOrganisationId('org-1');
		$handover->setClientOrganisationName('Acme');
		$handover->setEnvironmentLabel('Production');
		$handover->setCreatedBy('alice');
		$handover->setCreatedByName('Alice');
		$handover->setExpiresAt(new DateTime('2026-12-24 10:00:00'));
		$handover->setRecipients(json_encode([['subjectRef' => 'a', 'name' => 'Anna']]));
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setSecretId('s-1');
		$item->setLabel('API key');
		return [$handover, $item];
	}//end pair()

	/**
	 * Build an audit helper that captures the dispatched event.
	 *
	 * @param AuditEvent|null $captured The captured event, by reference
	 *
	 * @return HandoverAudit
	 */
	private function audit(?AuditEvent &$captured): HandoverAudit {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (AuditEvent $event) use (&$captured): void {
				$captured = $event;
			}
		);
		return new HandoverAudit($dispatcher);
	}//end audit()

	/**
	 * Creation records the staff actor, recipients and item labels.
	 *
	 * @return void
	 */
	public function testCreatedRecordsTheStaffActor(): void {
		[$handover, $item] = $this->pair();
		$event = null;
		$this->audit($event)->created($handover, [$item]);

		$this->assertSame(AuditEventTypes::HANDOVER_CREATED, $event->getEventType());
		$this->assertSame(AuditEvent::ACTOR_USER, $event->getActorType());
		$this->assertSame('alice', $event->getActorId());
		$this->assertSame(['Anna'], $event->getMetadata()['recipientNames']);
		$this->assertSame(['API key'], $event->getMetadata()['labels']);
	}//end testCreatedRecordsTheStaffActor()

	/**
	 * The actor kind picks the event actor, and an empty id falls back to the system.
	 *
	 * @return void
	 */
	public function testItemEventActorFollowsTheKind(): void {
		[$handover, $item] = $this->pair();
		$cases = [
			[['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => 'portal:a', 'name' => 'Anna'], AuditEvent::ACTOR_PORTAL_SUBJECT],
			[['kind' => HandoverAudit::ACTOR_STAFF, 'id' => 'alice', 'name' => 'Alice'], AuditEvent::ACTOR_USER],
			[['kind' => HandoverAudit::ACTOR_STAFF, 'id' => '', 'name' => ''], null],
			[['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => '', 'name' => ''], null],
			[['kind' => HandoverAudit::ACTOR_SYSTEM, 'name' => ''], null],
		];
		foreach ($cases as [$actor, $type]) {
			$event = null;
			$this->audit($event)->item(AuditEventTypes::HANDOVER_ITEM_REVEALED, new HandedItem($item, $handover), $actor, ['reason' => 'x']);
			$this->assertSame('s-1', $event->getObjectId());
			$this->assertSame('x', $event->getMetadata()['reason']);
			$this->assertSame('i-1', $event->getMetadata()['itemId']);
			$this->assertSame((string)($actor['name'] ?? ''), $event->getMetadata()['actorName']);
			if ($type !== null) {
				$this->assertSame($type, $event->getActorType());
				$this->assertSame($actor['id'], $event->getActorId());
			} else {
				$this->assertNotSame(AuditEvent::ACTOR_USER, $event->getActorType());
				$this->assertNotSame(AuditEvent::ACTOR_PORTAL_SUBJECT, $event->getActorType());
			}
		}
	}//end testItemEventActorFollowsTheKind()

	/**
	 * Three items to two recipients give one created entry naming client, environment, recipients and labels.
	 *
	 * @return void
	 */
	public function testOneCreatedEntryNamesTheClientTheEnvironmentTheRecipientsAndEveryLabel(): void {
		[$handover, $item] = $this->pair();
		$handover->setRecipients(json_encode([['subjectRef' => 'f', 'name' => 'Fatima'], ['subjectRef' => 'j', 'name' => 'Joris']]));
		$second = new HandoverItem();
		$second->setId('i-2');
		$second->setLabel('Client secret');
		$third = new HandoverItem();
		$third->setId('i-3');
		$third->setLabel('SMTP password');

		$events     = [];
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (AuditEvent $event) use (&$events): void {
				$events[] = $event;
			}
		);
		(new HandoverAudit($dispatcher))->created($handover, [$item, $second, $third]);

		$this->assertCount(1, $events);
		$meta = $events[0]->getMetadata();
		$this->assertSame('Acme', $meta['clientOrganisationName']);
		$this->assertSame('Production', $meta['environmentLabel']);
		$this->assertSame(['Fatima', 'Joris'], $meta['recipientNames']);
		$this->assertSame(['API key', 'Client secret', 'SMTP password'], $meta['labels']);
	}//end testOneCreatedEntryNamesTheClientTheEnvironmentTheRecipientsAndEveryLabel()

	/**
	 * A reveal by a portal subject names the client and holds no secret material.
	 *
	 * @return void
	 */
	public function testARevealByAPortalSubjectNamesThemAndHoldsNoValue(): void {
		[$handover, $item] = $this->pair();
		$item->setCiphertext('CIPHERTEXT');
		$item->setWrappedKey('WRAPPED');
		$event = null;
		$this->audit($event)->item(
			AuditEventTypes::HANDOVER_ITEM_REVEALED,
			new HandedItem($item, $handover),
			['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => 'portal:f', 'name' => 'Fatima']
		);

		$this->assertSame(AuditEventTypes::HANDOVER_ITEM_REVEALED, $event->getEventType());
		$this->assertSame(AuditEvent::ACTOR_PORTAL_SUBJECT, $event->getActorType());
		$this->assertSame('Fatima', $event->getMetadata()['actorName']);
		$this->assertSame('Acme', $event->getMetadata()['clientOrganisationName']);
		$this->assertStringNotContainsString('CIPHERTEXT', json_encode($event->getMetadata()));
		$this->assertStringNotContainsString('WRAPPED', json_encode($event->getMetadata()));
	}//end testARevealByAPortalSubjectNamesThemAndHoldsNoValue()

	/**
	 * A refused reveal names the failed check and holds no assertion.
	 *
	 * @return void
	 */
	public function testARefusedRevealNamesTheFailedCheckAndHoldsNoAssertion(): void {
		[$handover, $item] = $this->pair();
		$event = null;
		$this->audit($event)->item(
			AuditEventTypes::HANDOVER_ITEM_REVEAL_FAILED,
			new HandedItem($item, $handover),
			['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => 'portal:f', 'name' => 'Fatima'],
			['check' => 'subject_is_administrator']
		);

		$this->assertSame(AuditEventTypes::HANDOVER_ITEM_REVEAL_FAILED, $event->getEventType());
		$this->assertSame('subject_is_administrator', $event->getMetadata()['check']);
		$this->assertArrayNotHasKey('assertion', $event->getMetadata());
	}//end testARefusedRevealNamesTheFailedCheckAndHoldsNoAssertion()
}//end class
