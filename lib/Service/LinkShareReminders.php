<?php

/**
 * Keepiq LinkShareReminders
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

use DateInterval;
use DateTime;
use OCA\Keepiq\Db\AuditEntryMapper;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCP\IURLGenerator;

/**
 * One reminder for a link share nobody opened (keepiq-share-sender REQ-KSS-005).
 *
 * A live share that was never served, created at least the configured delay
 * ago (48 hours when unset), whose page was never opened and that was never
 * reminded, gets the share mail once more. The mail carries the link only:
 * never the secret, never the passphrase. Expired shares are left out by the
 * query; revoked ones no longer exist.
 *
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
 */
class LinkShareReminders {

	/**
	 * Constructor.
	 *
	 * @param LinkShareMapper         $shares       The live link shares
	 * @param AuditEntryMapper        $audit        Whether a share was opened or reminded
	 * @param LinkShareSenderSettings $settings     The reminder delay
	 * @param LinkShareMail           $mail         The share mail
	 * @param LinkShareAuditTrail     $auditTrail   Records the reminder
	 * @param IURLGenerator           $urlGenerator Builds the link the mail carries
	 */
	public function __construct(
		private LinkShareMapper $shares,
		private AuditEntryMapper $audit,
		private LinkShareSenderSettings $settings,
		private LinkShareMail $mail,
		private LinkShareAuditTrail $auditTrail,
		private IURLGenerator $urlGenerator,
	) {
	}//end __construct()

	/**
	 * Remind every share that is due.
	 *
	 * @param DateTime $now The moment of the run
	 *
	 * @return int How many reminders were sent
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 */
	public function remindUnopened(DateTime $now): int {
		$before = (clone $now)->sub(new DateInterval('PT' . $this->settings->reminderHours() . 'H'));
		$sent   = 0;
		foreach ($this->shares->findUnservedCreatedBefore(before: $before, now: $now) as $share) {
			$id = (string)$share->getId();
			if ($this->openedOrReminded(linkShareId: $id) === true) {
				continue;
			}

			$link   = $this->urlGenerator->getAbsoluteURL(
				$this->urlGenerator->linkToRoute('keepiq.publicShell.page') . '/share/link/' . $share->getToken()
			);
			$mailed = $this->mail->send(linkShare: $share, linkUrl: $link);
			// Recorded even when the mail failed, so a broken address is not retried every hour.
			$this->auditTrail->recordAutomaticReminder(linkShareId: $id, mailSent: $mailed);
			if ($mailed === true) {
				$sent++;
			}
		}

		return $sent;
	}//end remindUnopened()

	/**
	 * Whether the share's page was opened or it was reminded before, by hand or by this job.
	 *
	 * @param string $linkShareId The link share
	 *
	 * @return bool True when no reminder is due
	 */
	private function openedOrReminded(string $linkShareId): bool {
		$done = [AuditEventTypes::LINK_SHARE_OPENED, AuditEventTypes::LINK_SHARE_REMINDED, AuditEventTypes::LINK_SHARE_ACCESSED];
		foreach ($this->audit->findByObject(objectType: 'link_share', objectId: $linkShareId, limit: 100) as $entry) {
			if (in_array((string)$entry->getEventType(), $done, true) === true) {
				return true;
			}
		}

		return false;
	}//end openedOrReminded()
}//end class
