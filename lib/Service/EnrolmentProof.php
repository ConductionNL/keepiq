<?php

/**
 * Keepiq Enrolment Proof
 *
 * What a passkey enrolment is checked on: the raw create() and get()
 * challenges the server issued, and the create() and get()
 * PublicKeyCredentials the browser answered them with.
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
 * The challenges and responses of one passkey enrolment.
 */
final class EnrolmentProof {

	/**
	 * Constructor.
	 *
	 * @param string              $challenge          The raw create() challenge the server issued
	 * @param string              $assertionChallenge The raw get() challenge the server issued
	 * @param array<string,mixed> $attestation        The create() PublicKeyCredential as JSON
	 * @param array<string,mixed> $assertion          The get() PublicKeyCredential as JSON
	 */
	public function __construct(
		public readonly string $challenge,
		public readonly string $assertionChallenge,
		public readonly array $attestation,
		public readonly array $assertion,
	) {
	}//end __construct()
}//end class
