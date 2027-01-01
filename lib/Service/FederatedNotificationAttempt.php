<?php

/**
 * Keepiq Federated Notification Attempt
 *
 * One attempt to deliver a share's pending OCM notification: the share, the notification, the row as it was when
 * the attempt started, and the moment of the attempt.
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
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use DateTime;
use OCA\Keepiq\Db\FederatedShare;

/**
 * One delivery attempt of a pending federated notification.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
 */
final class FederatedNotificationAttempt {
	/**
	 * Constructor for FederatedNotificationAttempt.
	 *
	 * @param FederatedShare                                $row  The share
	 * @param string                                        $type The notification attempted
	 * @param array{status:string,updatedAt:DateTime|null} $from The row when the attempt started
	 * @param DateTime                                      $now  The current time
	 *
	 * @spec exclude Value holder; no behaviour.
	 */
	public function __construct(
		public readonly FederatedShare $row,
		public readonly string $type,
		public readonly array $from,
		public readonly DateTime $now,
	) {
	}//end __construct()
}//end class
