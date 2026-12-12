<?php

/**
 * Keepiq HandoverRetention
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
use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Service\AdminSettingsService;
use OCP\IAppConfig;

/**
 * How long handover data stays (handover-hardening D4): sealed material
 * goes at reveal, revoke or expiry; handover, item and request rows go after
 * the audit retention window; a deleted portal account's name is replaced on
 * handovers and in the audit.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
 */
class HandoverRetention {
	/**
	 * The name that replaces a deleted portal account's name.
	 */
	public const FORGOTTEN_NAME = 'Verwijderd account';

	/**
	 * Audit metadata keys that hold a portal subject's name.
	 *
	 * @var array<int, string>
	 */
	private const NAME_KEYS = ['actorName', 'recipientNames', 'notifyNames'];

	private const BATCH = 200;

	/**
	 * Constructor.
	 *
	 * @param HandoverMapper        $handovers The handover mapper
	 * @param HandoverItemMapper    $items     The item mapper
	 * @param RotationRequestMapper $requests  The rotation request mapper
	 * @param AuditEntryMapper      $auditRows The audit rows
	 * @param IAppConfig            $appConfig The app config
	 * @param HandoverExpiry        $expiry    Ends expired items first
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverMapper $handovers,
		private HandoverItemMapper $items,
		private RotationRequestMapper $requests,
		private AuditEntryMapper $auditRows,
		private IAppConfig $appConfig,
		private HandoverExpiry $expiry,
	) {
	}//end __construct()

	/**
	 * Delete handovers created before the audit retention window, with their
	 * items and rotation requests. A handover with an item still sent waits.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return integer Handovers deleted
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function purge(DateTime $now): int {
		$this->expiry->expireDue(now: $now);
		$days    = max(
			AdminSettingsService::AUDIT_RETENTION_MIN,
			$this->appConfig->getValueInt(AppIdentity::APP_ID, 'audit_retention_days', AdminSettingsService::AUDIT_RETENTION_DEFAULT)
		);
		$cutoff  = (clone $now)->sub(new DateInterval('P' . $days . 'D'));
		$deleted = 0;
		foreach ($this->handovers->findCreatedBefore(before: $cutoff, limit: self::BATCH) as $handover) {
			$items = $this->items->findByHandoverIds(handoverIds: [$handover->getId()]);
			$open  = array_filter($items, static fn (HandoverItem $i): bool => $i->getStatus() === HandoverStatus::SENT);
			if ($open !== []) {
				continue;
			}

			$this->requests->deleteByItemIds(itemIds: array_map(static fn (HandoverItem $i): string => $i->getId(), $items));
			$this->items->deleteByHandover(handoverId: $handover->getId());
			$this->handovers->delete($handover);
			$deleted++;
		}

		return $deleted;
	}//end purge()

	/**
	 * Replace a deleted portal account's name and reference everywhere
	 * keepiq holds it for handovers.
	 *
	 * @param string $subjectRef The portal subject ref
	 *
	 * @return void
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function forget(string $subjectRef): void {
		if ($subjectRef === '') {
			return;
		}

		$names = [];
		foreach ($this->handovers->findNamingSubject(subjectRef: $subjectRef) as $handover) {
			$names = array_merge($names, $this->forgetRecipients(handover: $handover, subjectRef: $subjectRef));
		}

		foreach ($this->items->findBySubject(subjectRef: $subjectRef) as $item) {
			$names[] = (string)$item->getRevealedByName();
			$names[] = (string)$item->getConfirmedByName();
			$this->forgetItem(item: $item, subjectRef: $subjectRef);
		}

		foreach ($this->requests->findNamingSubject(subjectRef: $subjectRef) as $request) {
			if ($request->getRequestedBy() === $subjectRef) {
				$names[] = $request->getRequestedByName();
				$request->setRequestedBy(AuditEntryMapper::DELETED_ACCOUNT_MARKER);
				$request->setRequestedByName(self::FORGOTTEN_NAME);
			}

			$request->setNotify((string)json_encode($this->scrubPeople(people: $request->getNotifyList(), subjectRef: $subjectRef, names: $names)));
			$this->requests->update($request);
		}

		$this->scrubAudit(names: array_values(array_unique(array_filter($names))));
		$this->auditRows->anonymizeActor($subjectRef);
	}//end forget()

	/**
	 * Replace the subject among a handover's recipients; returns the names replaced.
	 *
	 * @param \OCA\Keepiq\Db\Handover $handover   The handover
	 * @param string                  $subjectRef The subject
	 *
	 * @return array<int, string>
	 */
	private function forgetRecipients(\OCA\Keepiq\Db\Handover $handover, string $subjectRef): array {
		$names = [];
		foreach ($handover->getRecipientsList() as $person) {
			if (($person['subjectRef'] ?? null) === $subjectRef) {
				$names[] = (string)($person['name'] ?? '');
			}
		}

		$handover->setRecipients((string)json_encode($this->scrubPeople(people: $handover->getRecipientsList(), subjectRef: $subjectRef, names: $names)));
		$this->handovers->update($handover);

		return $names;
	}//end forgetRecipients()

	/**
	 * Replace the subject as revealer or confirmer of an item.
	 *
	 * @param HandoverItem $item       The item
	 * @param string       $subjectRef The subject
	 *
	 * @return void
	 */
	private function forgetItem(HandoverItem $item, string $subjectRef): void {
		if ($item->getRevealedBy() === $subjectRef) {
			$item->setRevealedBy(AuditEntryMapper::DELETED_ACCOUNT_MARKER);
			$item->setRevealedByName(self::FORGOTTEN_NAME);
		}

		if ($item->getConfirmedBy() === $subjectRef) {
			$item->setConfirmedBy(AuditEntryMapper::DELETED_ACCOUNT_MARKER);
			$item->setConfirmedByName(self::FORGOTTEN_NAME);
		}

		$this->items->update($item);
	}//end forgetItem()

	/**
	 * A people list with the subject replaced.
	 *
	 * @param array<int, mixed>  $people     {subjectRef, name} rows
	 * @param string             $subjectRef The subject
	 * @param array<int, string> $names      Collects the replaced names
	 *
	 * @return array<int, array<string, string>>
	 */
	private function scrubPeople(array $people, string $subjectRef, array &$names): array {
		$clean = [];
		foreach ($people as $person) {
			$person = (array)$person;
			if (($person['subjectRef'] ?? null) === $subjectRef) {
				$names[] = (string)($person['name'] ?? '');
				$person  = ['subjectRef' => AuditEntryMapper::DELETED_ACCOUNT_MARKER, 'name' => self::FORGOTTEN_NAME];
			}

			$clean[] = $person;
		}

		return $clean;
	}//end scrubPeople()

	/**
	 * Replace names in handover audit metadata.
	 *
	 * @param array<int, string> $names The names to replace
	 *
	 * @return void
	 */
	private function scrubAudit(array $names): void {
		foreach ($names as $name) {
			foreach ($this->auditRows->findMetadataReferencing($name) as $entry) {
				$meta    = $entry->getMetadataArray();
				$changed = false;
				foreach (self::NAME_KEYS as $key) {
					if (isset($meta[$key]) === false) {
						continue;
					}

					$scrubbed = $this->replaceName(value: $meta[$key], name: $name);
					if ($scrubbed !== $meta[$key]) {
						$meta[$key] = $scrubbed;
						$changed    = true;
					}
				}

				if ($changed === true) {
					$this->auditRows->rewriteMetadata((int)$entry->getId(), (string)json_encode($meta));
				}
			}
		}
	}//end scrubAudit()

	/**
	 * Replace a name in a value or a list of values.
	 *
	 * @param mixed  $value The value
	 * @param string $name  The name
	 *
	 * @return mixed
	 */
	private function replaceName(mixed $value, string $name): mixed {
		if (is_array($value) === true) {
			return array_map(fn (mixed $part): mixed => $this->replaceName(value: $part, name: $name), $value);
		}

		if ($value === $name) {
			return self::FORGOTTEN_NAME;
		}

		return $value;
	}//end replaceName()
}//end class
