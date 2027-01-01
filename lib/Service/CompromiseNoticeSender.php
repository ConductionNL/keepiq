<?php

/**
 * Keepiq CompromiseNoticeSender
 *
 * Sends the warnings a compromise containment run raises: to the owners of
 * the sealed secrets, to every holder of a copy, and to each grantor whose
 * vault the compromised grantee could open. Each send contains its own
 * failure and counts it on the running tally.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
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

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Db\Secret;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Warns the users a compromise containment run affects.
 *
 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
 */
class CompromiseNoticeSender {

	/**
	 * Constructor.
	 *
	 * @param NotificationService $notificationService Delivers the notifications
	 * @param LoggerInterface     $logger              The logger
	 *
	 * @return void
	 */
	public function __construct(
		private NotificationService $notificationService,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Warn each owner once, naming the first secret and counting the others.
	 *
	 * One notification per owner keeps a large vault from flooding the inbox,
	 * but it must say how many secrets are affected, or one name reads as
	 * "only this one" (keepiq#875).
	 *
	 * @param CompromiseBlastRadius                          $radius     The collected radius
	 * @param array{suiteId: string, revokedBy: string}      $revocation The revoked suite and the acting administrator
	 *
	 * @return array{notified: int, failed: int} The warnings sent and the ones that failed
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
	 */
	public function warnOwners(CompromiseBlastRadius $radius, array $revocation): array {
		$counts = ['notified' => 0, 'failed' => 0];
		foreach ($this->sealedByOwner(radius: $radius) as $ownerId => $group) {
			$notice = ['subject' => 'secret_compromised', 'recipientId' => (string)$ownerId, 'first' => $group['first'], 'count' => count($group['ids'])];
			$outcome = $this->send(notice: $notice + ['extra' => $revocation]);
			$counts['notified'] += $outcome['notified'];
			$counts['failed'] += $outcome['failed'];
		}

		return $counts;
	}//end warnOwners()

	/**
	 * Group the sealed secrets by owner: the first secret and the set of ids.
	 *
	 * @param CompromiseBlastRadius $radius The collected radius
	 *
	 * @return array<string, array{first: Secret, ids: array<int|string, true>}>
	 */
	private function sealedByOwner(CompromiseBlastRadius $radius): array {
		$byOwner = [];
		foreach ($radius->getSealed() as $entry) {
			$target  = $entry['target'];
			$ownerId = (string)$target->getOwnerId();
			if ($ownerId === '') {
				continue;
			}

			$byOwner[$ownerId]['first'] ??= $target;
			$byOwner[$ownerId]['ids'][$target->getId()] = true;
		}

		return $byOwner;
	}//end sealedByOwner()

	/**
	 * Warn each holder of a copy of the revoked user's secrets, once.
	 *
	 * @param CompromiseBlastRadius                         $radius The collected radius
	 * @param array{stamped: int, notified: int, failed: int} $tally  Running counts
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
	 */
	public function warnRecipients(CompromiseBlastRadius $radius, array &$tally): void {
		$byRecipient = [];
		foreach ($radius->getOutbound() as $entry) {
			$byRecipient[$entry['recipientId']]['first'] ??= $entry['copy'];
			$byRecipient[$entry['recipientId']]['ids'][$entry['copy']->getId()] = true;
		}

		foreach ($byRecipient as $recipientId => $group) {
			$notice = ['recipientId' => (string)$recipientId, 'first' => $group['first'], 'count' => count($group['ids'])];
			$notice['subject'] = 'shared_secret_compromised';
			$outcome = $this->send(notice: $notice + ['extra' => []]);
			$tally['notified'] += $outcome['notified'];
			$tally['failed'] += $outcome['failed'];
		}
	}//end warnRecipients()

	/**
	 * Warn each grantor whose vault the compromised grantee could open.
	 *
	 * @param CompromiseBlastRadius                         $radius The collected radius
	 * @param array{stamped: int, notified: int, failed: int} $tally  Running counts
	 *
	 * @return void
	 *
	 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-compromise-force-revoke-contains-the-account
	 */
	public function warnGrantors(CompromiseBlastRadius $radius, array &$tally): void {
		$warned = [];
		foreach ($radius->getGrantors() as $grant) {
			if (isset($warned[$grant['grantorId']]) === true) {
				continue;
			}

			$warned[$grant['grantorId']] = true;
			try {
				$sent = $this->notificationService->notify(
					subject: 'emergency_grantee_compromised',
					recipientId: $grant['grantorId'],
					params: ['granteeUserId' => $grant['granteeId']],
					objectType: 'emergency_contact',
					objectId: $grant['granteeId'],
				);
				$tally['notified'] += (int)$sent;
			} catch (Throwable $exception) {
				$tally['failed']++;
				$this->logger->warning(
					'Keepiq: could not warn grantor ' . $grant['grantorId'] . ': ' . $exception->getMessage(),
					['app' => 'keepiq']
				);
			}
		}//end foreach
	}//end warnGrantors()

	/**
	 * Send one aggregated secret warning, containing its own failure.
	 *
	 * The notice names its subject, who is warned, the secret it names and
	 * links, how many secrets it covers, and extra subject parameters.
	 *
	 * @param array{subject: string, recipientId: string, first: Secret, count: int, extra: array<string,string>} $notice The notice
	 *
	 * @return array{notified: int, failed: int} One for the outcome of this warning, zero for the other
	 */
	private function send(array $notice): array {
		['subject' => $subject, 'recipientId' => $recipientId] = $notice;
		try {
			return ['notified' => (int)$this->deliver(notice: $notice), 'failed' => 0];
		} catch (Throwable $exception) {
			$this->logger->warning(
				'Keepiq: could not send ' . $subject . ' to ' . $recipientId . ': ' . $exception->getMessage(),
				['app' => 'keepiq']
			);
			return ['notified' => 0, 'failed' => 1];
		}
	}//end send()

	/**
	 * Dispatch one aggregated secret warning.
	 *
	 * @param array{subject: string, recipientId: string, first: Secret, count: int, extra: array<string,string>} $notice The notice
	 *
	 * @return bool True when the notification was queued, false when suppressed.
	 */
	private function deliver(array $notice): bool {
		['subject' => $subject, 'recipientId' => $recipientId, 'first' => $first, 'count' => $count, 'extra' => $extra] = $notice;
		$params = $extra + ['secret_id' => $first->getId(), 'secret_name' => $first->getName(), 'other_count' => $count - 1];
		return $this->notificationService->notify(
			subject: $subject,
			recipientId: $recipientId,
			params: $params,
			objectType: 'secret',
			objectId: $first->getId(),
		);
	}//end deliver()
}//end class
