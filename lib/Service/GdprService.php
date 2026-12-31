<?php

/**
 * Keepiq GdprService
 *
 * Collects the server-readable half of a user's GDPR Art. 15 personal-data
 * export (secret-export-gdpr D3): encryption-suite records (excluding the
 * encrypted private-key blob), shares given and received, delegations,
 * link-share metadata (no encrypted snapshots), secret requests, and user
 * settings.
 *
 * The decrypted vault half cannot be produced server-side under the always-E2E
 * model (ADR-003); the browser assembles the full package. Every collector here
 * is strictly scoped to the session user passed in — there is no parameter that
 * could select another user (fail-closed, no IDOR).
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use DateTime;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\LinkShareMapper;
use OCA\Keepiq\Db\QuarantinedShareTargetMapper;
use OCA\Keepiq\Db\SecretDelegationMapper;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Db\ShareTarget;
use OCA\Keepiq\Db\ShareTargetMapper;
use OCA\Keepiq\Kernel\Contracts\GdprServiceInterface;

/**
 * Assembles the server-readable half of a GDPR personal-data export.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The export reads every table
 *   that holds the subject's data; each mapper is one section of the package.
 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Same reason: one mapper per
 *   section, injected by the container.
 */
class GdprService implements GdprServiceInterface {
	/**
	 * The metadata document format identifier.
	 *
	 * @var string
	 */
	private const FORMAT = 'keepiq-gdpr-metadata';

	/**
	 * The metadata document version.
	 *
	 * @var int
	 */
	private const VERSION = 1;

	/**
	 * What the metadata document leaves out, and why.
	 *
	 * @var array<string,string>
	 */
	private const NOTES = [
		'privateKeyExcluded' => 'Encryption-suite private-key blobs are '
			. 'excluded: they are end-to-end encrypted and unreadable to '
			. 'the data subject without the master password they already '
			. 'hold; including them would only widen the attack surface.',
		'vaultHalf' => 'Decrypted secret values and folder contents form '
			. 'the client-assembled vault half of the full export package '
			. 'and are never produced server-side (ADR-003).',
	];

	/**
	 * Constructor for GdprService.
	 *
	 * @param SecretMapper $secretMapper The secret mapper
	 * @param ShareTargetMapper $shareMapper The share-target mapper
	 * @param SecretDelegationMapper $delegationMapper The delegation mapper
	 * @param LinkShareMapper $linkShareMapper The link-share mapper
	 * @param SecretRequestMapper $requestMapper The secret-request mapper
	 * @param EncryptionSuiteMapper $suiteMapper The encryption-suite mapper
	 * @param SettingsService $settingsService The settings service
	 * @param \OCA\Keepiq\Db\AttachmentMapper|null $attachmentMapper The attachment mapper (export metadata)
	 * @param \OCA\Keepiq\Db\AttachmentGrantMapper|null $grantMapper The attachment-grant mapper (export metadata)
	 * @param \OCA\Keepiq\Db\SecretTagMapper|null $tagMapper The tag mapper (export metadata)
	 * @param QuarantinedShareTargetMapper|null $quarantinedMapper The quarantined share rows naming the subject
	 * @param \OCA\Keepiq\Db\SecretUrlMapper|null $urlMapper The extra website addresses (export metadata)
	 *
	 * @return void
	 */
	public function __construct(
		private SecretMapper $secretMapper,
		private ShareTargetMapper $shareMapper,
		private SecretDelegationMapper $delegationMapper,
		private LinkShareMapper $linkShareMapper,
		private SecretRequestMapper $requestMapper,
		private EncryptionSuiteMapper $suiteMapper,
		private SettingsService $settingsService,
		private ?\OCA\Keepiq\Db\AttachmentMapper $attachmentMapper = null,
		private ?\OCA\Keepiq\Db\AttachmentGrantMapper $grantMapper = null,
		private ?\OCA\Keepiq\Db\SecretTagMapper $tagMapper = null,
		private ?QuarantinedShareTargetMapper $quarantinedMapper = null,
		private ?\OCA\Keepiq\Db\SecretUrlMapper $urlMapper = null,
	) {
	}//end __construct()

	/**
	 * Collect all server-readable personal data for a user.
	 *
	 * Strictly self-scoped: the userId is the only selector. The encrypted
	 * private-key blob is deliberately excluded from suite records — it is
	 * unreadable to the data subject without the master password they already
	 * hold, and shipping it in an unprotected JSON file only widens the attack
	 * surface. The exclusion is documented inside the returned package.
	 *
	 * @param string $userId The session user
	 *
	 * @return array<string,mixed> The versioned, self-describing metadata document
	 *
	 * @spec openspec/specs/gdpr-compliance/spec.md
	 */
	public function collectMetadata(string $userId): array {
		return [
			'format' => self::FORMAT,
			'version' => self::VERSION,
			'subject' => $userId,
			'generated' => (new DateTime())->format('c'),
			'notes' => self::NOTES,
			...$this->sections(
				userId: $userId,
				ownedSecrets: $this->secretMapper->findAllByOwner(ownerType: 'user', ownerId: $userId)
			),
		];
	}//end collectMetadata()

	/**
	 * The data sections of the metadata document.
	 *
	 * @param string $userId The session user
	 * @param array<int,\OCA\Keepiq\Db\Secret> $ownedSecrets The subject's secrets
	 *
	 * @return array<string,mixed> The sections, by name
	 */
	private function sections(string $userId, array $ownedSecrets): array {
		return [
			'suites' => $this->collectSuites(userId: $userId),
			'sharesGiven' => $this->collectSharesGiven(ownedSecrets: $ownedSecrets),
			'sharesReceived' => $this->collectSharesReceived(userId: $userId),
			'delegations' => $this->collectDelegations(userId: $userId),
			'linkShares' => $this->collectLinkShares(userId: $userId),
			'requests' => $this->collectRequests(userId: $userId),
			'settings' => $this->settingsService->getUserPreferences(userId: $userId),
			'attachments' => $this->collectAttachments(ownedSecrets: $ownedSecrets, userId: $userId),
			'organisation' => $this->collectOrganisation(ownedSecrets: $ownedSecrets, userId: $userId),
		];
	}//end sections()

	/**
	 * The subject's stars, tags and last-used times on their own rows
	 * (vault-favourites-tags-and-last-used), one entry per row that carries
	 * any of them.
	 *
	 * @param array<int,\OCA\Keepiq\Db\Secret> $ownedSecrets The subject's secrets
	 * @param string $userId The subject
	 *
	 * @return list<array{secretId: string, favourite: bool, tags: list<string>, lastUsedAt: string|null, additionalUrls: list<string>}>
	 *
	 * @spec openspec/changes/vault-favourites-tags-and-last-used/specs/vault-list-organisation/spec.md#requirement-tags-per-holder
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function collectOrganisation(array $ownedSecrets, string $userId): array {
		$ids  = array_map(static fn (\OCA\Keepiq\Db\Secret $secret): string => (string)$secret->getId(), $ownedSecrets);
		$tags = $this->tagsOf(secretIds: $ids, userId: $userId);
		$urls = $this->urlsOf(secretIds: $ids);

		$entries = [];
		foreach ($ownedSecrets as $secret) {
			$id    = (string)$secret->getId();
			$entry = [
				'secretId' => $id,
				'favourite' => ($secret->getIsFavourite() === true),
				'tags' => ($tags[$id] ?? []),
				'lastUsedAt' => $secret->getLastUsedAt()?->format('c'),
				'additionalUrls' => ($urls[$id] ?? []),
			];
			if ($this->carriesOrganisation(entry: $entry) === true) {
				$entries[] = $entry;
			}
		}

		return $entries;
	}//end collectOrganisation()

	/**
	 * Whether an organisation entry holds a star, a tag, a last-used time or an extra address.
	 *
	 * @param array{favourite: bool, tags: list<string>, lastUsedAt: string|null, additionalUrls: list<string>} $entry The entry
	 *
	 * @return bool
	 */
	private function carriesOrganisation(array $entry): bool {
		return $entry['favourite'] === true || $entry['tags'] !== [] || $entry['lastUsedAt'] !== null || $entry['additionalUrls'] !== [];
	}//end carriesOrganisation()

	/**
	 * The subject's tags per secret id.
	 *
	 * @param list<string> $secretIds The subject's secrets
	 * @param string       $userId    The subject
	 *
	 * @return array<string,list<string>>
	 */
	private function tagsOf(array $secretIds, string $userId): array {
		if ($this->tagMapper === null || $secretIds === []) {
			return [];
		}

		return $this->tagMapper->findTagsBySecretIds($userId, $secretIds);
	}//end tagsOf()

	/**
	 * The extra website addresses per secret id.
	 *
	 * @param list<string> $secretIds The subject's secrets
	 *
	 * @return array<string,list<string>>
	 *
	 * @spec openspec/specs/website-addresses/spec.md#requirement-a-login-carries-several-website-addresses
	 */
	private function urlsOf(array $secretIds): array {
		if ($this->urlMapper === null || $secretIds === []) {
			return [];
		}

		return $this->urlMapper->findUrlsBySecretIds(secretIds: $secretIds);
	}//end urlsOf()

	/**
	 * Collect attachment records for the subject's own secrets: metadata
	 * (encrypted filename blob, ciphertext size) plus the subject's own
	 * wrapped file keys (encrypted-attachments §3.4). Blob bytes are the
	 * client-assembled half — never produced server-side.
	 *
	 * @param array<int,\OCA\Keepiq\Db\Secret> $ownedSecrets The subject's secrets
	 * @param string $userId The subject
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function collectAttachments(array $ownedSecrets, string $userId): array {
		if ($this->attachmentMapper === null || $this->grantMapper === null) {
			return [];
		}

		$rows = [];
		foreach ($ownedSecrets as $secret) {
			foreach ($this->attachmentRowsOf(secret: $secret, userId: $userId) as $row) {
				$rows[] = $row;
			}
		}

		return $rows;
	}//end collectAttachments()

	/**
	 * The attachment records of one secret, each with the subject's wrapped file key when they hold a grant.
	 *
	 * @param \OCA\Keepiq\Db\Secret $secret The subject's secret
	 * @param string                  $userId The subject
	 *
	 * @return list<array<string,mixed>>
	 */
	private function attachmentRowsOf(\OCA\Keepiq\Db\Secret $secret, string $userId): array {
		$rows = [];
		foreach ($this->attachmentMapper?->findBySourceSecret(sourceSecretId: $secret->getId()) ?? [] as $attachment) {
			$row   = $attachment->jsonSerialize();
			$grant = $this->grantFor(attachmentId: $attachment->getId(), userId: $userId);
			if ($grant !== null) {
				$row['wrappedFileKey'] = $grant->getWrappedFileKey();
			}

			$rows[] = $row;
		}

		return $rows;
	}//end attachmentRowsOf()

	/**
	 * The subject's grant on an attachment.
	 *
	 * @param string $attachmentId The attachment
	 * @param string $userId       The subject
	 *
	 * @return \OCA\Keepiq\Db\AttachmentGrant|null Null when the subject has no grant on the attachment
	 */
	private function grantFor(string $attachmentId, string $userId): ?\OCA\Keepiq\Db\AttachmentGrant {
		try {
			return $this->grantMapper?->findForRecipient(attachmentId: $attachmentId, recipientId: $userId);
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			// No grant for the subject on this attachment.
			return null;
		}
	}//end grantFor()

	/**
	 * Collect suite records with the private-key blob omitted.
	 *
	 * @param string $userId The user ID
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function collectSuites(string $userId): array {
		$rows = [];
		foreach ($this->suiteMapper->findByOwner(ownerType: 'user', ownerId: $userId) as $suite) {
			$rows[] = [
				'id' => $suite->getId(),
				'status' => $suite->getStatus(),
				'certificate' => $suite->getCertificate(),
				'revokedAt' => $suite->getRevokedAt()?->format('c'),
				'revokedReason' => $suite->getRevokedReason(),
				'revokedBy' => $suite->getRevokedBy(),
				'reinstatedAt' => $suite->getReinstatedAt()?->format('c'),
				'reinstatedBy' => $suite->getReinstatedBy(),
				'createdAt' => $suite->getCreatedAt()?->format('c'),
				// The privateKey is deliberately excluded — see package notes.
			];
		}

		return $rows;
	}//end collectSuites()

	/**
	 * Collect the shares the user granted, across all secrets they own,
	 * quarantined rows (GHSA-m5p9-6pw7-pf3g) included and flagged.
	 *
	 * @param array<int,\OCA\Keepiq\Db\Secret> $ownedSecrets The user's secrets
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function collectSharesGiven(array $ownedSecrets): array {
		$rows = [];
		foreach ($ownedSecrets as $secret) {
			$shares = $this->flagged(
				live: $this->shareMapper->findBySourceSecret(sourceSecretId: $secret->getId()),
				quarantined: ($this->quarantinedMapper?->findQuarantinedBySourceSecret(sourceSecretId: $secret->getId()) ?? []),
			);
			foreach ($shares as [$share, $quarantined]) {
				$rows[] = [
					'sourceSecretId' => $share->getSourceSecretId(),
					'targetUserId' => $share->getTargetUserId(),
					'groupShareId' => $share->getGroupShareId(),
					'createdAt' => $share->getCreatedAt()?->format('c'),
					'quarantined' => $quarantined,
				];
			}
		}

		return $rows;
	}//end collectSharesGiven()

	/**
	 * Collect the shares the user received, quarantined rows included and
	 * flagged.
	 *
	 * @param string $userId The user ID
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function collectSharesReceived(string $userId): array {
		$shares = $this->flagged(
			live: $this->shareMapper->findByTargetUser(targetUserId: $userId),
			quarantined: ($this->quarantinedMapper?->findQuarantinedByTargetUser(targetUserId: $userId) ?? []),
		);

		$rows = [];
		foreach ($shares as [$share, $quarantined]) {
			$rows[] = [
				'sourceSecretId' => $share->getSourceSecretId(),
				'recipientCopyId' => $share->getSecretId(),
				'createdAt' => $share->getCreatedAt()?->format('c'),
				'quarantined' => $quarantined,
			];
		}

		return $rows;
	}//end collectSharesReceived()

	/**
	 * Live and quarantined share rows together, each with whether it is
	 * quarantined.
	 *
	 * @param ShareTarget[] $live        The live rows
	 * @param ShareTarget[] $quarantined The quarantined rows
	 *
	 * @return list<array{0:ShareTarget,1:bool}>
	 */
	private function flagged(array $live, array $quarantined): array {
		return array_merge(
			array_map(static fn (ShareTarget $share): array => [$share, false], array_values($live)),
			array_map(static fn (ShareTarget $share): array => [$share, true], array_values($quarantined)),
		);
	}//end flagged()

	/**
	 * Collect the delegations the user granted as original owner.
	 *
	 * @param string $userId The user ID
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function collectDelegations(string $userId): array {
		$rows = [];
		foreach ($this->delegationMapper->findByOriginalOwner(originalOwnerId: $userId) as $delegation) {
			$rows[] = [
				'secretId' => $delegation->getSecretId(),
				'delegatedTo' => $delegation->getDelegatedTo(),
				'isPermanent' => $delegation->getIsPermanent(),
				'delegatedAt' => $delegation->getDelegatedAt()?->format('c'),
			];
		}

		return $rows;
	}//end collectDelegations()

	/**
	 * Collect link-share metadata (no encrypted snapshots) for the links the
	 * user holds or made. `handedOver` marks a link they made that an
	 * ownership transfer handed to someone else.
	 *
	 * @param string $userId The user ID
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/specs/gdpr-compliance/spec.md
	 */
	private function collectLinkShares(string $userId): array {
		$rows = [];
		foreach ($this->linkShareMapper->findHeldOrMadeBy(userId: $userId) as $link) {
			$rows[] = [
				'id' => $link->getId(),
				'secretId' => $link->getSecretId(),
				'usageLimit' => $link->getUsageLimit(),
				'usageCount' => $link->getUsageCount(),
				'createdAt' => $link->getCreatedAt()?->format('c'),
				'expiresAt' => $link->getExpiresAt()?->format('c'),
				'handedOver' => ($link->getCreatedBy() !== $userId),
				// The token + encryptedSecretSnapshot are deliberately omitted.
			];
		}

		return $rows;
	}//end collectLinkShares()

	/**
	 * Collect secret requests the user created.
	 *
	 * @param string $userId The user ID
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function collectRequests(string $userId): array {
		$rows = [];
		foreach ($this->requestMapper->findByCreatedBy(userId: $userId) as $request) {
			$rows[] = [
				'id' => $request->getId(),
				'secretId' => $request->getSecretId(),
				'status' => $request->getStatus(),
				'isReRequest' => $request->getIsReRequest(),
				'createdAt' => $request->getCreatedAt()?->format('c'),
				'fulfilledAt' => $request->getFulfilledAt()?->format('c'),
				// The token + requestedFields content omitted (request token is a secret).
			];
		}

		return $rows;
	}//end collectRequests()
}//end class
