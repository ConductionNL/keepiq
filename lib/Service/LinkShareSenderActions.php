<?php

/**
 * Keepiq LinkShareSenderActions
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

use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use Throwable;

/**
 * What the sender can do with a live link share from the "Delen" tab:
 * send the mail again, remind the recipient, and record that the
 * passphrase was read out by phone (keepiq-share-sender REQ-KSS-004).
 * Revoking stays `linkShare#destroy`.
 *
 * Every action is for a user who may share the item; anyone else gets the
 * not-found of an unknown share. No action ever touches the passphrase:
 * the server never had it (end-to-end Argon2 decrypt in the browser).
 *
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
 */
class LinkShareSenderActions {

	/**
	 * Constructor.
	 *
	 * @param LinkShareMapper           $mapper       The live link shares
	 * @param ShareAuthorizationService $shareAuth    Who may share the item
	 * @param LinkShareMail             $mail         The recipient's share mail
	 * @param LinkShareAuditTrail       $auditTrail   Records each action
	 * @param IURLGenerator             $urlGenerator Builds the link the mail carries
	 */
	public function __construct(
		private LinkShareMapper $mapper,
		private ShareAuthorizationService $shareAuth,
		private LinkShareMail $mail,
		private LinkShareAuditTrail $auditTrail,
		private IURLGenerator $urlGenerator,
	) {
	}//end __construct()

	/**
	 * Send the share mail again.
	 *
	 * @param string $linkShareId The link share
	 * @param string $userId      The sender
	 *
	 * @return boolean Whether the mail went out
	 *
	 * @throws DoesNotExistException When the share is gone or the user may not share its item
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 */
	public function resend(string $linkShareId, string $userId): bool {
		return $this->mailAgain(linkShareId: $linkShareId, actorId: $userId, eventType: AuditEventTypes::LINK_SHARE_RESENT, automatic: null);
	}//end resend()

	/**
	 * Remind the recipient: the same mail, recorded as a reminder.
	 *
	 * @param string $linkShareId The link share
	 * @param string $userId      The sender
	 *
	 * @return boolean Whether the mail went out
	 *
	 * @throws DoesNotExistException When the share is gone or the user may not share its item
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 */
	public function remind(string $linkShareId, string $userId): bool {
		return $this->mailAgain(linkShareId: $linkShareId, actorId: $userId, eventType: AuditEventTypes::LINK_SHARE_REMINDED, automatic: false);
	}//end remind()

	/**
	 * Record that the sender read the passphrase out by phone.
	 *
	 * @param string $linkShareId The link share
	 * @param string $userId      The sender
	 *
	 * @return void
	 *
	 * @throws DoesNotExistException When the share is gone or the user may not share its item
	 *
	 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
	 */
	public function recordPassphraseReadOut(string $linkShareId, string $userId): void {
		$this->authorised(linkShareId: $linkShareId, userId: $userId);
		$this->auditTrail->recordSenderAction(
			userId: $userId,
			eventType: AuditEventTypes::LINK_SHARE_PASSPHRASE_READ_OUT,
			linkShareId: $linkShareId
		);
	}//end recordPassphraseReadOut()

	/**
	 * Send the share mail again and record it.
	 *
	 * @param string       $linkShareId The link share
	 * @param string       $actorId     Who asked
	 * @param string       $eventType   The audit type
	 * @param boolean|null $automatic   For a reminder: whether the job sent it; null for a resend
	 *
	 * @return boolean Whether the mail went out
	 */
	private function mailAgain(string $linkShareId, string $actorId, string $eventType, ?bool $automatic): bool {
		$linkShare = $this->authorised(linkShareId: $linkShareId, userId: $actorId);
		$sent      = $this->mail->send(linkShare: $linkShare, linkUrl: $this->linkUrl(linkShare: $linkShare));

		$metadata = ['mailSent' => $sent];
		if ($automatic !== null) {
			$metadata['automatic'] = $automatic;
		}

		$this->auditTrail->recordSenderAction(userId: $actorId, eventType: $eventType, linkShareId: $linkShareId, metadata: $metadata);

		return $sent;
	}//end mailAgain()

	/**
	 * The live share, when the user may share its item.
	 *
	 * @param string $linkShareId The link share
	 * @param string $userId      The caller
	 *
	 * @return LinkShare The share
	 *
	 * @throws DoesNotExistException When the share is gone or the user may not share its item
	 */
	private function authorised(string $linkShareId, string $userId): LinkShare {
		try {
			$linkShare = $this->mapper->findById($linkShareId);
			$this->shareAuth->assertMayReshare(secretId: (string)$linkShare->getSecretId(), userId: $userId);
		} catch (Throwable) {
			throw new DoesNotExistException('Link share not found');
		}

		return $linkShare;
	}//end authorised()

	/**
	 * The absolute link the mail carries, the same as at creation.
	 *
	 * @param LinkShare $linkShare The share
	 *
	 * @return string The link
	 */
	private function linkUrl(LinkShare $linkShare): string {
		return $this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->linkToRoute('keepiq.publicShell.page') . '/share/link/' . $linkShare->getToken()
		);
	}//end linkUrl()
}//end class
