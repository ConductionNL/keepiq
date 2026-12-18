<?php

/**
 * Keepiq Partner Share Adoption
 *
 * A partner that is removed and added again gets a new id, while the shares to and from its users still name the
 * removed record; every check that compares the share's partner with the signer's partner then refuses them
 * ("Share not found"). When a partner is added, the shares whose partner no longer exists and whose remote is on
 * that partner's host are pointed at it. A suspended share stays suspended: its owner still resumes it.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\FederatedInboundMapper;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCP\Federation\ICloudIdManager;

/**
 * Hands the shares of a removed partner to the same organisation once it is a partner again.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-owner-updates-reach-the-remote-copy-and-revocation-removes-it
 */
class PartnerShareAdoption {
	/**
	 * Constructor.
	 *
	 * @param FederationPartnerMapper $partnerMapper The partners
	 * @param FederatedShareMapper $shareMapper Shares from users here
	 * @param FederatedInboundMapper $inboundMapper Shares to users here
	 * @param FederationPartnerService $partners For the host of a cloud id's remote
	 * @param ICloudIdManager $cloudIdManager Splits a cloud id as the share's partner was chosen
	 */
	public function __construct(
		private FederationPartnerMapper $partnerMapper,
		private FederatedShareMapper $shareMapper,
		private FederatedInboundMapper $inboundMapper,
		private FederationPartnerService $partners,
		private ICloudIdManager $cloudIdManager,
	) {
	}//end __construct()

	/**
	 * Point every share without a partner whose remote is on the added partner's host at that partner.
	 *
	 * @param FederationPartner $partner The partner just added
	 *
	 * @return int How many shares it took back
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-re-added-partner-takes-its-shares-back
	 */
	public function adopt(FederationPartner $partner): int {
		$host = (string)$partner->getHost();
		if ($host === '') {
			return 0;
		}

		$live = array_map(
			static fn (FederationPartner $known): string => (string)$known->getId(),
			$this->partnerMapper->findAllPartners()
		);

		$count = 0;
		foreach ($this->shareMapper->findWithoutPartner(partnerIds: $live) as $row) {
			if ($this->hostOfCloudId(cloudId: (string)$row->getRecipientCloudId()) === $host) {
				$count += $this->shareMapper->repointPartner(id: (string)$row->getId(), from: (string)$row->getPartnerId(), to: (string)$partner->getId());
			}
		}

		foreach ($this->inboundMapper->findWithoutPartner(partnerIds: $live) as $row) {
			if ($this->hostOfCloudId(cloudId: (string)$row->getSenderCloudId()) === $host) {
				$count += $this->inboundMapper->repointPartner(id: (string)$row->getId(), from: (string)$row->getPartnerId(), to: (string)$partner->getId());
			}
		}

		return $count;
	}//end adopt()

	/**
	 * The host of a cloud id's remote, as partners store it.
	 * Nextcloud resolves the cloud id, as it did when the share's partner was chosen.
	 *
	 * @param string $cloudId The cloud id
	 *
	 * @return string|null
	 */
	private function hostOfCloudId(string $cloudId): ?string {
		try {
			$remote = $this->cloudIdManager->resolveCloudId($cloudId)->getRemote();
		} catch (InvalidArgumentException) {
			return null;
		}

		return $this->partners->hostOf(url: $remote);
	}//end hostOfCloudId()
}//end class
