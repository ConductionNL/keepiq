<?php

/**
 * Unit tests for ShareAuditTrail.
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

use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Service\ShareAuditTrail;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The audit events of the user-to-user share lifecycle: who did what to which object, with identifiers only.
 *
 * @spec openspec/specs/user-sharing/spec.md#requirement-revoke-share
 */
#[CoversClass(ShareAuditTrail::class)]
#[UsesClass(AuditEvent::class)]
#[UsesClass(AuditEventFactory::class)]
#[UsesClass(Secret::class)]
class ShareAuditTrailTest extends TestCase {

	/**
	 * The trail over a dispatcher that hands the one event it gets to a collector.
	 *
	 * @param AuditEvent|null $captured Filled with the dispatched event
	 *
	 * @return ShareAuditTrail
	 */
	private function trail(?AuditEvent &$captured): ShareAuditTrail {
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->expects($this->once())->method('dispatchTyped')->willReturnCallback(
			static function (AuditEvent $event) use (&$captured): void {
				$captured = $event;
			}
		);

		return new ShareAuditTrail(eventDispatcher: $dispatcher);
	}//end trail()

	/**
	 * A bulk share is audited against the source secret, with the recipient in the metadata.
	 *
	 * @return void
	 */
	public function testABulkShareIsAuditedAgainstTheSourceSecret(): void {
		$event = null;
		$this->trail($event)->recordBulkShareGranted('alice', 'secret-1', 'Wifi', 'bob');

		$this->assertSame(AuditEventTypes::SHARE_GRANTED, $event->getEventType());
		$this->assertSame('alice', $event->getActorId());
		$this->assertSame('secret', $event->getObjectType());
		$this->assertSame('secret-1', $event->getObjectId());
		$this->assertSame('Wifi', $event->getObjectName());
		$this->assertSame(['recipientType' => 'user', 'recipientId' => 'bob'], $event->getMetadata());
	}//end testABulkShareIsAuditedAgainstTheSourceSecret()

	/**
	 * A revocation is audited against the share row, named after the source secret.
	 *
	 * @return void
	 */
	public function testARevocationIsAuditedAgainstTheShare(): void {
		$event = null;
		$this->trail($event)->recordShareRevoked('alice', 'share-9', 'Wifi', 'bob');

		$this->assertSame(AuditEventTypes::SHARE_REVOKED, $event->getEventType());
		$this->assertSame('alice', $event->getActorId());
		$this->assertSame('share', $event->getObjectType());
		$this->assertSame('share-9', $event->getObjectId());
		$this->assertSame('Wifi', $event->getObjectName());
		$this->assertSame(['recipientType' => 'user', 'recipientId' => 'bob'], $event->getMetadata());
	}//end testARevocationIsAuditedAgainstTheShare()

	/**
	 * A non-owner write is audited as an update of the source secret, attributed to the writer.
	 *
	 * @return void
	 */
	public function testANonOwnerWriteIsAttributedToTheWriter(): void {
		$source = new Secret();
		$source->setId('secret-1');
		$source->setName('Wifi');
		$event = null;

		$this->trail($event)->recordTeamWriteSync('carol', $source, 'team-write sync');

		$this->assertSame(AuditEventTypes::SECRET_UPDATED, $event->getEventType());
		$this->assertSame('carol', $event->getActorId());
		$this->assertSame('secret-1', $event->getObjectId());
		$this->assertSame('Wifi', $event->getObjectName());
		$this->assertSame(['changedFields' => 'team-write sync'], $event->getMetadata(), 'No skipped holders: the key is left out.');
	}//end testANonOwnerWriteIsAttributedToTheWriter()

	/**
	 * Holders whose copies the sync left out are listed in the metadata.
	 *
	 * @return void
	 */
	public function testSkippedHoldersAreListed(): void {
		$source = new Secret();
		$source->setId('secret-1');
		$source->setName('Wifi');
		$event = null;

		$this->trail($event)->recordTeamWriteSync('carol', $source, 'group-write sync', ['dave', 'erin']);

		$this->assertSame(['changedFields' => 'group-write sync', 'skippedUserIds' => ['dave', 'erin']], $event->getMetadata());
	}//end testSkippedHoldersAreListed()

	/**
	 * Without a dispatcher the trail records nothing and does not fail.
	 *
	 * @return void
	 */
	public function testWithoutADispatcherNothingIsRecordedAndNothingFails(): void {
		$trail = new ShareAuditTrail();
		$trail->recordShareRevoked('alice', 'share-9', 'Wifi', 'bob');

		$this->addToAssertionCount(1);
	}//end testWithoutADispatcherNothingIsRecordedAndNothingFails()
}//end class
