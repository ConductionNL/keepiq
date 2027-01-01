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

use OCA\Keepiq\Db\LinkShare;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretTypeMapper;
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
	use ReadsSecretLabel;

	/**
	 * Constructor for LinkShareAboutService.
	 *
	 * @param LinkShareService $linkShareService Resolves a live token or throws
	 * @param SecretMapper     $secretMapper     Reads the secret's plaintext name and type
	 * @param IUserManager     $userManager      Reads the sender's display name
	 * @param LinkShareAuditTrail|null $auditTrail Records that the link page was opened
	 * @param SecretTypeMapper|null    $typeMapper Reads the readable name of the item's type
	 *
	 * @return void
	 */
	public function __construct(
		private LinkShareService $linkShareService,
		private SecretMapper $secretMapper,
		private IUserManager $userManager,
		private ?LinkShareAuditTrail $auditTrail = null,
		private ?SecretTypeMapper $typeMapper = null,
	) {
	}//end __construct()

	/**
	 * The metadata of a live link share.
	 *
	 * @param string $token The access token
	 *
	 * @return array{senderName: ?string, label: ?string, type: ?string, recipientName: ?string,
	 *               environment: ?string, expiresAt: ?string, note: ?string, createdAt: ?string}
	 *
	 * @throws RuntimeException When the token is not live
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
	 */
	public function about(string $token): array {
		$linkShare = $this->linkShareService->getByToken(token: $token);
		// The `geopend` step of the sender's status chain (keepiq-share-sender D2).
		$this->auditTrail?->recordOpened(linkShareId: $linkShare->getId());

		// The snapshot outlives a deleted secret; the page then shows no label.
		[$label, $type] = $this->secretLabelAndType(secretId: $linkShare->getSecretId());

		return $this->facts(linkShare: $linkShare, label: $label, type: $type);
	}//end about()

	/**
	 * The facts the page shows, gathered from the share and its item.
	 *
	 * @param LinkShare   $linkShare The link share
	 * @param string|null $label     The item's plaintext label
	 * @param string|null $type      The item's type id
	 *
	 * @return array{senderName: ?string, label: ?string, type: ?string, recipientName: ?string,
	 *               environment: ?string, expiresAt: ?string, note: ?string, createdAt: ?string}
	 */
	private function facts(LinkShare $linkShare, ?string $label, ?string $type): array {
		return [
			'senderName'    => $this->senderName(linkShare: $linkShare),
			'label'         => $label,
			'type'          => $type,
			'typeName'      => $this->typeName(typeId: $type),
			'recipientName' => $linkShare->getRecipientName(),
			'environment'   => $linkShare->getEnvironment(),
			'expiresAt'     => $linkShare->getExpiresAt()?->format('c'),
			'note'          => $linkShare->getNote(),
			// The note card's 'ready since' line (board CnKqLinkOpen).
			'createdAt'     => $linkShare->getCreatedAt()?->format('c'),
		];
	}//end facts()

	/**
	 * The display name of whoever sent the share; null once that account is deleted.
	 *
	 * @param LinkShare $linkShare The link share
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
	 */
	private function senderName(LinkShare $linkShare): ?string {
		$sender = $linkShare->getOriginalCreatedBy() ?? $linkShare->getCreatedBy();
		if ($sender === LinkShareMapper::DELETED_ACCOUNT_MARKER) {
			return null;
		}

		return $this->userManager->getDisplayName($sender);
	}//end senderName()

	/**
	 * The readable name of the item's type, for the badge beside the label.
	 *
	 * The public page cannot read the type list, so the name comes along.
	 * Null when the type is unknown or gone.
	 *
	 * @param string|null $typeId The type id of the item
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/keepiq-share-recipient/specs/link-sharing/spec.md#requirement-the-link-page-says-who-sent-what-before-it-asks-for-the-passphrase-req-ksr-002
	 */
	private function typeName(?string $typeId): ?string {
		if ($typeId === null || $this->typeMapper === null) {
			return null;
		}

		try {
			$label = $this->typeMapper->findById($typeId)->getLabel();
		} catch (Throwable) {
			return null;
		}

		if ($label === '') {
			return null;
		}

		return $label;
	}//end typeName()
}//end class
