<?php

/**
 * Tests for the reference cache listener and the reference cache.
 *
 * @category Tests
 * @package  OCA\Keepiq\Tests\Unit\Reference
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2027 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Reference;

use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Listener\ReferenceCacheListener;
use OCA\Keepiq\Reference\KeepiqLink;
use OCA\Keepiq\Reference\KeepiqReferenceCache;
use OCP\Collaboration\Reference\IReferenceManager;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReferenceCacheListener::class)]
#[CoversClass(KeepiqReferenceCache::class)]
#[UsesClass(KeepiqLink::class)]
#[UsesClass(AuditEvent::class)]
final class ReferenceCacheListenerTest extends TestCase {

	/**
	 * Run one event through the listener and return the prefixes it invalidated.
	 *
	 * @param Event $event The event
	 *
	 * @return list<string>
	 */
	private function invalidatedBy(Event $event): array {
		$prefixes = [];
		$manager = $this->createStub(IReferenceManager::class);
		$manager->method('invalidateCache')->willReturnCallback(static function (string $prefix) use (&$prefixes): void {
			$prefixes[] = $prefix;
		});
		(new ReferenceCacheListener(new KeepiqReferenceCache($manager)))->handle($event);
		return $prefixes;
	}

	private static function audit(string $type, string $objectType, ?string $id): AuditEvent {
		return new AuditEvent('user', 'alice', $type, $objectType, $id);
	}

	public function testWritesDropTheItemsCards(): void {
		self::assertSame(['secret/s-1'], $this->invalidatedBy(self::audit(AuditEventTypes::SECRET_UPDATED, 'secret', 's-1')));
		self::assertSame(['secret/s-1'], $this->invalidatedBy(self::audit(AuditEventTypes::SECRET_DELETED, 'secret', 's-1')));
		self::assertSame(['folder/f-1'], $this->invalidatedBy(self::audit(AuditEventTypes::FOLDER_DELETED_CASCADE, 'folder', 'f-1')));
		self::assertSame(['application/a-1'], $this->invalidatedBy(self::audit(AuditEventTypes::APPLICATION_DELETED, 'application', 'a-1')));
	}

	public function testReadsOtherObjectsAndOtherEventsChangeNothing(): void {
		self::assertSame([], $this->invalidatedBy(self::audit(AuditEventTypes::SECRET_READ, 'secret', 's-1')));
		self::assertSame([], $this->invalidatedBy(self::audit(AuditEventTypes::SECRET_USED, 'secret', 's-1')));
		self::assertSame([], $this->invalidatedBy(self::audit(AuditEventTypes::SECRET_UPDATED, 'share', 'x-1')));
		self::assertSame([], $this->invalidatedBy(self::audit(AuditEventTypes::SECRET_UPDATED, 'secret', null)));
		self::assertSame([], $this->invalidatedBy(new Event()));
	}
}
