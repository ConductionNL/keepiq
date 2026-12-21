<?php

/**
 * Keepiq Federated Share Service
 *
 * The sending side of federated sharing (sharing-federated-recipients D4):
 *
 * - `create()` stores the ciphertext the owner's browser made for a user of
 *   an outbound partner and has FederatedShareMessenger announce the share
 *   over OCM. The announcement carries the owner's cloud id, the share id
 *   and a fresh shared secret, never the ciphertext; only the secret's hash
 *   is kept here.
 * - `answerPull()` serves `/ocm/keepiq/shares/{id}`: the ciphertext, only to
 *   the signer that is the recipient's partner and presents the shared
 *   secret. Every refusal is null, which the listener turns into the one
 *   unknown answer.
 * - A `totp` or `passkeys` value goes only to a partner that advertised it can store it:
 *   a write for any other is refused, and a pull that does not declare it gets the unknown answer.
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

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Exception\PartnerUpgradeRequiredException;
use OCA\Keepiq\Exception\ShareScanPendingException;
use OCA\Keepiq\Kernel\Contracts\FederatedShareServiceInterface;
use OCA\Keepiq\Service\ShareSave\ShareSaveRefusal;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Outbound federated shares.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) The owner's side of a
 *   federated share joins the secret, the partner allowlist, the share row
 *   and the OCM messenger in one transaction-like step, and answers the
 *   partner's pull from the same row; each refusal is its own exception.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
 */
class FederatedShareService implements FederatedShareServiceInterface {

	/**
	 * Length of a share's shared secret.
	 *
	 * @var int
	 */
	private const SHARED_SECRET_LENGTH = 64;

	/**
	 * Which `totp` and `passkeys` values a partner may get.
	 *
	 * @var FederatedValueFields
	 */
	private readonly FederatedValueFields $valueFields;

	/**
	 * Ends partner shares: one its owner revokes, or all of a secret deleted for good.
	 *
	 * @var PartnerShareRevoker
	 */
	private readonly PartnerShareRevoker $revoker;

	/**
	 * Constructor for FederatedShareService.
	 *
	 * @param FederatedShareMapper $shareMapper Outbound share rows
	 * @param FederatedShareSources $sources The owner's secrets, and whether one to share is a received copy
	 * @param FederationPartnerService $partners The partner allowlist
	 * @param FederationRootService $root Whether this Nextcloud can federate
	 * @param ICloudIdManager $cloudIdManager Cloud id parsing
	 * @param FederatedShareMessenger $messenger OCM messages to the recipient's instance
	 * @param ISecureRandom $random The shared secret
	 * @param FederatedNotificationDelivery $delivery Notifications with retries
	 * @param FederatedShareAuditTrail $audit Identifier-only audit
	 * @param LoggerInterface|null $logger Warns about a pull refused for the value fields it did not declare
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) Constructor DI list, one collaborator per concern.
	 */
	public function __construct(
		private FederatedShareMapper $shareMapper,
		private FederatedShareSources $sources,
		private FederationPartnerService $partners,
		private FederationRootService $root,
		private ICloudIdManager $cloudIdManager,
		private FederatedShareMessenger $messenger,
		private ISecureRandom $random,
		private FederatedNotificationDelivery $delivery,
		private FederatedShareAuditTrail $audit,
		private ?LoggerInterface $logger = null,
	) {
		$this->valueFields = new FederatedValueFields();
		$this->revoker = new PartnerShareRevoker(shareMapper: $shareMapper, delivery: $delivery, audit: $audit, partners: $partners);
	}//end __construct()

	/**
	 * Store the browser-made ciphertext for a federated recipient and announce
	 * the share over OCM.
	 *
	 * @param string $secretId The owner's secret, or the owner's own received copy of it, whose source is then shared
	 * @param string $userId The owner
	 * @param PartnerRecipient $recipient The recipient's cloud ID and the fingerprint of the certificate the browser verified and encrypted for
	 * @param array{key:string,login:?string,additionalFields:?string,totp?:?string,passkeys?:?string} $ciphertext Encrypted for the recipient
	 *
	 * @return FederatedShare
	 *
	 * @throws NotFoundException When the secret is not the user's own
	 * @throws InvalidArgumentException `invalid`, `not_a_partner`, `outbound_disabled`, `unknown_recipient`, `already_shared`,
	 *   `not_shareable` when the secret is a received copy of a secret the user does not own,
	 *   or `copy_fields_mismatch` when its totp or passkeys does not mirror the source's
	 * @throws ShareScanPendingException When the pending quarantine scan cannot judge the row that may name it a copy
	 * @throws PartnerUpgradeRequiredException When it carries a value field the partner has not advertised
	 * @throws RuntimeException `federation_unavailable`, or `delivery_failed` when the partner refused it
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-a-received-copy-is-not-shared-with-a-partner
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-the-new-owner-shares-their-own-copy-with-a-partner
	 */
	public function create(
		string $secretId,
		string $userId,
		PartnerRecipient $recipient,
		array $ciphertext,
	): FederatedShare {
		if ($this->root->isSupported() === false) {
			throw new RuntimeException('federation_unavailable');
		}

		$source = $this->shareableSource(secretId: $secretId, userId: $userId);
		$certFingerprint = $this->assertCiphertext(certFingerprint: $recipient->certFingerprint, ciphertext: $ciphertext);

		$cloud = $this->resolveRecipient(recipient: $recipient);

		$partner = $this->partners->requireOutboundPartner(remote: $cloud->getRemote());

		$this->valueFields->assertPartnerStores(partner: $partner, ciphertext: $ciphertext);
		$this->valueFields->assertMirrorsSource(partner: $partner, source: $source, ciphertext: $ciphertext);
		// A share made from the owner's copy before D3 counts too: they revoke it first.
		$this->assertNotSharedWith(secretIds: array_unique([$source->getId(), $secretId]), recipientCloudId: $cloud->getId());

		$sharedSecret = $this->random->generate(self::SHARED_SECRET_LENGTH, ISecureRandom::CHAR_ALPHANUMERIC);
		$row = $this->newRow(
			ids: [
				'source' => $source->getId(),
				'owner' => $userId,
				'cloud' => $cloud->getId(),
				'partner' => $partner->getId(),
				'fingerprint' => $certFingerprint,
				'secretHash' => hash('sha256', $sharedSecret),
			],
			ciphertext: $ciphertext
		);
		$row = $this->shareMapper->insert(entity: $row);

		if ($this->messenger->announce(row: $row, name: $source->getName(), sharedSecret: $sharedSecret) === false) {
			$this->shareMapper->delete(entity: $row);
			throw new RuntimeException('delivery_failed');
		}

		$this->audit->recordOutbound(eventType: AuditEventTypes::FEDERATED_SHARE_SENT, row: $row, actorId: $userId);

		return $row;
	}//end create()

	/**
	 * The secret a partner share hangs off: the owner's secret, or the source of their own copy.
	 *
	 * @param string $secretId The owner's secret or copy
	 * @param string $userId The owner
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When the secret is not the user's own
	 */
	private function shareableSource(string $secretId, string $userId): Secret {
		$secret = $this->ownedSecret(secretId: $secretId, userId: $userId);
		// The new owner of a secret shares it through their own copy: the partner share goes on the source.
		$source = ($this->sources->ownedSourceOf(copy: $secret, userId: $userId) ?? $secret);
		// A read-only or restricted copy never leaves (task 3.4).
		$source->assertOnwardShareable();
		// Nor does a full one: partner shares hang off the original, which only its owner's save writes.
		$this->sources->assertNotReceivedCopy(source: $source);
		return $source;
	}//end shareableSource()

	/**
	 * Resolve the recipient's cloud ID.
	 *
	 * @param PartnerRecipient $recipient The recipient
	 *
	 * @return ICloudId
	 *
	 * @throws InvalidArgumentException `unknown_recipient` when it does not parse
	 */
	private function resolveRecipient(PartnerRecipient $recipient): ICloudId {
		try {
			return $this->cloudIdManager->resolveCloudId($recipient->cloudId);
		} catch (InvalidArgumentException) {
			throw new InvalidArgumentException('unknown_recipient');
		}
	}//end resolveRecipient()

	/**
	 * A new active share row carrying the browser-made ciphertext.
	 *
	 * @param array{source: string, owner: string, cloud: string, partner: string, fingerprint: string, secretHash: string} $ids Who and what it joins
	 * @param array{key:string,login:?string,additionalFields:?string,totp?:?string,passkeys?:?string} $ciphertext Encrypted for the recipient
	 *
	 * @return FederatedShare
	 */
	private function newRow(array $ids, array $ciphertext): FederatedShare {
		$row = new FederatedShare();
		$row->setId(Uuid::uuid4()->toString());
		$row->setSourceSecretId($ids['source']);
		$row->setOwnerId($ids['owner']);
		$row->setRecipientCloudId($ids['cloud']);
		$row->setPartnerId($ids['partner']);
		$row->setRecipientCertFingerprint($ids['fingerprint']);
		$row->setSharedSecretHash($ids['secretHash']);
		$row->setStatus(FederatedShare::STATUS_ACTIVE);
		$row->setNotifyAttempts(0);
		$row->setCreatedAt(new DateTime());
		$row->setUpdatedAt($row->getCreatedAt());
		return $this->withCiphertext(row: $row, ciphertext: $ciphertext);
	}//end newRow()

	/**
	 * Set the browser-made ciphertext on a share row.
	 *
	 * @param FederatedShare $row The row
	 * @param array{key:string,login:?string,additionalFields:?string,totp?:?string,passkeys?:?string} $ciphertext Encrypted for the recipient
	 *
	 * @return FederatedShare The same row
	 */
	private function withCiphertext(FederatedShare $row, array $ciphertext): FederatedShare {
		$row->setKey($ciphertext['key']);
		$row->setLogin($ciphertext['login'] ?? null);
		$row->setAdditionalFields($ciphertext['additionalFields'] ?? null);
		$row->setTotp($this->valueFields->blob(value: $ciphertext['totp'] ?? null));
		$row->setPasskeys($this->valueFields->blob(value: $ciphertext['passkeys'] ?? null));
		return $row;
	}//end withCiphertext()

	/**
	 * Store a share's new ciphertext and queue the SHARE_UPDATED notification
	 * on the row itself. A share-save calls this inside its transaction and
	 * sends after the commit; should that send never happen, the retry job
	 * finds the row once the first send's lease from `$savedAt` is over.
	 *
	 * A `totp` or `passkeys` key that is absent, as from a client that does not know it, keeps the stored value
	 * while the certificate fingerprint is unchanged and clears it otherwise; a null one clears it.
	 *
	 * @param FederatedShare $row The live share, already checked to be the caller's
	 * @param string $certFingerprint SHA-256 of the certificate the browser verified now
	 * @param array{key:string,login:?string,additionalFields:?string,totp?:?string,passkeys?:?string} $ciphertext Encrypted for the recipient
	 * @param PartnerWrite $write The save's version, which the share gets unless it already had it, and for a
	 *                            share-save the owner's patch and the head's kept fields it must mirror
	 *
	 * @return FederatedShare
	 *
	 * @throws InvalidArgumentException `invalid`
	 * @throws PartnerUpgradeRequiredException When it carries a value field the partner has not advertised; nothing is written
	 * @throws ShareSaveRefusal `copy_fields_mismatch` when it does not mirror the patch's new fields, or a kept field
	 *   of the head, for a partner that stores them
	 * @throws NotFoundException When the share stopped being active meanwhile or its partner is gone
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-password-change-reaches-bob
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-partner-copies-change-only-with-the-owners-share-save
	 */
	public function writeCiphertext(FederatedShare $row, string $certFingerprint, array $ciphertext, PartnerWrite $write): FederatedShare {
		$certFingerprint = $this->assertCiphertext(certFingerprint: $certFingerprint, ciphertext: $ciphertext);
		$this->valueFields->assertShareStores(row: $row, ciphertext: $ciphertext, partners: $this->partners, write: $write);

		$same = $certFingerprint === $row->getRecipientCertFingerprint();
		$row->setRecipientCertFingerprint($certFingerprint);
		$row->setKey($ciphertext['key']);
		$row->setLogin($ciphertext['login'] ?? null);
		$row->setAdditionalFields($ciphertext['additionalFields'] ?? null);
		$row->setTotp(
			$this->valueFields->next(ciphertext: $ciphertext, field: 'totp', stored: $row->getTotp(), sameCertificate: $same)
		);
		$row->setPasskeys(
			$this->valueFields->next(ciphertext: $ciphertext, field: 'passkeys', stored: $row->getPasskeys(), sameCertificate: $same)
		);
		$row->stamp(now: $write->savedAt);
		$row->setPendingNotification(FederatedNotificationDelivery::SHARE_UPDATED);
		$row->setNotifyAttempts(0);
		$row->setNextNotifyAt($this->delivery->leaseFrom(queuedAt: $write->savedAt));
		// A revoke whose SHARE_UNSHARED is still pending must keep it.
		if ($this->shareMapper->updateIfActive(share: $row) === 0) {
			throw new NotFoundException(message: 'Share not found');
		}

		$this->audit->recordOutbound(
			eventType: AuditEventTypes::FEDERATED_SHARE_UPDATED,
			row: $row,
			actorId: $row->getOwnerId()
		);

		return $row;
	}//end writeCiphertext()

	/**
	 * Make a suspended share live with a value encrypted now (sharing-atomic-share-save 3.4). Call it inside the
	 * transaction that holds the source's row lock. A revoke or a decline that landed meanwhile wins: the share is
	 * then not found. The recipient is told by the caller after the commit; the row carries `SHARE_UPDATED`.
	 *
	 * @param FederatedShare $row The owner's suspended share
	 * @param string $certFingerprint SHA-256 of the certificate the browser verified now
	 * @param array{key:string,login:?string,additionalFields:?string,totp?:?string,passkeys?:?string} $ciphertext Encrypted for the recipient
	 * @param DateTime $savedAt The source's current version
	 *
	 * @return FederatedShare
	 *
	 * @throws NotFoundException When it stopped being suspended meanwhile or its partner is gone
	 * @throws InvalidArgumentException `invalid`
	 * @throws PartnerUpgradeRequiredException When it carries a value field the partner has not advertised
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-the-owner-resumes-a-suspended-partner-share
	 */
	public function resumeSuspended(FederatedShare $row, string $certFingerprint, array $ciphertext, DateTime $savedAt): FederatedShare {
		$row->setStatus(FederatedShare::STATUS_ACTIVE);
		$row->stamp(now: new DateTime());
		if ($this->shareMapper->updateIfStatus(
			share: $row,
			status: FederatedShare::STATUS_SUSPENDED,
			ending: FederatedNotificationDelivery::SHARE_UNSHARED
		) === 0
		) {
			throw new NotFoundException(message: 'Share not found');
		}

		$row = $this->writeCiphertext(row: $row, certFingerprint: $certFingerprint, ciphertext: $ciphertext, write: new PartnerWrite(savedAt: $savedAt));
		$this->audit->recordOutbound(eventType: AuditEventTypes::FEDERATED_SHARE_RESUMED, row: $row, actorId: $row->getOwnerId());

		return $row;
	}//end resumeSuspended()

	/**
	 * Refuse a fingerprint that is no SHA-256 hex or a ciphertext without a key.
	 *
	 * @param string $certFingerprint The fingerprint as the browser sent it
	 * @param array<string,mixed> $ciphertext The ciphertext
	 *
	 * @return string The fingerprint, lowercased
	 *
	 * @throws InvalidArgumentException `invalid`
	 */
	private function assertCiphertext(string $certFingerprint, array $ciphertext): string {
		$certFingerprint = strtolower(trim($certFingerprint));
		if (preg_match('/^[0-9a-f]{64}$/', $certFingerprint) !== 1 || ($ciphertext['key'] ?? '') === '') {
			throw new InvalidArgumentException('invalid');
		}

		return $certFingerprint;
	}//end assertCiphertext()

	/**
	 * Tell every live federated recipient of a secret that its plain name or
	 * URL changed (task 4.5): their server pulls again and the copy follows.
	 * No new ciphertext is needed, because the pull reads the name and URL
	 * from the source. One notification per recipient.
	 *
	 * @param string $secretId The owner's secret
	 * @param string $userId The owner, for the audit
	 *
	 * @return int How many recipients were told
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-new-name-reaches-bob
	 */
	public function detailsChanged(string $secretId, string $userId): int {
		$count = 0;
		foreach ($this->shareMapper->findBySourceSecret(sourceSecretId: $secretId) as $row) {
			if ($row->getStatus() !== FederatedShare::STATUS_ACTIVE || $row->getOwnerId() !== $userId) {
				continue;
			}

			$row->stamp(now: new DateTime());
			$this->audit->recordOutbound(eventType: AuditEventTypes::FEDERATED_SHARE_UPDATED, row: $row, actorId: $userId);
			$this->delivery->deliver(row: $row, type: FederatedNotificationDelivery::SHARE_UPDATED);
			$count++;
		}

		return $count;
	}//end detailsChanged()

	/**
	 * Revoke a share: nothing is served any more, and the recipient's
	 * instance is told to delete its copy (task 4.2). The row goes once that
	 * notification arrives.
	 * A failed notification is tried up to 6 times in all while the secret exists, after which the owner sees the share failed.
	 * Once the secret is deleted for good it is tried for 30 days, but a refusal (a 4xx other than 429) from the 6th try on drops the share.
	 * A partner removed meanwhile is not told: the retry job drops the share unsent.
	 *
	 * @param string $shareId The federated share
	 * @param string $userId The owner
	 *
	 * @return void
	 *
	 * @throws NotFoundException When it is not the user's share
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-revocation-removes-bobs-copy
	 */
	public function revoke(string $shareId, string $userId): void {
		$this->revoker->revoke(row: $this->ownedShare(shareId: $shareId, userId: $userId), actorId: $userId);
	}//end revoke()

	/**
	 * Suspend a share whose recipient certificate no longer verifies in the
	 * owner's browser (task 4.2): nothing is served until the owner revokes
	 * it or shares again.
	 *
	 * @param string $shareId The federated share
	 * @param string $userId The owner
	 * @param string $reason Why, as the browser reports it
	 *
	 * @return FederatedShare
	 *
	 * @throws NotFoundException When it is not the user's live share
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-partner-copies-change-only-with-the-owners-share-save
	 */
	public function suspend(string $shareId, string $userId, string $reason): FederatedShare {
		$row = $this->ownedShare(shareId: $shareId, userId: $userId);

		return $this->suspendRow(row: $row, actorId: $userId, reason: $reason);
	}//end suspend()

	/**
	 * Suspend every share to users of a partner that was removed (task 4.2).
	 *
	 * @param string $partnerId The removed partner
	 *
	 * @return int How many shares were suspended
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
	 */
	public function suspendForPartner(string $partnerId): int {
		$count = 0;
		foreach ($this->shareMapper->findByPartner(partnerId: $partnerId) as $row) {
			try {
				$this->suspendRow(row: $row, actorId: null, reason: 'partner_removed');
				$count++;
			} catch (NotFoundException) {
				// Not active: revoked, suspended or failed.
			}
		}

		return $count;
	}//end suspendForPartner()

	/**
	 * Suspend one row and record it.
	 *
	 * @param FederatedShare $row The share
	 * @param string|null $actorId The owner, or null for the system
	 * @param string $reason Why
	 *
	 * @return FederatedShare
	 *
	 * @throws NotFoundException When the share is no longer active
	 */
	private function suspendRow(FederatedShare $row, ?string $actorId, string $reason): FederatedShare {
		$reason = (string)preg_replace('/[^a-z_]/', '', strtolower($reason));
		if ($reason === '') {
			$reason = 'unverified';
		}
		$row->setStatus(FederatedShare::STATUS_SUSPENDED);
		// Nothing is served any more: drop a queued update. Only a send that
		// is under way already can still deliver it once.
		$row->setPendingNotification(null);
		$row->setNotifyAttempts(0);
		$row->setNextNotifyAt(null);
		$row->stamp(now: new DateTime());
		// A revoke that landed meanwhile keeps its status and pending unshare.
		if ($this->shareMapper->updateIfActive(share: $row) === 0) {
			throw new NotFoundException(message: 'Share not found');
		}

		$this->audit->recordOutbound(
			eventType: AuditEventTypes::FEDERATED_SHARE_SUSPENDED,
			row: $row,
			actorId: $actorId,
			extra: ['reason' => mb_substr($reason, 0, 32)],
		);

		return $row;
	}//end suspendRow()

	/**
	 * The user's own outbound share, or not found.
	 *
	 * @param string $shareId The share
	 * @param string $userId The owner
	 *
	 * @return FederatedShare
	 *
	 * @throws NotFoundException
	 */
	private function ownedShare(string $shareId, string $userId): FederatedShare {
		try {
			$row = $this->shareMapper->findById(id: $shareId);
		} catch (DoesNotExistException) {
			throw new NotFoundException(message: 'Share not found');
		}

		if ($row->getOwnerId() !== $userId) {
			throw new NotFoundException(message: 'Share not found');
		}

		return $row;
	}//end ownedShare()

	/**
	 * Refuse a second live share to the same recipient. After a suspended,
	 * failed or revoked one the owner shares again, as the share list tells
	 * them to. The owner sharing through their own copy is checked on the
	 * source and on that copy, whose list shows both.
	 *
	 * @param array<array-key,string> $secretIds The owner's secret, and the owner's copy it was shared through
	 * @param string $recipientCloudId The recipient
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException `already_shared`
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-the-new-owner-shares-their-own-copy-with-a-partner
	 */
	private function assertNotSharedWith(array $secretIds, string $recipientCloudId): void {
		$shares = array_map(fn (string $id): array => $this->shareMapper->findBySourceSecret(sourceSecretId: $id), $secretIds);
		foreach (array_merge(...array_values($shares)) as $existing) {
			if ($existing->getRecipientCloudId() === $recipientCloudId
				&& $existing->getStatus() === FederatedShare::STATUS_ACTIVE
			) {
				throw new InvalidArgumentException('already_shared');
			}
		}
	}//end assertNotSharedWith()

	/**
	 * The federated shares of one of the user's own secrets. For the user's own received copy of a secret they own,
	 * the source's shares, which create() makes from that copy, come first, followed by those made from the copy
	 * before such shares were refused, which the user revokes from here.
	 *
	 * @param string $secretId The owner's secret
	 * @param string $userId The owner
	 *
	 * @return FederatedShare[]
	 *
	 * @throws NotFoundException When the secret is not the user's own
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-the-new-owner-shares-their-own-copy-with-a-partner
	 */
	public function listForSecret(string $secretId, string $userId): array {
		$secret = $this->ownedSecret(secretId: $secretId, userId: $userId);
		$source = ($this->sources->ownedSourceOf(copy: $secret, userId: $userId) ?? $secret);
		$ids = array_unique([$source->getId(), $secretId]);

		return array_merge(
			...array_map(fn (string $id): array => $this->shareMapper->findBySourceSecret(sourceSecretId: $id), $ids)
		);
	}//end listForSecret()

	/**
	 * Answer the recipient server's pull of `/ocm/keepiq/shares/{id}`, or null
	 * for the unknown answer.
	 *
	 * @param string|null $signer The verified signer, null when unsigned
	 * @param string $shareId The share id from the path
	 * @param array<array-key,mixed> $payload The request payload, `{sharedSecret}`
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-bobs-share-follows-the-secret-to-a-new-owner
	 */
	public function answerPull(?string $signer, string $shareId, array $payload): ?array {
		$sharedSecret = $payload['sharedSecret'] ?? null;
		if ($signer === null || is_string($sharedSecret) === false || $sharedSecret === '') {
			return null;
		}

		try {
			$row = $this->shareMapper->findById(id: $shareId);
			$source = $this->sources->find(secretId: $row->getSourceSecretId());
		} catch (DoesNotExistException) {
			return null;
		}

		// The signer must be the recipient's own partner, still allowed to
		// receive from here, and the share must be live.
		$partner = $this->partners->outboundPartnerForRemote(remote: $signer);
		if ($partner === null || $partner->getId() !== $row->getPartnerId()
			|| hash_equals($row->getSharedSecretHash(), hash('sha256', $sharedSecret)) === false
			|| $this->isServable(row: $row, source: $source, partner: $partner, payload: $payload) === false
		) {
			return null;
		}

		return $this->pullBody(row: $row, source: $source) + $this->sourceFields(source: $source);
	}//end answerPull()

	/**
	 * The share's own fields as the recipient server's pull receives them.
	 *
	 * @param FederatedShare $row    The share
	 * @param Secret         $source The secret it is of
	 *
	 * @return array<string,mixed>
	 */
	private function pullBody(FederatedShare $row, Secret $source): array {
		return [
			'shareId' => $row->getId(),
			'ownerCloudId' => $this->cloudIdManager->getCloudId($row->getOwnerId(), null)->getId(),
			'recipientCloudId' => $row->getRecipientCloudId(),
			'recipientCertFingerprint' => $row->getRecipientCertFingerprint(),
			'key' => $row->getKey(),
			'login' => $row->getLogin(),
			'additionalFields' => $row->getAdditionalFields(),
			'totp' => $row->getTotp(),
			'passkeys' => $row->getPasskeys(),
			'updatedAt' => $row->getUpdatedAt()?->format(DATE_ATOM),
		];
	}//end pullBody()

	/**
	 * The source secret's own fields in a pull answer.
	 *
	 * @param Secret $source The secret the share is of
	 *
	 * @return array<string,mixed>
	 */
	private function sourceFields(Secret $source): array {
		return [
			'name' => $source->getName(),
			'url' => $source->getUrl(),
			'typeId' => $source->getTypeId(),
		];
	}//end sourceFields()

	/**
	 * Whether a share may be served to this pull: it is active and belongs to its secret's owner, as one that an
	 * ownership transfer left with the previous owner is not served, and the pull declared every value field it holds.
	 * An older Keepiq declares none and would build a copy without them; that refusal alone is logged, as answerPull()
	 * checks it last.
	 *
	 * @param FederatedShare $row The share
	 * @param Secret $source The secret it is of
	 * @param FederationPartner $partner The pulling partner
	 * @param array<array-key,mixed> $payload The pull request
	 *
	 * @return bool
	 */
	private function isServable(FederatedShare $row, Secret $source, FederationPartner $partner, array $payload): bool {
		return $row->getStatus() === FederatedShare::STATUS_ACTIVE && $row->getOwnerId() === $source->getOwnerId()
			&& $this->valueFields->servable(row: $row, payload: $payload, logger: $this->logger, partner: $partner->getBaseUrl()) === true;
	}//end isServable()

	/**
	 * The user's own secret, or not found.
	 *
	 * @param string $secretId The secret
	 * @param string $userId The user
	 *
	 * @return Secret
	 *
	 * @throws NotFoundException When it does not exist or is someone else's
	 */
	private function ownedSecret(string $secretId, string $userId): Secret {
		try {
			$secret = $this->sources->find(secretId: $secretId);
		} catch (DoesNotExistException) {
			throw new NotFoundException(message: 'Secret not found');
		}

		if ($secret->getOwnerType() !== 'user' || $secret->getOwnerId() !== $userId) {
			throw new NotFoundException(message: 'Secret not found');
		}

		return $secret;
	}//end ownedSecret()
}//end class
