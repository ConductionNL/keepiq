<?php

/**
 * Keepiq HandoverLog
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

use DateTimeInterface;
use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\Contracts\AuditServiceInterface;
use Throwable;

/**
 * The item log, built from the audit entries of an item and its handover
 * plus one line for the vault version it was sealed from. Staff and client
 * read the same lines in the same words. Each line also says whether staff,
 * the client or the system acted, so the commonground.nu portal can show a
 * staff actor as "het platformteam". No value, vault name or folder.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-and-client-read-the-same-item-log-req-hst-005
 */
class HandoverLog {
	public const KIND_STAFF = 'staff';
	public const KIND_CLIENT = 'client';
	public const KIND_SYSTEM = 'system';

	/**
	 * Event type => Dutch line template; `{name}` is the actor, `{recipients}`,
	 * `{reason}` and `{reference}` come from the entry.
	 *
	 * @var array<string, string>
	 */
	public const LINES = [
		AuditEventTypes::HANDOVER_CREATED => 'Klaargezet door {name} voor {recipients}',
		AuditEventTypes::HANDOVER_ITEM_REVEALED => 'Getoond door {name}, één keer',
		AuditEventTypes::HANDOVER_ITEM_CONFIRMED => 'Ontvangst bevestigd door {name}',
		AuditEventTypes::HANDOVER_ITEM_REVOKED => 'Ingetrokken door {name}: {reason}',
		AuditEventTypes::HANDOVER_ITEM_EXPIRED => 'Verlopen, niet bekeken',
		AuditEventTypes::HANDOVER_ITEM_REMINDED => 'Herinnering gestuurd door {name}',
		AuditEventTypes::HANDOVER_ITEM_RESENT => 'Opnieuw verstuurd door {name}',
		AuditEventTypes::HANDOVER_ITEM_REPLACED => 'Vervangen na rotatieverzoek {reference}',
		AuditEventTypes::ROTATION_REQUEST_CREATED => 'Rotatieverzoek {reference} van {name}, reden {reason}',
		AuditEventTypes::ROTATION_REQUEST_ADDED => 'Aanvulling op rotatieverzoek {reference} van {name}',
		AuditEventTypes::ROTATION_REQUEST_DECLINED => 'Rotatieverzoek {reference} afgewezen: {reason}',
		AuditEventTypes::ROTATION_REQUEST_HANDED_OVER => 'Nieuw geheim klaargezet voor rotatieverzoek {reference}',
		AuditEventTypes::ROTATION_REQUEST_CLOSED => 'Rotatieverzoek {reference} afgerond',
	];

	/**
	 * Rotation reasons in the client's words.
	 *
	 * @var array<string, string>
	 */
	public const REASONS = [
		'suspected_misuse' => 'vermoeden van misbruik',
		'person_left' => 'medewerker vertrokken',
		'lost' => 'kwijt',
		'periodic' => 'periodieke vervanging',
		'viewed_too_late' => 'te laat bekeken of verlopen',
		'other' => 'anders',
	];

	private const KEY_UNAVAILABLE_LINE = 'Verlopen, de sleutel kon niet meer worden geopend';
	private const VAULT_LINE = 'Sleutel aangemaakt in de kluis';

	/**
	 * Constructor.
	 *
	 * @param AuditServiceInterface $audit   The audit trail
	 * @param SecretMapper          $secrets The secret mapper
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private AuditServiceInterface $audit,
		private SecretMapper $secrets,
	) {
	}//end __construct()

	/**
	 * The log lines of an item, newest first.
	 *
	 * @param HandoverItem $item     The item
	 * @param Handover     $handover Its handover
	 *
	 * @return array<int, array{event: string, at: string|null, actorKind: string, actorName: string, text: string}>
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-the-item-log-is-built-from-the-audit-without-values-or-vault-structure-req-hst-005b
	 */
	public function lines(HandoverItem $item, Handover $handover): array {
		$lines = array_merge(
			$this->auditLines(entries: $this->audit->listForObject('handover', $handover->getId(), 50)),
			$this->auditLines(
				entries: array_filter(
					$this->audit->listForObject('secret', $item->getSecretId(), 500),
					static fn (AuditEntry $entry): bool => ($entry->getMetadataArray()['itemId'] ?? null) === $item->getId()
				)
			)
		);

		$vault = $this->vaultLine(item: $item);
		if ($vault !== null) {
			$lines[] = $vault;
		}

		usort($lines, static fn (array $a, array $b): int => strcmp((string)$b['at'], (string)$a['at']));
		return $lines;
	}//end lines()

	/**
	 * The log lines of some audit entries, leaving out those the log does not show.
	 *
	 * @param iterable<AuditEntry> $entries The entries
	 *
	 * @return array<int, array<string, mixed>> The lines
	 */
	private function auditLines(iterable $entries): array {
		$lines = [];
		foreach ($entries as $entry) {
			$line = $this->line(entry: $entry);
			if ($line !== null) {
				$lines[] = $line;
			}
		}

		return $lines;
	}//end auditLines()

	/**
	 * One audit entry as a log line, or null for entries the log leaves out.
	 *
	 * @param AuditEntry $entry The entry
	 *
	 * @return array<string, mixed>|null
	 */
	private function line(AuditEntry $entry): ?array {
		$meta     = $entry->getMetadataArray() + ['actorName' => '', 'reason' => '', 'recipientNames' => [], 'reference' => ''];
		$template = $this->template(eventType: $entry->getEventType(), meta: $meta);
		if ($template === null) {
			return null;
		}

		return [
			'event' => $entry->getEventType(),
			'at' => $entry->getOccurredAt()?->format(DateTimeInterface::ATOM),
			'actorKind' => $this->kind(actorType: (string)$entry->getActorType()),
			'actorName' => (string)$meta['actorName'],
			'text' => strtr($template, $this->placeholders(meta: $meta)),
		];
	}//end line()

	/**
	 * The line template of an event, or null for events the log leaves out. An
	 * expiry because the key could no longer be opened has its own line.
	 *
	 * @param string               $eventType The audit event type
	 * @param array<string, mixed> $meta      The entry's metadata
	 *
	 * @return string|null
	 */
	private function template(string $eventType, array $meta): ?string {
		$template = (self::LINES[$eventType] ?? null);
		if ($template !== null && $eventType === AuditEventTypes::HANDOVER_ITEM_EXPIRED && $meta['reason'] === HandoverExpiry::REASON_KEY_UNAVAILABLE) {
			return self::KEY_UNAVAILABLE_LINE;
		}

		return $template;
	}//end template()

	/**
	 * The values a line template's placeholders stand for: the actor, the
	 * recipients joined with "en", the reason in words and the reference.
	 *
	 * @param array<string, mixed> $meta The entry's metadata, with every key present
	 *
	 * @return array<string, string>
	 */
	private function placeholders(array $meta): array {
		$reason = (string)$meta['reason'];

		return [
			'{name}' => (string)$meta['actorName'],
			'{recipients}' => implode(' en ', array_map('strval', (array)$meta['recipientNames'])),
			'{reason}' => (self::REASONS[$reason] ?? $reason),
			'{reference}' => (string)$meta['reference'],
		];
	}//end placeholders()

	/**
	 * The actor kind of an audit actor type.
	 *
	 * @param string $actorType The audit actor type
	 *
	 * @return string
	 */
	private function kind(string $actorType): string {
		if ($actorType === AuditEvent::ACTOR_PORTAL_SUBJECT) {
			return self::KIND_CLIENT;
		}

		if ($actorType === AuditEvent::ACTOR_USER) {
			return self::KIND_STAFF;
		}

		return self::KIND_SYSTEM;
	}//end kind()

	/**
	 * The line for the vault version the item was sealed from.
	 *
	 * @param HandoverItem $item The item
	 *
	 * @return array<string, mixed>|null
	 */
	private function vaultLine(HandoverItem $item): ?array {
		try {
			$secret = $this->secrets->findById($item->getSecretId());
		} catch (Throwable) {
			// A deleted secret leaves the line out; the rest of the log stands.
			return null;
		}

		$keyAt = ($secret->getKeyUpdatedAt() ?? $secret->getCreatedAt());
		return [
			'event' => 'vault.version',
			'at' => $keyAt?->format(DateTimeInterface::ATOM),
			'actorKind' => self::KIND_STAFF,
			'actorName' => '',
			'text' => self::VAULT_LINE,
		];
	}//end vaultLine()
}//end class
