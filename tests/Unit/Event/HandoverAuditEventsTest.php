<?php

/**
 * The portal handover audit events and the portal subject actor.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Event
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

namespace OCA\Keepiq\Tests\Unit\Event;

use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Audit\AuditMetadataPolicy;
use PHPUnit\Framework\TestCase;

/**
 * portal-handover 3.5 (secret-audit-trail delta): the seven handover events
 * are known to the metadata policy, name client, environment, names and
 * labels, and can never carry a value, a key or the assertion.
 *
 * @spec openspec/changes/portal-handover/specs/secret-audit-trail/spec.md
 */
class HandoverAuditEventsTest extends TestCase {
	private const HANDOVER_TYPES = [
		AuditEventTypes::HANDOVER_CREATED,
		AuditEventTypes::HANDOVER_ITEM_REVEALED,
		AuditEventTypes::HANDOVER_ITEM_REVEAL_FAILED,
		AuditEventTypes::HANDOVER_ITEM_REVOKED,
		AuditEventTypes::HANDOVER_ITEM_EXPIRED,
		AuditEventTypes::HANDOVER_ITEM_REMINDED,
		AuditEventTypes::HANDOVER_ITEM_RESENT,
	];

	/**
	 * The event types are the ones the spec names.
	 *
	 * @return void
	 */
	public function testTheSevenEventTypesAreTheSpecsNames(): void {
		$this->assertSame(
			[
				'handover.created',
				'handover_item.revealed',
				'handover_item.reveal_failed',
				'handover_item.revoked',
				'handover_item.expired',
				'handover_item.reminded',
				'handover_item.resent',
			],
			self::HANDOVER_TYPES
		);
	}//end testTheSevenEventTypesAreTheSpecsNames()

	/**
	 * Every handover event is whitelisted, and no whitelist names secret material.
	 *
	 * @return void
	 */
	public function testEveryHandoverEventIsWhitelistedWithoutSecretKeys(): void {
		foreach (self::HANDOVER_TYPES as $type) {
			$this->assertArrayHasKey($type, AuditMetadataPolicy::WHITELIST, $type);
			$this->assertSame([], array_intersect(AuditMetadataPolicy::WHITELIST[$type], AuditMetadataPolicy::FORBIDDEN_KEYS), $type);
		}
	}//end testEveryHandoverEventIsWhitelistedWithoutSecretKeys()

	/**
	 * Noor's handover names the client, the environment, the recipients and the labels.
	 *
	 * @return void
	 */
	public function testCreatedNamesClientEnvironmentRecipientsAndLabels(): void {
		$keys = AuditMetadataPolicy::WHITELIST[AuditEventTypes::HANDOVER_CREATED];
		foreach (['clientOrganisationName', 'environmentLabel', 'recipientNames', 'itemLabels'] as $key) {
			$this->assertContains($key, $keys);
		}
	}//end testCreatedNamesClientEnvironmentRecipientsAndLabels()

	/**
	 * A refused reveal records the failed check; a revoke its reason.
	 *
	 * @return void
	 */
	public function testFailedRevealNamesTheCheckAndRevokeTheReason(): void {
		$this->assertContains('failedCheck', AuditMetadataPolicy::WHITELIST[AuditEventTypes::HANDOVER_ITEM_REVEAL_FAILED]);
		$this->assertContains('reason', AuditMetadataPolicy::WHITELIST[AuditEventTypes::HANDOVER_ITEM_REVOKED]);
	}//end testFailedRevealNamesTheCheckAndRevokeTheReason()

	/**
	 * The content key, its wrapped form and the assertion are forbidden in any entry.
	 *
	 * @return void
	 */
	public function testKeyMaterialAndAssertionAreForbidden(): void {
		foreach (['wrappedKey', 'contentKey', 'assertion', 'value', 'ciphertext'] as $key) {
			$this->assertContains($key, AuditMetadataPolicy::FORBIDDEN_KEYS, $key);
		}
	}//end testKeyMaterialAndAssertionAreForbidden()

	/**
	 * Fatima's reveal is actored by her portal subject reference.
	 *
	 * @return void
	 */
	public function testARevealIsActoredByThePortalSubject(): void {
		$event = AuditEvent::forPortalSubject(
			subjectRef: 'portal:fatima',
			eventType: AuditEventTypes::HANDOVER_ITEM_REVEALED,
			objectType: 'secret',
			objectId: 'secret-1',
			objectName: 'API-sleutel OpenRegister',
			metadata: ['handoverId' => 'h1', 'label' => 'API-sleutel OpenRegister', 'subjectName' => 'Fatima']
		);

		$this->assertSame('portal_subject', $event->getActorType());
		$this->assertSame('portal:fatima', $event->getActorId());
		$this->assertSame(AuditEventTypes::HANDOVER_ITEM_REVEALED, $event->getEventType());
		$this->assertSame('Fatima', $event->getMetadata()['subjectName']);
		$this->assertLessThanOrEqual(16, strlen(AuditEvent::ACTOR_PORTAL_SUBJECT), 'actor_type column is 16 wide');
	}//end testARevealIsActoredByThePortalSubject()
}//end class
