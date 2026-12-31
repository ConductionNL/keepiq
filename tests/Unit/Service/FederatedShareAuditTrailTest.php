<?php

/**
 * Unit tests for FederatedShareAuditTrail.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\FederatedShareAuditTrail;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;

/**
 * Every federated-share entry names the share row and the partner, points at
 * the right secret, picks the right actor and carries no key material.
 *
 * @covers \OCA\Keepiq\Service\FederatedShareAuditTrail
 * @uses   \OCA\Keepiq\Event\Audit\AuditEvent
 * @uses   \OCA\Keepiq\Event\Audit\AuditEventFactory
 */
#[UsesClass(FederatedShare::class)]
#[UsesClass(FederatedInbound::class)]
#[UsesTrait(StringPrimaryKey::class)]
class FederatedShareAuditTrailTest extends TestCase {
	/**
	 * An outbound share of alice's secret to a partner cloud.
	 *
	 * @return FederatedShare
	 */
	private function outbound(): FederatedShare {
		$row = new FederatedShare();
		$row->setId('share-1');
		$row->setSourceSecretId('secret-9');
		$row->setOwnerId('alice');
		$row->setRecipientCloudId('bob@partner.example');
		$row->setPartnerId('partner-3');
		$row->setKey('ciphertext-key');
		$row->setSharedSecretHash('hash-bytes');

		return $row;
	}//end outbound()

	/**
	 * An inbound share announced by a partner cloud.
	 *
	 * @param string|null $copyId The local read-only copy, once accepted
	 *
	 * @return FederatedInbound
	 */
	private function inbound(?string $copyId): FederatedInbound {
		$row = new FederatedInbound();
		$row->setId('inbound-4');
		$row->setRecipientUid('bob');
		$row->setSenderCloudId('alice@origin.example');
		$row->setPartnerId('partner-3');
		$row->setSecretId($copyId);

		return $row;
	}//end inbound()

	/**
	 * Run one record call and return the single event it dispatched.
	 *
	 * @param callable(FederatedShareAuditTrail): void $record The call
	 *
	 * @return AuditEvent
	 */
	private function recorded(callable $record): AuditEvent {
		$captured = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(static function (AuditEvent $event) use (&$captured): void {
				$captured[] = $event;
			});

		$record(new FederatedShareAuditTrail($dispatcher));

		return $captured[0];
	}//end recorded()

	public function testOutboundByAUserPointsAtTheSourceSecret(): void {
		$event = $this->recorded(fn (FederatedShareAuditTrail $trail) => $trail->recordOutbound(
			AuditEventTypes::FEDERATED_SHARE_SENT,
			$this->outbound(),
			'alice',
		));

		$this->assertSame(AuditEventTypes::FEDERATED_SHARE_SENT, $event->getEventType());
		$this->assertSame(AuditEvent::ACTOR_USER, $event->getActorType());
		$this->assertSame('alice', $event->getActorId());
		$this->assertSame('secret', $event->getObjectType());
		$this->assertSame('secret-9', $event->getObjectId());
		$this->assertSame(
			[
				'federatedShareId' => 'share-1',
				'recipientCloudId' => 'bob@partner.example',
				'partnerId' => 'partner-3',
			],
			$event->getMetadata()
		);
	}//end testOutboundByAUserPointsAtTheSourceSecret()

	public function testOutboundWithoutAnActorIsASystemEvent(): void {
		$event = $this->recorded(fn (FederatedShareAuditTrail $trail) => $trail->recordOutbound(
			AuditEventTypes::FEDERATED_SHARE_FAILED,
			$this->outbound(),
			null,
		));

		$this->assertSame(AuditEvent::ACTOR_SYSTEM, $event->getActorType());
		$this->assertNull($event->getActorId());
		$this->assertSame('secret-9', $event->getObjectId());
	}//end testOutboundWithoutAnActorIsASystemEvent()

	public function testOutboundKeepsOnlyTheAllowedExtraKeys(): void {
		$event = $this->recorded(fn (FederatedShareAuditTrail $trail) => $trail->recordOutbound(
			AuditEventTypes::FEDERATED_SHARE_SUSPENDED,
			$this->outbound(),
			null,
			[
				'reason' => 'certificate_expired',
				'notification' => 'update',
				'kept' => true,
				'was' => 'active',
				'key' => 'leaked-key',
				'password' => 'leaked-password',
			],
		));

		$metadata = $event->getMetadata();
		$keys = array_keys($metadata);
		sort($keys);
		$this->assertSame(
			['federatedShareId', 'kept', 'notification', 'partnerId', 'reason', 'recipientCloudId', 'was'],
			$keys
		);
		$this->assertSame('certificate_expired', $metadata['reason']);
		$this->assertSame('active', $metadata['was']);
		$this->assertTrue($metadata['kept']);
		$encoded = json_encode($metadata);
		$this->assertStringNotContainsString('leaked', $encoded);
		$this->assertStringNotContainsString('ciphertext-key', $encoded);
		$this->assertStringNotContainsString('hash-bytes', $encoded);
	}//end testOutboundKeepsOnlyTheAllowedExtraKeys()

	public function testOutboundExtraCannotOverrideTheRowFields(): void {
		$event = $this->recorded(fn (FederatedShareAuditTrail $trail) => $trail->recordOutbound(
			AuditEventTypes::FEDERATED_SHARE_UPDATED,
			$this->outbound(),
			'alice',
			['partnerId' => 'forged', 'federatedShareId' => 'forged'],
		));

		$this->assertSame('partner-3', $event->getMetadata()['partnerId']);
		$this->assertSame('share-1', $event->getMetadata()['federatedShareId']);
	}//end testOutboundExtraCannotOverrideTheRowFields()

	public function testAcceptedInboundPointsAtTheLocalCopy(): void {
		$event = $this->recorded(fn (FederatedShareAuditTrail $trail) => $trail->recordInbound(
			AuditEventTypes::FEDERATED_SHARE_ACCEPTED,
			$this->inbound('copy-8'),
			'bob',
		));

		$this->assertSame(AuditEventTypes::FEDERATED_SHARE_ACCEPTED, $event->getEventType());
		$this->assertSame(AuditEvent::ACTOR_USER, $event->getActorType());
		$this->assertSame('bob', $event->getActorId());
		$this->assertSame('secret', $event->getObjectType());
		$this->assertSame('copy-8', $event->getObjectId());
		$this->assertSame(
			[
				'inboundShareId' => 'inbound-4',
				'senderCloudId' => 'alice@origin.example',
				'partnerId' => 'partner-3',
				'copyId' => 'copy-8',
			],
			$event->getMetadata()
		);
	}//end testAcceptedInboundPointsAtTheLocalCopy()

	public function testPendingInboundPointsAtTheInboundRowAndHasNoCopy(): void {
		$event = $this->recorded(fn (FederatedShareAuditTrail $trail) => $trail->recordInbound(
			AuditEventTypes::FEDERATED_SHARE_RECEIVED,
			$this->inbound(null),
			null,
		));

		$this->assertSame(AuditEvent::ACTOR_SYSTEM, $event->getActorType());
		$this->assertNull($event->getActorId());
		$this->assertSame('inbound-4', $event->getObjectId());
		$this->assertArrayNotHasKey('copyId', $event->getMetadata());
		$this->assertCount(3, $event->getMetadata());
	}//end testPendingInboundPointsAtTheInboundRowAndHasNoCopy()

	public function testWithoutADispatcherNothingIsRecorded(): void {
		// No dispatcher, no event and no error: the trail is optional wiring.
		$this->expectNotToPerformAssertions();
		$trail = new FederatedShareAuditTrail();

		$trail->recordOutbound(AuditEventTypes::FEDERATED_SHARE_SENT, $this->outbound(), 'alice');
		$trail->recordInbound(AuditEventTypes::FEDERATED_SHARE_RECEIVED, $this->inbound(null), null);
	}//end testWithoutADispatcherNothingIsRecorded()
}//end class
