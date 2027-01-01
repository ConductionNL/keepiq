<?php

/**
 * Keepiq Key Proof
 *
 * The proof a client presents: the challenge it echoed back, its signature over
 * the bound payload, and the certificate of the suite that signed it. Who
 * presents it and for which operation travels beside it.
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
 * The proof handed to VaultKeyProofService::verify().
 *
 * @spec openspec/specs/vault-key-proof/spec.md#requirement-irreversible-operations-require-a-verified-key-proof
 */
final class KeyProof {

	/**
	 * Capture the proof.
	 *
	 * @param string $nonce          The challenge the client echoed back
	 * @param string $signatureB64   The base64 signature over the bound payload
	 * @param string $certificatePem The subject suite's certificate (its public key)
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $nonce,
		public readonly string $signatureB64,
		public readonly string $certificatePem,
	) {
	}//end __construct()
}//end class
