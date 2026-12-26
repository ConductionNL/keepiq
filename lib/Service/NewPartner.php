<?php

/**
 * Keepiq New Partner
 *
 * What an administrator approves when adding a federation partner: its
 * address, the root fingerprint they compared, and whether users here may
 * share to it and it may look up and deliver here.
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

/**
 * The input of FederationPartnerService::add().
 */
final class NewPartner {

	/**
	 * Constructor.
	 *
	 * @param string  $url                  The partner address
	 * @param string  $confirmedFingerprint The fingerprint the administrator compared
	 * @param boolean $allowOutbound        Whether users here may share to the partner
	 * @param boolean $allowInbound         Whether the partner may look up and deliver here
	 */
	public function __construct(
		public readonly string $url,
		public readonly string $confirmedFingerprint,
		public readonly bool $allowOutbound,
		public readonly bool $allowInbound,
	) {
	}//end __construct()
}//end class
