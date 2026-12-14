<?php

/**
 * Keepiq LinkShareAboutService: what a link share's recipient reads first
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

use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCP\IUserManager;
use RuntimeException;
use Throwable;

/**
 * The plain-text facts of a live link share, read before the passphrase.
 *
 * Reading them consumes no use and no attempt: serve() is the only read that
 * counts. A dead token (unknown, expired, used up, out of attempts) throws the
 * same RuntimeException as serve(), so the answer never confirms that a token
 * exists unless it is live. The value and every encrypted field stay out.
 */
class LinkShareAboutService {
	/**
	 * Constructor for LinkShareAboutService.
	 *
	 * @param LinkShareService $linkShareService Resolves a live token or throws
	 * @param SecretMapper     $secretMapper     Reads the secret's plaintext name and type
	 * @param IUserManager     $userManager      Reads the sender's display name
	 * @param LinkShareAuditTrail|null $auditTrail Records that the link page was opened
	 *
	 * @return void
	 */
	public function __construct(
		private LinkShareService $linkShareService,
		private SecretMapper $secretMapper,
		private IUserManager $userManager,
		private ?LinkShareAuditTrail $auditTrail = null,
	) {
	}//end __construct()

	/**
	 * The metadata of a live link share.
	 *
	 * @param string $token The access token
	 *
	 * @return array{senderName: ?string, label: ?string, type: ?string, recipientName: ?string,
	 *               environment: ?string, expiresAt: ?string, note: ?string}
	 *
	 * @throws RuntimeException When the token is not live
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
	 */
	public function about(string $token): array {
		$linkShare = $this->linkShareService->getByToken(token: $token);
		// The `geopend` step of the sender's status chain (keepiq-share-sender D2).
		$this->auditTrail?->recordOpened(linkShareId: $linkShare->getId());

		$label = null;
		$type  = null;
		try {
			$secret = $this->secretMapper->findById($linkShare->getSecretId());
			$label  = $secret->getName();
			$type   = $secret->getTypeId();
		} catch (Throwable) {
			// The snapshot outlives a deleted secret; the page then shows no label.
			$label = null;
		}

		$sender = $linkShare->getOriginalCreatedBy();
		if ($sender === null) {
			$sender = $linkShare->getCreatedBy();
		}

		$senderName = null;
		if ($sender !== LinkShareMapper::DELETED_ACCOUNT_MARKER) {
			$senderName = $this->userManager->getDisplayName($sender);
		}

		return [
			'senderName'    => $senderName,
			'label'         => $label,
			'type'          => $type,
			'recipientName' => $linkShare->getRecipientName(),
			'environment'   => $linkShare->getEnvironment(),
			'expiresAt'     => $linkShare->getExpiresAt()?->format('c'),
			'note'          => $linkShare->getNote(),
		];
	}//end about()
}//end class
