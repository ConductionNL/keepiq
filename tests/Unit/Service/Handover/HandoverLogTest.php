<?php

/**
 * Unit tests for HandoverLog.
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use DateTime;
use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\Contracts\AuditServiceInterface;
use OCA\Keepiq\Service\Handover\HandoverExpiry;
use OCA\Keepiq\Service\Handover\HandoverLog;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

/**
 * The per-item history shown to staff and clients.
 */
class HandoverLogTest extends TestCase {
	/**
	 * Build an audit entry.
	 *
	 * @param string               $type  The event type
	 * @param string               $actor The actor type
	 * @param string               $at    The time
	 * @param array<string, mixed> $meta  The metadata
	 *
	 * @return AuditEntry
	 */
	private function entry(string $type, string $actor, string $at, array $meta): AuditEntry {
		$entry = new AuditEntry();
		$entry->setEventType($type);
		$entry->setActorType($actor);
		$entry->setOccurredAt(new DateTime($at));
		$entry->setMetadata(json_encode($meta));
		return $entry;
	}//end entry()

	/**
	 * Build the item and handover under test.
	 *
	 * @return array{0: HandoverItem, 1: Handover}
	 */
	private function target(): array {
		$item = new HandoverItem();
		$item->setId('i-1');
		$item->setSecretId('s-1');
		$handover = new Handover();
		$handover->setId('h-1');
		return [$item, $handover];
	}//end target()

	/**
	 * Lines are rendered per actor kind, filtered to the item, and sorted newest first.
	 *
	 * @return void
	 */
	public function testLinesRenderFilterAndSort(): void {
		[$item, $handover] = $this->target();
		$audit = $this->createMock(AuditServiceInterface::class);
		$audit->method('listForObject')->willReturnCallback(
			function (string $type) : array {
				if ($type === 'handover') {
					return [
						$this->entry(AuditEventTypes::HANDOVER_CREATED, AuditEvent::ACTOR_USER, '2026-12-01 10:00:00', ['actorName' => 'Alice', 'recipientNames' => ['Anna', 'Bram']]),
						$this->entry('something.unknown', AuditEvent::ACTOR_USER, '2026-12-01 10:30:00', []),
					];
				}

				return [
					$this->entry(AuditEventTypes::HANDOVER_ITEM_REVEALED, AuditEvent::ACTOR_PORTAL_SUBJECT, '2026-12-02 09:00:00', ['itemId' => 'i-1', 'actorName' => 'Anna']),
					$this->entry(AuditEventTypes::HANDOVER_ITEM_REVEALED, AuditEvent::ACTOR_PORTAL_SUBJECT, '2026-12-02 09:30:00', ['itemId' => 'other', 'actorName' => 'Zed']),
					$this->entry(AuditEventTypes::HANDOVER_ITEM_REVOKED, 'system', '2026-12-03 09:00:00', ['itemId' => 'i-1', 'actorName' => 'Alice', 'reason' => 'lost']),
				];
			}
		);
		$secret = new Secret();
		$secret->setCreatedAt(new DateTime('2026-11-01 08:00:00'));
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->method('findById')->willReturn($secret);

		$lines = (new HandoverLog($audit, $secrets))->lines($item, $handover);

		$this->assertSame(['Ingetrokken door Alice: kwijt', 'Getoond door Anna, één keer', 'Klaargezet door Alice voor Anna en Bram', 'Sleutel aangemaakt in de kluis'], array_column($lines, 'text'));
		$this->assertSame([HandoverLog::KIND_SYSTEM, HandoverLog::KIND_CLIENT, HandoverLog::KIND_STAFF, HandoverLog::KIND_STAFF], array_column($lines, 'actorKind'));
	}//end testLinesRenderFilterAndSort()

	/**
	 * An unreadable key shows its own line, and a deleted secret drops the vault line.
	 *
	 * @return void
	 */
	public function testKeyUnavailableLineAndDeletedSecret(): void {
		[$item, $handover] = $this->target();
		$audit = $this->createMock(AuditServiceInterface::class);
		$audit->method('listForObject')->willReturnCallback(
			fn (string $type): array => $type === 'handover' ? [
				$this->entry(AuditEventTypes::HANDOVER_ITEM_EXPIRED, 'system', '2026-12-01 10:00:00', ['reason' => HandoverExpiry::REASON_KEY_UNAVAILABLE]),
			] : []
		);
		$secrets = $this->createMock(SecretMapper::class);
		$secrets->method('findById')->willThrowException(new DoesNotExistException('gone'));

		$lines = (new HandoverLog($audit, $secrets))->lines($item, $handover);

		$this->assertCount(1, $lines);
		$this->assertSame('Verlopen, de sleutel kon niet meer worden geopend', $lines[0]['text']);
	}//end testKeyUnavailableLineAndDeletedSecret()
}//end class
