<?php

/**
 * Keepiq Secret Federation Provider
 *
 * The OCM provider for resource type `keepiq-secret`
 * (sharing-federated-recipients D4). Nextcloud's cloud_federation_api hands
 * it every incoming share and notification of that type; the checks live in
 * the services it delegates to.
 *
 * @category Federation
 * @package  OCA\Keepiq\Federation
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

namespace OCA\Keepiq\Federation;

use OCA\Keepiq\Kernel\Contracts\FederatedCopyDeclineServiceInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedDeclineReceiverInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedRemoteChangeServiceInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedShareReceiverInterface;
use OCA\Keepiq\Kernel\Contracts\FederatedShareServiceInterface;
use OCA\Keepiq\Service\PartnerRootRenewalService;
use OCA\Keepiq\Service\RootRenewalNoticeDelivery;
use OCP\Federation\ICloudFederationShare;
use OCP\Federation\ISignedCloudFederationProvider;

/**
 * Receives Keepiq secrets shared from partner instances.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
 */
class KeepiqSecretFederationProvider implements ISignedCloudFederationProvider {
	/**
	 * Constructor for KeepiqSecretFederationProvider.
	 *
	 * @param FederatedShareReceiverInterface $receiver Takes incoming shares in
	 * @param FederatedRemoteChangeServiceInterface $remoteChanges Applies updates and revocations
	 * @param FederatedDeclineReceiverInterface|null $declines The owner's side of a recipient deleting their copy
	 * @param PartnerRootRenewalService|null $renewals Takes a partner's root renewal notice
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only; no behaviour.
	 */
	public function __construct(
		private FederatedShareReceiverInterface $receiver,
		private FederatedRemoteChangeServiceInterface $remoteChanges,
		private ?FederatedDeclineReceiverInterface $declines = null,
		private ?PartnerRootRenewalService $renewals = null,
	) {
	}//end __construct()

	/**
	 * The resource type this provider handles.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 */
	public function getShareType() {
		return FederatedShareServiceInterface::RESOURCE_TYPE;
	}//end getShareType()

	/**
	 * Store an incoming share as pending, or refuse it.
	 *
	 * @param ICloudFederationShare $share The share
	 *
	 * @return string The local inbound share id
	 *
	 * @throws \OCP\Federation\Exceptions\ProviderCouldNotAddShareException When refused
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-non-partner-cannot-deliver
	 */
	public function shareReceived(ICloudFederationShare $share) {
		return $this->receiver->receive(share: $share);
	}//end shareReceived()

	/**
	 * Handle a notification about a share.
	 *
	 * @param string $notificationType The notification type
	 * @param string $providerId The share id on the sender
	 * @param array<array-key,mixed> $notification The payload
	 *
	 * @return array<array-key,string> Nothing is sent back: always an empty array.
	 *
	 * @throws \OCP\Share\Exceptions\ShareNotFound For every refusal
	 * @throws \OCA\Keepiq\Exception\PartnerUnreachableException When a root renewal notice cannot be checked yet;
	 *   Nextcloud answers it with 400 without throttling, so the sender retries
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-bob-restores-his-copy
	 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#requirement-an-announced-renewal-is-offered-to-administrators-after-its-signature-checks-out
	 */
	public function notificationReceived(string $notificationType, string $providerId, array $notification) {
		// A partner renewed its root: tied to no share, it only starts the check of its announcement.
		if ($notificationType === RootRenewalNoticeDelivery::ROOT_RENEWED && $this->renewals !== null) {
			$this->renewals->noticeReceived(payload: $notification);
			return [];
		}

		$declineAnswer = $this->declineAnswer(type: $notificationType, share: ['providerId' => $providerId, 'notification' => $notification]);
		if ($declineAnswer !== null) {
			return $declineAnswer;
		}

		return $this->remoteChanges->handle(type: $notificationType, providerId: $providerId, notification: $notification);
	}//end notificationReceived()

	/**
	 * The owner's answer to a recipient declining or restoring its copy, or null for any other notification.
	 *
	 * @param string                                                  $type  The notification type
	 * @param array{providerId: string, notification: array<string, mixed>} $share The share's provider id and the notification payload
	 *
	 * @return array<array-key, mixed>|null The answer, or null when this is not a decline or accept
	 */
	private function declineAnswer(string $type, array $share): array|null {
		if ($this->declines === null) {
			return null;
		}

		return match ($type) {
			// The recipient removed their copy: the owner's side (task 4.4).
			FederatedCopyDeclineServiceInterface::SHARE_DECLINED => $this->declines->handle(
				providerId: $share['providerId'],
				notification: $share['notification']
			),
			// The recipient restored a declined copy and takes the share back.
			FederatedCopyDeclineServiceInterface::SHARE_ACCEPTED => $this->declines->resume(
				providerId: $share['providerId'],
				notification: $share['notification']
			),
			default => null,
		};
	}//end declineAnswer()

	/**
	 * Whose signature a notification carries: the sender of the share the
	 * presented hash belongs to (an update or unshare from the owner), else
	 * the recipient of the share the presented secret belongs to (a decline
	 * from the recipient, task 4.4). A root renewal notice presents a fixed
	 * value that matches no share and is signed by the listed partner it
	 * names. Nextcloud 35 verifies a notification's signature against it;
	 * without it no RFC 9421 signed notification can be read.
	 *
	 * @param string $sharedSecret What the notification presents (the secret's SHA-256, or the secret in a decline)
	 * @param array<array-key,mixed> $payload The notification, with `providerId`
	 *
	 * @return string The other side's cloud id, or '' when no share matches
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
	 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#requirement-an-announced-renewal-is-offered-to-administrators-after-its-signature-checks-out
	 */
	public function getFederationIdFromSharedSecret(string $sharedSecret, array $payload): string {
		if ($sharedSecret === RootRenewalNoticeDelivery::NOTICE_ID && $this->renewals !== null) {
			return $this->renewals->noticeIdentity(payload: $payload);
		}

		$sender = $this->remoteChanges->senderOf(presented: $sharedSecret, notification: $payload);
		if ($sender !== '' || $this->declines === null) {
			return $sender;
		}

		return $this->declines->recipientOf(presented: $sharedSecret, notification: $payload);
	}//end getFederationIdFromSharedSecret()

	/**
	 * Keepiq shares go to users only.
	 *
	 * @return string[]
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-federated-shares-carry-only-browser-made-ciphertext
	 */
	public function getSupportedShareTypes() {
		return ['user'];
	}//end getSupportedShareTypes()
}//end class
