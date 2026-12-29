<?php

/**
 * Keepiq PortalHandoverService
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

use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Exception\HandoverException;
use OCA\Keepiq\Portal\PortalSubject;

/**
 * The client's writes through the portal: reveal once, confirm receipt, and
 * the record of a throttled reveal.
 *
 * A reveal opens the sealed fields and then claims the item with one
 * conditional statement that sets it to shown, records who and when, and
 * nulls the ciphertext, nonce and wrapped key. Only the request whose claim
 * changed the row gets the fields; a parallel reveal gets 404.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-recipient-reveals-an-item-once-in-the-portal-without-a-vault-req-pho-004
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Reveal and confirm must claim, open, audit, notify and close in one place so the one-
 *   reveal rule cannot be split across classes.
 */
class PortalHandoverService {
	/**
	 * Seconds the portal shows a revealed value.
	 */
	public const HIDE_AFTER_SECONDS = 60;

	/**
	 * Throttled reveal attempts on one item before its creator is alerted.
	 */
	public const THROTTLE_ALERT_AT = 3;

	/**
	 * Constructor.
	 *
	 * @param PortalItemScope        $scope    Finds items within a subject's scope
	 * @param HandoverItemMapper     $items    The item mapper
	 * @param HandoverSealer         $sealer   Opens sealed items
	 * @param HandoverExpiry         $expiry   Ends expired items
	 * @param HandoverAudit          $audit    The audit writer
	 * @param HandoverNotices        $notices  The notices
	 * @param RotationRequestService $rotation Closes a request on a confirmed follow-up
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private PortalItemScope $scope,
		private HandoverItemMapper $items,
		private HandoverSealer $sealer,
		private HandoverExpiry $expiry,
		private HandoverAudit $audit,
		private HandoverNotices $notices,
		private RotationRequestService $rotation,
	) {
	}//end __construct()

	/**
	 * Reveal an item's fields once.
	 *
	 * @param PortalSubject $subject The verified subject
	 * @param string        $itemId  The item
	 *
	 * @return array<string, mixed> The fields, shownAt and hideAfterSeconds, and the note and trail when they have content
	 *
	 * @throws HandoverException 404 on any failure
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-a-recipient-reveals-an-item-once-in-the-portal-without-a-vault-req-pho-004
	 */
	public function reveal(PortalSubject $subject, string $itemId): array {
		$now = new DateTime();
		[$item, $handover] = $this->scope->find(subject: $subject, itemId: $itemId);
		if ($item->getStatus() !== HandoverStatus::SENT) {
			throw new HandoverException(message: 'Not found', check: 'status');
		}

		if ($item->getExpiresAt() !== null && $item->getExpiresAt() <= $now) {
			$this->expiry->expire(item: $item, handover: $handover, reason: HandoverExpiry::REASON_UNSEEN, now: $now);
			throw new HandoverException(message: 'Not found', check: 'expired');
		}

		$actor  = ['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => $subject->subjectRef, 'name' => $subject->name];
		$fields = $this->open(item: $item, handover: $handover, actor: $actor, now: $now);

		$this->updateOnce(item: $item, change: ['from' => HandoverStatus::SENT, 'set' => $this->shownFields(subject: $subject, now: $now)]);
		$handed = new HandedItem(item: $item, handover: $handover);
		$this->audit->item(eventType: AuditEventTypes::HANDOVER_ITEM_REVEALED, handed: $handed, actor: $actor);
		$this->noticeStaff(handed: $handed, notice: ['subject' => 'handover_shown', 'contact' => $subject->name, 'at' => $now]);

		return self::revealAnswer(fields: $fields, handed: $handed) + ['shownAt' => $now->format(DATE_ATOM)];
	}//end reveal()

	/**
	 * The revealed values with what the portal shows around them: how long they stay on screen,
	 * the sender's note and the breadcrumb.
	 *
	 * The note is the handover's own note, signed with its creator's name, and is left out when the
	 * handover has none. The trail names the environment and the item, the last being the page the
	 * client is on, and leaves out an empty label. Both are plain text; neither holds a secret.
	 *
	 * @param array<int, array{label: string, value: string}> $fields The opened fields
	 * @param HandedItem                                      $handed The item and its handover
	 *
	 * @return array<string, mixed> `fields` and `hideAfterSeconds`, plus `note` and `trail` when they have content
	 *
	 * @spec openspec/changes/reveal-note-trail/specs/portal-handover/spec.md#requirement-a-reveal-answer-carries-the-senders-note-and-the-trail
	 */
	private static function revealAnswer(array $fields, HandedItem $handed): array {
		$answer = ['fields' => $fields, 'hideAfterSeconds' => self::HIDE_AFTER_SECONDS];
		$note   = trim($handed->handover->getNote());
		if ($note !== '') {
			$answer['note'] = ['author' => trim($handed->handover->getCreatedByName()), 'text' => $note];
		}

		$labels = [trim($handed->handover->getEnvironmentLabel()), trim($handed->item->getLabel())];
		$trail  = array_values(array_filter($labels, static fn (string $label): bool => $label !== ''));
		if ($trail !== []) {
			$answer['trail'] = $trail;
		}

		return $answer;
	}//end revealAnswer()

	/**
	 * The columns a reveal sets: shown, the sealed material wiped, and who revealed it when.
	 *
	 * @param PortalSubject $subject The revealing subject
	 * @param DateTime      $now     The current time
	 *
	 * @return array<string, mixed> Column => value
	 */
	private function shownFields(PortalSubject $subject, DateTime $now): array {
		return [
			'status' => HandoverStatus::SHOWN,
			'ciphertext' => null,
			'wrapped_key' => null,
			'nonce' => null,
			'revealed_by' => $subject->subjectRef,
			'revealed_by_name' => $subject->name,
			'revealed_at' => $now,
		];
	}//end shownFields()

	/**
	 * Move an item from one status to the next, once: a concurrent change wins and this call reads as not found.
	 *
	 * @param HandoverItem         $item   The item
	 * @param array<string, mixed> $change ['from' => the status it must still have, 'set' => column => value]
	 *
	 * @return void
	 *
	 * @throws HandoverException 404 when the item left the status first
	 */
	private function updateOnce(HandoverItem $item, array $change): void {
		$changed = $this->items->updateWhereStatus(id: $item->getId(), from: [$change['from']], set: $change['set']);
		if ($changed !== 1) {
			throw new HandoverException(message: 'Not found', check: 'race');
		}
	}//end updateOnce()

	/**
	 * Tell the staff member who created the handover what the contact did with an item.
	 *
	 * @param HandedItem           $handed The item with its handover
	 * @param array<string, mixed> $notice ['subject' => notice subject, 'contact' => contact name, 'at' => DateTime]
	 *
	 * @return void
	 */
	private function noticeStaff(HandedItem $handed, array $notice): void {
		$this->notices->staff(
			uid: $handed->handover->getCreatedBy(),
			subject: $notice['subject'],
			params: [
				'label' => $handed->item->getLabel(),
				'client' => $handed->handover->getClientOrganisationName(),
				'contact' => $notice['contact'],
				'at' => $notice['at']->format(DATE_ATOM)
			],
			object: new NoticeObject(id: $handed->item->getId())
		);
	}//end noticeStaff()

	/**
	 * Confirm receipt: only the recipient who revealed it, statement ticked,
	 * and only when the handover asked for confirmation.
	 *
	 * @param PortalSubject $subject   The verified subject
	 * @param string        $itemId    The item
	 * @param mixed         $statement The ticked statement (must be true)
	 *
	 * @return array<string, mixed>
	 *
	 * @throws HandoverException 404 on any refusal, 422 without the statement
	 *
	 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-the-contact-who-revealed-an-item-confirms-its-receipt-req-hst-002
	 */
	public function confirm(PortalSubject $subject, string $itemId, mixed $statement): array {
		[$item, $handover] = $this->scope->find(subject: $subject, itemId: $itemId);
		$handed = new HandedItem(item: $item, handover: $handover);
		$this->assertConfirmable(handed: $handed, subject: $subject);

		if ($statement !== true) {
			throw new HandoverException(message: 'Tick the statement first', status: 422, check: 'statement');
		}

		$now = new DateTime();
		$this->updateOnce(
			item: $item,
			change: [
				'from' => HandoverStatus::SHOWN,
				'set' => [
					'status' => HandoverStatus::CONFIRMED,
					'confirmed_by' => $subject->subjectRef,
					'confirmed_by_name' => $subject->name,
					'confirmed_at' => $now
				],
			]
		);
		$this->announceConfirmed(handed: $handed, receipt: ['subject' => $subject, 'at' => $now]);

		return [
			'itemId' => $item->getId(),
			'status' => HandoverStatus::CONFIRMED,
			'confirmedByName' => $subject->name,
			'confirmedAt' => $now->format(DATE_ATOM)
		];
	}//end confirm()

	/**
	 * Refuse a confirmation unless this subject revealed the item and the handover asked for one.
	 *
	 * @param HandedItem $handed The item and its handover
	 * @param PortalSubject $subject The verified subject
	 *
	 * @return void
	 *
	 * @throws HandoverException 404 on any refusal
	 */
	private function assertConfirmable(HandedItem $handed, PortalSubject $subject): void {
		if ($handed->item->getStatus() !== HandoverStatus::SHOWN
			|| $handed->item->getRevealedBy() !== $subject->subjectRef
			|| $handed->handover->getConfirmationRequired() !== true
		) {
			throw new HandoverException(message: 'Not found', check: 'confirm');
		}
	}//end assertConfirmable()

	/**
	 * Audit a confirmation, tell the staff and the portal, and close a rotation follow-up.
	 *
	 * @param HandedItem $handed The confirmed item and its handover
	 * @param array{subject: PortalSubject, at: DateTime} $receipt Who confirmed, and when
	 *
	 * @return void
	 */
	private function announceConfirmed(HandedItem $handed, array $receipt): void {
		$subject = $receipt['subject'];
		$this->audit->item(
			eventType: AuditEventTypes::HANDOVER_ITEM_CONFIRMED,
			handed: $handed,
			actor: ['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => $subject->subjectRef, 'name' => $subject->name],
			extra: ['statement' => true]
		);
		$this->noticeStaff(handed: $handed, notice: ['subject' => 'handover_confirmed', 'contact' => $subject->name, 'at' => $receipt['at']]);
		$this->notices->portal(kind: PortalHandoverNoticeEvent::KIND_CONFIRMED, handover: $handed->handover, waiting: 0);
		$this->rotation->closeOnFollowUpConfirmed(followUp: $handed->handover, now: $receipt['at']);
	}//end announceConfirmed()

	/**
	 * Audit a reveal refused by the portal gate (trust, role, replay) on an
	 * item of the subject's own client that names the subject. Nothing is
	 * recorded for any other item, so a guess leaves no trace on a foreign one.
	 *
	 * @param string                $itemId  The item the refused request named
	 * @param array<string, string> $context The verified subject and client
	 * @param string                $check   The failed check
	 *
	 * @return void
	 *
	 * @spec openspec/changes/portal-handover/specs/secret-audit-trail/spec.md#requirement-handover-events-are-captured
	 */
	public function recordRefusedReveal(string $itemId, array $context, string $check): void {
		$subjectRef = (string)($context['subjectRef'] ?? '');
		$client     = (string)($context['clientOrganisationId'] ?? '');
		if ($subjectRef === '' || $client === '') {
			return;
		}

		$target = $this->ownTarget(itemId: $itemId, subject: ['subjectRef' => $subjectRef, 'client' => $client]);
		if ($target === null) {
			return;
		}

		[$item, $handover] = $target;
		$name = $this->recipientName(handover: $handover, subjectRef: $subjectRef);

		$this->audit->item(
			eventType: AuditEventTypes::HANDOVER_ITEM_REVEAL_FAILED,
			handed: new HandedItem(item: $item, handover: $handover),
			actor: ['kind' => HandoverAudit::ACTOR_PORTAL, 'id' => $subjectRef, 'name' => $name],
			extra: ['check' => $check]
		);
	}//end recordRefusedReveal()

	/**
	 * The item and handover of the subject's own client that name the subject, or null for any other.
	 *
	 * @param string                                  $itemId  The item the refused request named
	 * @param array{subjectRef: string, client: string} $subject The verified subject and the subject's client organisation
	 *
	 * @return array{0: mixed, 1: mixed}|null The item and its handover
	 */
	private function ownTarget(string $itemId, array $subject): ?array {
		try {
			[$item, $handover] = $this->scope->load(itemId: $itemId);
		} catch (HandoverException) {
			return null;
		}

		$ref = $subject['subjectRef'];
		if ($handover->getClientOrganisationId() !== $subject['client'] || $this->scope->names(handover: $handover, subjectRef: $ref) === false) {
			return null;
		}

		return [$item, $handover];
	}//end ownTarget()

	/**
	 * The display name the handover holds for a recipient, or '' when it holds none.
	 *
	 * @param mixed  $handover   The handover
	 * @param string $subjectRef The recipient's subject
	 *
	 * @return string The name
	 */
	private function recipientName(mixed $handover, string $subjectRef): string {
		$name = '';
		foreach ($handover->getRecipientsList() as $recipient) {
			if (($recipient['subjectRef'] ?? null) === $subjectRef) {
				$name = (string)($recipient['name'] ?? '');
			}
		}

		return $name;
	}//end recipientName()

	/**
	 * Record a throttled reveal on an item and alert its creator at the third.
	 *
	 * @param string $itemId The item the throttled request named
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-every-handover-endpoint-is-rate-limited-req-hhd-005
	 */
	public function recordThrottledReveal(string $itemId): void {
		try {
			[$item, $handover] = $this->scope->load(itemId: $itemId);
		} catch (HandoverException) {
			return;
		}

		$attempts = ($item->getThrottledAttempts() + 1);
		$item->setThrottledAttempts($attempts);
		$this->items->update($item);
		$this->audit->item(
			eventType: AuditEventTypes::HANDOVER_ITEM_REVEAL_THROTTLED,
			handed: new HandedItem(item: $item, handover: $handover),
			actor: ['kind' => HandoverAudit::ACTOR_SYSTEM, 'name' => ''],
			extra: ['attempts' => $attempts]
		);
		if ($attempts === self::THROTTLE_ALERT_AT) {
			$this->notices->staff(
				uid: $handover->getCreatedBy(),
				subject: 'handover_reveal_throttled',
				params: ['label' => $item->getLabel(), 'client' => $handover->getClientOrganisationName()],
				object: new NoticeObject(id: $item->getId())
			);
		}
	}//end recordThrottledReveal()

	/**
	 * Open the sealed fields. An unwrappable key expires the item with reason
	 * key_unavailable; any failure is audited by its check and answered 404.
	 *
	 * @param HandoverItem         $item     The item
	 * @param Handover             $handover Its handover
	 * @param array<string, mixed> $actor    The acting subject
	 * @param DateTime             $now      The current time
	 *
	 * @return array<int, array{label: string, value: string}>
	 *
	 * @throws HandoverException 404
	 */
	private function open(HandoverItem $item, Handover $handover, array $actor, DateTime $now): array {
		try {
			return $this->sealer->open(item: $item, clientOrganisationId: $handover->getClientOrganisationId());
		} catch (HandoverException $failure) {
			$this->audit->item(
				eventType: AuditEventTypes::HANDOVER_ITEM_REVEAL_FAILED,
				handed: new HandedItem(item: $item, handover: $handover),
				actor: $actor,
				extra: ['check' => $failure->getCheck()]
			);
			if ($failure->getCheck() === 'key_unavailable') {
				$this->expiry->expire(item: $item, handover: $handover, reason: HandoverExpiry::REASON_KEY_UNAVAILABLE, now: $now);
			}

			throw new HandoverException(message: 'Not found', check: $failure->getCheck());
		}
	}//end open()
}//end class
