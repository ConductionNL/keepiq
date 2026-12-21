<?php

/**
 * Keepiq HandoverService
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

use DateInterval;
use DateTime;
use OCA\Keepiq\Db\Handover;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Handover\PortalHandoverNoticeEvent;
use OCA\Keepiq\Exception\HandoverException;
use OCP\IUser;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;

/**
 * Staff actions on handovers: create (with resend and rotation follow-up),
 * revoke before the reveal, and remind at most once a day per item.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Create, revoke and remind orchestrate the check, the writer, the scope, the audit, the
 *   notices, the rotation approval, expiry and the limiter.
 */
class HandoverService {
	/**
	 * Items a staff member may hand over per hour (handover-hardening D3).
	 */
	public const CREATE_LIMIT = 60;

	/**
	 * Constructor.
	 *
	 * @param HandoverCheck            $check    Checks a draft against the owning apps
	 * @param HandoverWriter           $writer   Stores a handover
	 * @param PortalItemScope          $scope    Loads items
	 * @param HandoverAudit            $audit    The audit writer
	 * @param HandoverNotices          $notices  The notices
	 * @param RotationApprovalService  $approval Links a rotation follow-up
	 * @param HandoverExpiry           $expiry   Ends expired items at access
	 * @param ILimiter                 $limiter  Rate limits
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverCheck $check,
		private HandoverWriter $writer,
		private PortalItemScope $scope,
		private HandoverAudit $audit,
		private HandoverNotices $notices,
		private RotationApprovalService $approval,
		private HandoverExpiry $expiry,
		private ILimiter $limiter,
	) {
	}//end __construct()

	/**
	 * Create a handover from a checked draft.
	 *
	 * @param HandoverDraft $draft The draft
	 * @param IUser         $staff The staff member
	 *
	 * @return array{handover: Handover, items: array<int, HandoverItem>}
	 *
	 * @throws HandoverException See HandoverCheck, HandoverWriter; 429 over the hourly limit
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
	 */
	public function create(HandoverDraft $draft, IUser $staff): array {
		$uid     = $staff->getUID();
		$checked = $this->check->check(draft: $draft, uid: $uid);
		$request = null;
		if ($draft->rotationRequestId !== null) {
			$request = $this->approval->assertFollowUpAllowed(
				requestId: $draft->rotationRequestId,
				secretIds: array_column($draft->items, 'secretId')
			);
		}

		$this->limit(staff: $staff, count: count($draft->items));
		[$handover, $items] = $this->writer->write(
			draft: $draft,
			checked: $checked,
			staff: ['uid' => $uid, 'name' => $staff->getDisplayName()],
			now: new DateTime()
		);

		$this->audit->created(handover: $handover, items: $items);
		$this->noteResend(draft: $draft, handover: $handover, staff: $staff);
		if ($request !== null) {
			$this->approval->recordFollowUp(request: $request, handover: $handover, uid: $uid);
		}

		$this->notices->portal(kind: PortalHandoverNoticeEvent::KIND_WAITING, handover: $handover, waiting: count($items));

		return ['handover' => $handover, 'items' => $items];
	}//end create()

	/**
	 * Revoke an item while it is sent; the sealed material goes in the same statement.
	 *
	 * @param string $itemId The item
	 * @param string $reason Why
	 * @param IUser  $staff  The staff member
	 *
	 * @return HandoverItem
	 *
	 * @throws HandoverException 409 once the item was shown, expired or revoked: only rotation helps now
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-revoke-before-the-reveal-and-only-then-req-pho-007
	 */
	public function revoke(string $itemId, string $reason, IUser $staff): HandoverItem {
		$now = new DateTime();
		$this->expiry->expireDue(now: $now);
		[$item, $handover] = $this->scope->load(itemId: $itemId);
		$reason  = mb_substr(trim($reason), 0, 500);
		$changed = $this->writerUpdate(item: $item, set: $this->revokedFields(staff: $staff, now: $now, reason: $reason));
		if ($changed === false) {
			throw new HandoverException(
				message: 'Revoking is possible until the item is shown. Only rotation helps now.',
				status: 409,
				check: 'revoke'
			);
		}

		$item->setStatus(HandoverStatus::REVOKED);
		$item->setRevokedAt($now);
		$item->setRevokeReason($reason);
		$this->audit->item(
			eventType: AuditEventTypes::HANDOVER_ITEM_REVOKED,
			handed: new HandedItem(item: $item, handover: $handover),
			actor: ['kind' => HandoverAudit::ACTOR_STAFF, 'id' => $staff->getUID(), 'name' => $staff->getDisplayName()],
			extra: ['reason' => $reason]
		);

		return $item;
	}//end revoke()

	/**
	 * The columns a revoke sets: the status, the sealed material wiped, and who revoked it, when and why.
	 *
	 * @param IUser    $staff  The staff member
	 * @param DateTime $now    The time of the revoke
	 * @param string   $reason Why
	 *
	 * @return array<string, mixed> The columns
	 */
	private function revokedFields(IUser $staff, DateTime $now, string $reason): array {
		return [
			'status' => HandoverStatus::REVOKED,
			'ciphertext' => null,
			'wrapped_key' => null,
			'nonce' => null,
			'revoked_by' => $staff->getUID(),
			'revoked_at' => $now,
			'revoke_reason' => $reason
		];
	}//end revokedFields()

	/**
	 * Remind the recipients of a sent or shown item, at most once per 24 hours.
	 *
	 * @param string $itemId The item
	 * @param IUser  $staff  The staff member
	 *
	 * @return array{remindedAt: string, nextAt: string}
	 *
	 * @throws HandoverException 409 in another status, 429 within 24 hours of the last reminder
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-resend-from-the-vault-and-remind-req-pho-009
	 */
	public function remind(string $itemId, IUser $staff): array {
		[$item, $handover] = $this->scope->load(itemId: $itemId);
		if (in_array($item->getStatus(), [HandoverStatus::SENT, HandoverStatus::SHOWN], true) === false) {
			throw new HandoverException(message: 'Only a waiting or shown item can be reminded', status: 409, check: 'remind');
		}

		$now  = new DateTime();
		$last = $item->getRemindedAt();
		if ($last !== null && (clone $last)->add(new DateInterval('P1D')) > $now) {
			$next = (clone $last)->add(new DateInterval('P1D'))->format(DATE_ATOM);
			throw new HandoverException(message: 'The next reminder is possible from ' . $next, status: 429, check: 'remind_limit');
		}

		$item->setRemindedAt($now);
		$this->writerUpdateEntity(item: $item);
		$this->audit->item(
			eventType: AuditEventTypes::HANDOVER_ITEM_REMINDED,
			handed: new HandedItem(item: $item, handover: $handover),
			actor: ['kind' => HandoverAudit::ACTOR_STAFF, 'id' => $staff->getUID(), 'name' => $staff->getDisplayName()]
		);
		$this->notices->portal(kind: PortalHandoverNoticeEvent::KIND_REMINDER, handover: $handover, waiting: 1);

		return ['remindedAt' => $now->format(DATE_ATOM), 'nextAt' => (clone $now)->add(new DateInterval('P1D'))->format(DATE_ATOM)];
	}//end remind()

	/**
	 * Audit a resend on the item it replaces; the old item keeps its status.
	 *
	 * @param HandoverDraft $draft    The draft
	 * @param Handover      $handover The new handover
	 * @param IUser         $staff    The staff member
	 *
	 * @return void
	 */
	private function noteResend(HandoverDraft $draft, Handover $handover, IUser $staff): void {
		if ($draft->resendOf === null) {
			return;
		}

		try {
			[$old, $oldHandover] = $this->scope->load(itemId: $draft->resendOf);
		} catch (HandoverException) {
			return;
		}

		$this->audit->item(
			eventType: AuditEventTypes::HANDOVER_ITEM_RESENT,
			handed: new HandedItem(item: $old, handover: $oldHandover),
			actor: ['kind' => HandoverAudit::ACTOR_STAFF, 'id' => $staff->getUID(), 'name' => $staff->getDisplayName()],
			extra: ['newHandoverId' => $handover->getId()]
		);
	}//end noteResend()

	/**
	 * Count the items against the hourly create limit.
	 *
	 * @param IUser   $staff The staff member
	 * @param integer $count The number of items
	 *
	 * @return void
	 *
	 * @throws HandoverException 429
	 */
	private function limit(IUser $staff, int $count): void {
		try {
			for ($i = 0; $i < $count; $i++) {
				$this->limiter->registerUserRequest('keepiq_handover_create', self::CREATE_LIMIT, 3600, $staff);
			}
		} catch (IRateLimitExceededException) {
			throw new HandoverException(message: 'Too many handovers this hour', status: 429, check: 'throttled');
		}
	}//end limit()

	/**
	 * A conditional update from sent.
	 *
	 * @param HandoverItem         $item The item
	 * @param array<string, mixed> $set  The columns
	 *
	 * @return boolean Whether it changed
	 */
	private function writerUpdate(HandoverItem $item, array $set): bool {
		return $this->scope->updateWhereStatus(itemId: $item->getId(), from: [HandoverStatus::SENT], set: $set) === 1;
	}//end writerUpdate()

	/**
	 * Save an item entity.
	 *
	 * @param HandoverItem $item The item
	 *
	 * @return void
	 */
	private function writerUpdateEntity(HandoverItem $item): void {
		$this->scope->save(item: $item);
	}//end writerUpdateEntity()
}//end class
