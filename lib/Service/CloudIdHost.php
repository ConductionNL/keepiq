<?php

/**
 * Keepiq Cloud Id Host
 *
 * The partner host of a cloud id's remote, with the cloud id split as Nextcloud's CloudIdManager splits it.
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
use OCP\Federation\ICloudIdManager;

/**
 * Host of a cloud id's remote, as partners store it.
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-re-added-partner-takes-its-shares-back
 */
class CloudIdHost {
	/**
	 * Constructor.
	 *
	 * @param ICloudIdManager $cloudIdManager Splits a cloud id as the share's partner was chosen
	 * @param FederationPartnerService $partners For the host of the remote
	 */
	public function __construct(
		private ICloudIdManager $cloudIdManager,
		private FederationPartnerService $partners,
	) {
	}//end __construct()

	/**
	 * The host of a cloud id's remote, as partners store it, or null when Nextcloud cannot resolve the cloud id.
	 *
	 * @param string $cloudId The cloud id
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-re-added-partner-takes-its-shares-back
	 */
	public function hostOf(string $cloudId): ?string {
		try {
			$remote = $this->cloudIdManager->resolveCloudId($cloudId)->getRemote();
		} catch (InvalidArgumentException) {
			return null;
		}

		return $this->partners->hostOf(url: $remote);
	}//end hostOf()
}//end class
