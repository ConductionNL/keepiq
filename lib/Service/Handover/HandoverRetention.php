<?php

/**
 * Keepiq handover retention
 *
 * Handover and item rows (labels, statuses, names) are kept for the audit
 * retention window and then purged; the names of a portal account are
 * anonymised when that account is deleted (handover-hardening D4). Sealed
 * material is already gone by then: it is deleted at reveal, revoke or
 * expiry in the same statement that sets the status.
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
use OCA\Keepiq\Db\HandoverItem;
use OCA\Keepiq\Db\HandoverItemMapper;
use OCA\Keepiq\Db\HandoverMapper;
use OCA\Keepiq\Db\RotationRequestMapper;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IAppConfig;
use OCP\IDBConnection;
use Throwable;

/**
 * Purges old handovers and anonymises forgotten portal subjects.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
 */
class HandoverRetention {
	/**
	 * The audit retention default, in days (secret-audit-trail).
	 */
	public const DEFAULT_DAYS = 365;

	/**
	 * The shortest retention keepiq accepts, in days.
	 */
	public const MINIMUM_DAYS = 30;

	/**
	 * Handovers purged per batch.
	 */
	public const BATCH = 200;

	/**
	 * What a forgotten portal subject's name becomes.
	 */
	public const ANONYMOUS = 'Verwijderd portaalaccount';

	/**
	 * Constructor.
	 *
	 * @param HandoverMapper        $handovers The handover mapper
	 * @param HandoverItemMapper    $items     The item mapper
	 * @param RotationRequestMapper $requests  The rotation request mapper
	 * @param HandoverExpiry        $expiry    Expiry, run first so nothing sealed is purged as is
	 * @param IAppConfig            $appConfig The app config
	 * @param IDBConnection         $db        The connection, for one transaction per handover
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private HandoverMapper $handovers,
		private HandoverItemMapper $items,
		private RotationRequestMapper $requests,
		private HandoverExpiry $expiry,
		private IAppConfig $appConfig,
		private IDBConnection $db,
	) {
	}//end __construct()

	/**
	 * The retention window in days: audit_retention_days, at least 30.
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function days(): int {
		$days = $this->appConfig->getValueInt(AppIdentity::APP_ID, 'audit_retention_days', self::DEFAULT_DAYS);
		return max(self::MINIMUM_DAYS, $days);
	}//end days()

	/**
	 * Delete handovers created before the retention window, with their items
	 * and rotation requests. Audit entries follow their own retention.
	 *
	 * @param DateTime $now The current time
	 *
	 * @return integer The number of handovers purged
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function purge(DateTime $now): int {
		$this->expiry->expireDue(now: $now);
		$before = (clone $now)->sub(new DateInterval('P' . $this->days() . 'D'));
		$purged = 0;
		do {
			$batch     = $this->handovers->findCreatedBefore(before: $before, limit: self::BATCH);
			$batchSize = count($batch);
			foreach ($batch as $handover) {
				$this->db->beginTransaction();
				try {
					$itemIds = array_map(
						static fn (HandoverItem $item): string => $item->getId(),
						$this->items->findByHandoverIds(handoverIds: [$handover->getId()])
					);
					$this->requests->deleteByItemIds(itemIds: $itemIds);
					$this->items->deleteByHandover(handoverId: $handover->getId());
					$this->handovers->delete($handover);
					$this->db->commit();
					$purged++;
				} catch (Throwable $failure) {
					$this->db->rollBack();
					throw $failure;
				}
			}
		} while ($batchSize === self::BATCH);

		return $purged;
	}//end purge()

	/**
	 * Replace the name of a deleted portal account on every handover, item
	 * and rotation request that holds it. The subject ref stays, so the
	 * scope checks keep working on rows that remain.
	 *
	 * @param string $subjectRef The portal subject reference
	 *
	 * @return integer The number of rows changed
	 *
	 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handover-data-is-kept-no-longer-than-stated-req-hhd-007
	 */
	public function anonymise(string $subjectRef): int {
		if ($subjectRef === '') {
			return 0;
		}

		return ($this->anonymiseHandovers(subjectRef: $subjectRef)
			+ $this->anonymiseItems(subjectRef: $subjectRef)
			+ $this->anonymiseRequests(subjectRef: $subjectRef));
	}//end anonymise()

	/**
	 * Rename the subject in the recipient lists of the handovers that name it.
	 *
	 * @param string $subjectRef The portal subject reference
	 *
	 * @return integer The number of rows changed
	 */
	private function anonymiseHandovers(string $subjectRef): int {
		$changed = 0;
		foreach ($this->handovers->findNamingSubject(subjectRef: $subjectRef) as $handover) {
			$handover->setRecipients((string)json_encode($this->renamed(rows: $handover->getRecipientsList(), subjectRef: $subjectRef)));
			$this->handovers->update($handover);
			$changed++;
		}

		return $changed;
	}//end anonymiseHandovers()

	/**
	 * Blank the subject's name on the items it revealed or confirmed.
	 *
	 * @param string $subjectRef The portal subject reference
	 *
	 * @return integer The number of rows changed
	 */
	private function anonymiseItems(string $subjectRef): int {
		$changed = 0;
		foreach ($this->items->findBySubject(subjectRef: $subjectRef) as $item) {
			if ($item->getRevealedBy() === $subjectRef) {
				$item->setRevealedByName(self::ANONYMOUS);
			}

			if ($item->getConfirmedBy() === $subjectRef) {
				$item->setConfirmedByName(self::ANONYMOUS);
			}

			$this->items->update($item);
			$changed++;
		}

		return $changed;
	}//end anonymiseItems()

	/**
	 * Rename the subject on the rotation requests that hold it.
	 *
	 * @param string $subjectRef The portal subject reference
	 *
	 * @return integer The number of rows changed
	 */
	private function anonymiseRequests(string $subjectRef): int {
		$changed = 0;
		foreach ($this->requests->findNamingSubject(subjectRef: $subjectRef) as $request) {
			if ($request->getRequestedBy() === $subjectRef) {
				$request->setRequestedByName(self::ANONYMOUS);
			}

			$request->setNotify((string)json_encode($this->renamed(rows: $request->getNotifyList(), subjectRef: $subjectRef)));
			$this->requests->update($request);
			$changed++;
		}

		return $changed;
	}//end anonymiseRequests()

	/**
	 * A list of {subjectRef, name} with the subject's name replaced.
	 *
	 * @param array<int, array<string, mixed>> $rows       The rows
	 * @param string                           $subjectRef The subject
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function renamed(array $rows, string $subjectRef): array {
		return array_map(
			static function (array $row) use ($subjectRef): array {
				if (($row['subjectRef'] ?? null) === $subjectRef) {
					$row['name'] = self::ANONYMOUS;
				}

				return $row;
			},
			$rows
		);
	}//end renamed()
}//end class
