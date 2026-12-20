<?php

/**
 * Keepiq Partner Recipient
 *
 * Who a partner share goes to: the recipient's cloud ID and the fingerprint of
 * the certificate the browser verified and encrypted for.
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
 * A federated recipient and the certificate it was encrypted for.
 */
final class PartnerRecipient {

	/**
	 * Constructor.
	 *
	 * @param string $cloudId         The recipient, `bob@cloud.partner.example`
	 * @param string $certFingerprint SHA-256 of the certificate the browser verified and encrypted for
	 */
	public function __construct(
		public readonly string $cloudId,
		public readonly string $certFingerprint,
	) {
	}//end __construct()
}//end class
