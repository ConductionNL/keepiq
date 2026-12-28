<?php

/**
 * Keepiq Federated Share Receiver
 *
 * Takes the OCM shares of type `keepiq-secret` that Nextcloud's
 * cloud_federation_api hands to KeepiqSecretFederationProvider
 * (sharing-federated-recipients D4). A share is stored as pending only when
 * the verified signer of the request is an inbound partner, the owner's
 * cloud id names that same instance, and the recipient is a local user who
 * opted in to receiving. The user is notified. Anything else is refused with
 * one answer and nothing is stored.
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
use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederatedInboundMapper;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\FederatedShareReceiverInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Federation\Exceptions\ProviderCouldNotAddShareException;
use OCP\Federation\ICloudFederationShare;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\ICrypto;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Incoming OCM shares of Keepiq secrets.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Taking a share in is one
 *   decision over Nextcloud's signer, cloud ids, users, preferences and
 *   crypto, plus the row it stores and the refusal it throws; splitting the
 *   checks apart would spread one security decision over several classes.
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-non-partner-cannot-deliver
 */
class FederatedShareReceiver implements FederatedShareReceiverInterface {
	/**
	 * The one refusal every rejected share gets, so a sender learns nothing
	 * about which check failed.
	 *
	 * @var string
	 */
	public const REFUSAL = 'Share refused';

	/**
	 * Constructor for FederatedShareReceiver.
	 *
	 * @param FederatedInboundMapper $inboundMapper Inbound share rows
	 * @param FederationPartnerService $partners The partner allowlist
	 * @param IOCMDiscoveryService $ocmDiscovery The verified signer of the request
	 * @param CloudIdHost $cloudIdHost The host of the owner's cloud id
	 * @param IUserManager $userManager Local users
	 * @param IConfig $config The receive preference
	 * @param ICrypto $crypto Keeps the shared secret
	 * @param NotificationService $notifications Tells the recipient
	 * @param FederatedShareAuditTrail $audit Identifier-only audit
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		private FederatedInboundMapper $inboundMapper,
		private FederationPartnerService $partners,
		private IOCMDiscoveryService $ocmDiscovery,
		private CloudIdHost $cloudIdHost,
		private IUserManager $userManager,
		private IConfig $config,
		private ICrypto $crypto,
		private NotificationService $notifications,
		private FederatedShareAuditTrail $audit,
	) {
	}//end __construct()

	/**
	 * Store an announced share as pending and notify the recipient.
	 *
	 * @param ICloudFederationShare $share The OCM share; shareWith is the local uid
	 *
	 * @return string The inbound share id
	 *
	 * @throws ProviderCouldNotAddShareException When the share is refused
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-non-partner-cannot-deliver
	 */
	public function receive(ICloudFederationShare $share): string {
		$partner = $this->senderPartner(owner: (string)$share->getOwner());
		if ($partner === null || $this->refused(share: $share, partner: $partner) === true) {
			throw new ProviderCouldNotAddShareException(self::REFUSAL, '', 403);
		}

		$row = $this->pendingRow(share: $share, partner: $partner);
		$this->inboundMapper->insert(entity: $row);
		$this->audit->recordInbound(eventType: AuditEventTypes::FEDERATED_SHARE_RECEIVED, row: $row, actorId: null);

		$this->notifications->notify(
			subject: 'federated_share_received',
			recipientId: $row->getRecipientUid(),
			params: ['shared_by' => $row->getSenderCloudId(), 'secret_name' => $row->getName()],
			objectType: 'federated_inbound',
			objectId: $row->getId(),
		);

		return $row->getId();
	}//end receive()

	/**
	 * Whether an announced share from a known partner must be refused.
	 *
	 * @param ICloudFederationShare $share   The OCM share
	 * @param FederationPartner     $partner The verified sending partner
	 *
	 * @return bool
	 */
	private function refused(ICloudFederationShare $share, FederationPartner $partner): bool {
		return $this->malformed(share: $share) === true
			|| $this->mayReceive(userId: (string)$share->getShareWith()) === false
			|| $this->known(partner: $partner, remoteShareId: (string)$share->getProviderId()) === true;
	}//end refused()

	/**
	 * Whether the share is not a user share of this app's resource, or lacks an id or secret.
	 *
	 * @param ICloudFederationShare $share The OCM share
	 *
	 * @return bool
	 */
	private function malformed(ICloudFederationShare $share): bool {
		return $share->getResourceType() !== FederatedShareService::RESOURCE_TYPE
			|| $share->getShareType() !== 'user'
			|| (string)$share->getProviderId() === '' || (string)$share->getShareSecret() === '';
	}//end malformed()

	/**
	 * The pending inbound row for an accepted share.
	 *
	 * @param ICloudFederationShare $share   The OCM share
	 * @param FederationPartner     $partner The verified sending partner
	 *
	 * @return FederatedInbound
	 */
	private function pendingRow(ICloudFederationShare $share, FederationPartner $partner): FederatedInbound {
		$now = new DateTime();
		$row = new FederatedInbound();
		$row->setId(Uuid::uuid4()->toString());
		$row->setRecipientUid((string)$share->getShareWith());
		$row->setSenderCloudId((string)$share->getOwner());
		$row->setPartnerId($partner->getId());
		$row->setRemoteShareId((string)$share->getProviderId());
		$row->setName(mb_substr((string)$share->getResourceName(), 0, 255));
		$row->setSharedSecretEnc($this->crypto->encrypt((string)$share->getShareSecret()));
		$row->setStatus(FederatedInbound::STATUS_PENDING);
		$row->setReceivedAt($now);
		$row->setUpdatedAt($now);
		return $row;
	}//end pendingRow()

	/**
	 * The partner a share comes from: the verified signer of this request
	 * must be an inbound partner, and the owner's cloud id must name that
	 * same instance. Null for an unsigned or badly signed request.
	 *
	 * @param string $owner The owner's cloud id from the share
	 *
	 * @return FederationPartner|null
	 */
	private function senderPartner(string $owner): FederationPartner|null {
		$read = $this->readSignedOwner(owner: $owner);
		if ($read === null) {
			return null;
		}

		// A partner's host is a non-null string, so an owner without a host (null) never matches.
		$partner = $this->partners->inboundPartnerForSigner(signer: $read['signed']->getOrigin());
		if ($partner === null || $read['host'] !== $partner->getHost()) {
			return null;
		}

		return $partner;
	}//end senderPartner()

	/**
	 * The verified signature of this request and the owner's host, or null for an unsigned or unreadable one.
	 *
	 * @param string $owner The owner's cloud id from the share
	 *
	 * @return array{signed:object,host:string|null}|null
	 */
	private function readSignedOwner(string $owner): ?array {
		try {
			// The owner's address names whose signature this is; Nextcloud 35
			// cannot verify an RFC 9421 signature without it.
			$signed = $this->ocmDiscovery->getIncomingSignedRequest($owner);
			$ownerHost = $this->cloudIdHost->hostOf(cloudId: $owner);
		} catch (Throwable) {
			return null;
		}

		if ($signed === null) {
			return null;
		}

		return ['signed' => $signed, 'host' => $ownerHost];
	}//end readSignedOwner()

	/**
	 * Whether a local user exists and opted in to receiving.
	 *
	 * @param string $userId The local uid
	 *
	 * @return bool
	 */
	private function mayReceive(string $userId): bool {
		return $userId !== ''
			&& $this->userManager->userExists($userId) === true
			&& $this->config->getUserValue(
				$userId,
				AppIdentity::APP_ID,
				FederatedCertificateService::RECEIVE_PREFERENCE,
				'0'
			) === '1';
	}//end mayReceive()

	/**
	 * Whether this partner already announced a share under that id.
	 *
	 * @param FederationPartner $partner The sending partner
	 * @param string $remoteShareId The share id on the sender
	 *
	 * @return bool
	 */
	private function known(FederationPartner $partner, string $remoteShareId): bool {
		try {
			$this->inboundMapper->findByRemote(partnerId: $partner->getId(), remoteShareId: $remoteShareId);
			return true;
		} catch (DoesNotExistException) {
			return false;
		}
	}//end known()
}//end class
