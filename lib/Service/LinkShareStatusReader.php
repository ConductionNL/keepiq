<?php

/**
 * Keepiq LinkShareStatusReader
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 * @author   Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version  GIT: <git_id>
 * @link     https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use DateTime;
use DateTimeInterface;
use OCA\Keepiq\Db\AuditEntry;
use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCP\AppFramework\Db\DoesNotExistException;
use Throwable;

/**
 * What became of each link share of one item: the sender's "Delen" tab.
 *
 * The status chain is derived, never stored (keepiq-share-sender design D2):
 * verstuurd (created), geopend (the link page was read), getoond (the secret
 * was served), bevestigd (the recipient confirmed the decrypt), and the end
 * states verlopen (expiry passed) and ingetrokken (revoked). A share's row is
 * deleted on revoke and burnt after its last view (REQ-KSR-006), so the
 * shares are found through their `link_share.created` audit entries and each
 * one's own trail.
 *
 * @spec openspec/specs/link-sharing/spec.md
 */
class LinkShareStatusReader {
	/**
	 * The step each audit event marks, at its first occurrence.
	 */
	private const FIRST_OF = [
		AuditEventTypes::LINK_SHARE_OPENED   => 'geopend',
		AuditEventTypes::LINK_SHARE_ACCESSED => 'getoond',
		AuditEventTypes::LINK_SHARE_CONFIRMED => 'bevestigd',
		AuditEventTypes::LINK_SHARE_REVOKED  => 'ingetrokken',
	];


	/**
	 * Constructor.
	 *
	 * @param ShareAuthorizationService $shareAuth  Who may share the item; the same check as creating a link share
	 * @param LinkShareMapper           $mapper     The live link share rows
	 * @param AuditEntryMapper          $auditTrail The link shares' audit entries
	 */
	public function __construct(
		private ShareAuthorizationService $shareAuth,
		private LinkShareMapper $mapper,
		private AuditEntryMapper $auditTrail,
	) {
	}//end __construct()

	/**
	 * Every link share of an item with its status chain, newest first.
	 *
	 * @param string $secretId The item
	 * @param string $userId   The caller
	 *
	 * @return array<int, array<string, mixed>> One entry per link share
	 *
	 * @throws DoesNotExistException When the caller may not share the item: the same answer as an unknown item
	 *
	 * @spec openspec/specs/link-sharing/spec.md
	 */
	public function forSecret(string $secretId, string $userId): array {
		try {
			$this->shareAuth->assertMayReshare(secretId: $secretId, userId: $userId);
		} catch (Throwable) {
			// Read-only, use-only and foreign items all answer as unknown: no IDOR probe.
			throw new DoesNotExistException('Secret not found');
		}

		$live = $this->liveRows(secretId: $secretId);

		$statuses = [];
		$seen     = [];
		foreach ($this->createdEntries(secretId: $secretId) as $created) {
			$id = (string)$created->getObjectId();
			$seen[$id] = true;
			$statuses[] = $this->status(id: $id, row: ($live[$id] ?? null), created: $created);
		}

		// A live share created before its audit entry carried the item id.
		foreach ($live as $id => $row) {
			if (isset($seen[$id]) === false) {
				$statuses[] = $this->status(id: $id, row: $row, created: null);
			}
		}

		return $statuses;
	}//end forSecret()

	/**
	 * The item's link share rows by id, without the burnt ones.
	 *
	 * @param string $secretId The item
	 *
	 * @return array<string, LinkShare>
	 *
	 * @spec openspec/specs/link-sharing/spec.md
	 */
	private function liveRows(string $secretId): array {
		$live = [];
		foreach ($this->mapper->findBySecretId($secretId) as $row) {
			// A burnt row only waits for its confirm: its views are used up.
			if ($row->isBurnt() === false) {
				$live[(string)$row->getId()] = $row;
			}
		}

		return $live;
	}//end liveRows()

	/**
	 * The `link_share.created` entries of one secret's link shares, newest first.
	 *
	 * A link share's row is deleted on revoke and after its last view, so this
	 * is how the sender's "Delen" tab still finds it (keepiq-share-sender D2).
	 * The secret id is matched in the entry's JSON metadata.
	 *
	 * @param string $secretId The secret
	 *
	 * @return AuditEntry[]
	 *
	 * @spec openspec/specs/link-sharing/spec.md
	 */
	private function createdEntries(string $secretId): array {
		return $this->auditTrail->findFiltered(
			filters: [
				'eventType'        => AuditEventTypes::LINK_SHARE_CREATED,
				'objectType'       => 'link_share',
				'metadataContains' => '"secretId":' . json_encode($secretId),
			],
			limit: 100
		);
	}//end createdEntries()

	/**
	 * One share's status chain.
	 *
	 * @param string          $id      The link share id
	 * @param LinkShare|null  $row     The live row, null once deleted
	 * @param AuditEntry|null $created Its creation entry, null when it has none
	 *
	 * @return array<string, mixed> The share and its steps
	 */
	private function status(string $id, ?LinkShare $row, ?AuditEntry $created): array {
		$steps = [
			'verstuurd'   => $this->iso(date: ($row?->getCreatedAt() ?? $created?->getOccurredAt())),
			'geopend'     => null,
			'getoond'     => null,
			'bevestigd'   => null,
			'ingetrokken' => null,
		];
		[$reached, $log] = $this->auditChain(id: $id);
		$steps = array_merge($steps, $reached);

		$expiresAt = $row?->getExpiresAt();
		if ($expiresAt === null && $created !== null) {
			$expiresAt = $this->expiryFrom(created: $created);
		}

		return [
			'id'                 => $id,
			'live'               => $row !== null,
			'recipientName'      => $row?->getRecipientName(),
			'recipientEmail'     => $row?->getRecipientEmail(),
			'environment'        => $row?->getEnvironment(),
			'passphraseDelivery' => $row?->getPassphraseDelivery(),
			'createdBy'          => ($row?->getCreatedBy() ?? $created?->getActorId()),
			'expiresAt'          => $this->iso(date: $expiresAt),
			'steps'              => $steps,
			'state'              => $this->state(row: $row, steps: $steps, expiresAt: $expiresAt),
			'log'                => $log,
		];
	}//end status()

	/**
	 * A share's audit entries as its log panel, and the earliest moment of each step they mark.
	 *
	 * @param string $id The link share id
	 *
	 * @return array{0: array<string, string|null>, 1: array<int, array<string, mixed>>} The steps reached and the log
	 */
	private function auditChain(string $id): array {
		$reached = [];
		$log     = [];
		// Newest first, so the last write per step is its earliest moment.
		foreach ($this->auditTrail->findByObject(objectType: 'link_share', objectId: $id, limit: 100) as $entry) {
			$log[] = $this->logLine(entry: $entry);
			$step  = (self::FIRST_OF[(string)$entry->getEventType()] ?? null);
			if ($step !== null) {
				$reached[$step] = $this->iso(date: $entry->getOccurredAt());
			}
		}

		return [$reached, $log];
	}//end auditChain()

	/**
	 * One line of the share's log panel: what happened, who, when; never metadata.
	 *
	 * @param AuditEntry $entry The audit entry
	 *
	 * @return array{type: string, actor: string|null, at: string|null}
	 */
	private function logLine(AuditEntry $entry): array {
		$actor = null;
		if ((string)$entry->getActorType() === AuditEvent::ACTOR_USER) {
			$actor = $entry->getActorId();
		}

		return [
			'type'  => (string)$entry->getEventType(),
			'actor' => $actor,
			'at'    => $this->iso(date: $entry->getOccurredAt()),
		];
	}//end logLine()

	/**
	 * The share's state: `ingetrokken` and `verlopen` end it, `afgerond` is a
	 * share whose views are used up, `open` is still waiting on the recipient.
	 *
	 * @param LinkShare|null          $row       The live row
	 * @param array<string, mixed>    $steps     The steps reached
	 * @param DateTimeInterface|null  $expiresAt The expiry
	 *
	 * @return string The state
	 */
	private function state(LinkShare|null $row, array $steps, DateTimeInterface|null $expiresAt): string {
		if ($steps['ingetrokken'] !== null) {
			return 'ingetrokken';
		}

		if ($row !== null) {
			return $this->openState(expiresAt: $expiresAt);
		}

		if ($steps['getoond'] !== null) {
			return 'afgerond';
		}

		// Deleted without a view or a revoke: expired, or removed after failed attempts.
		return 'verlopen';
	}//end state()

	/**
	 * The state of a link whose row still exists: open until its expiry time.
	 *
	 * @param DateTimeInterface|null $expiresAt When the link expires, if it does.
	 *
	 * @return string 'verlopen' or 'open'
	 */
	private function openState(?DateTimeInterface $expiresAt): string {
		if ($expiresAt !== null && $expiresAt <= new DateTime()) {
			return 'verlopen';
		}

		return 'open';
	}//end openState()

	/**
	 * The expiry a creation entry recorded.
	 *
	 * @param AuditEntry $created The creation entry
	 *
	 * @return DateTimeInterface|null The expiry, null when none was set
	 */
	private function expiryFrom(AuditEntry $created): DateTimeInterface|null {
		$value = $this->recordedExpiry(created: $created);
		if ($value === null) {
			return null;
		}

		try {
			return new DateTime($value);
		} catch (Throwable) {
			return null;
		}
	}//end expiryFrom()

	/**
	 * The expiry text a creation entry carries in its metadata, if any.
	 *
	 * @param AuditEntry $created The creation entry
	 *
	 * @return string|null The text, null when absent, blank or not a string
	 */
	private function recordedExpiry(AuditEntry $created): string|null {
		$metadata = json_decode((string)$created->getMetadata(), true);
		if (is_array($metadata) === false) {
			return null;
		}

		$value = ($metadata['expiresAt'] ?? null);
		if (is_string($value) === false || $value === '') {
			return null;
		}

		return $value;
	}//end recordedExpiry()

	/**
	 * A date as ISO-8601, or null.
	 *
	 * @param DateTimeInterface|null $date The date
	 *
	 * @return string|null The ISO string
	 */
	private function iso(?DateTimeInterface $date): ?string {
		return $date?->format(DateTimeInterface::ATOM);
	}//end iso()
}//end class
