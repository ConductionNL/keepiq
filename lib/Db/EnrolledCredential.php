<?php

/**
 * Keepiq Enrolled Credential
 *
 * What the server stored of an enrolled passkey, as an unlock assertion is
 * checked against it: the base64url credential id, the base64url COSE public
 * key and the signature counter.
 *
 * @category Db
 * @package  OCA\Keepiq\Db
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

namespace OCA\Keepiq\Db;

/**
 * An enrolled passkey's stored id, public key and counter.
 */
final class EnrolledCredential {

	/**
	 * Constructor.
	 *
	 * @param string  $credentialId The enrolled base64url credential id
	 * @param string  $publicKey    The enrolled base64url COSE public key
	 * @param integer $counter      The stored signature counter
	 */
	public function __construct(
		public readonly string $credentialId,
		public readonly string $publicKey,
		public readonly int $counter,
	) {
	}//end __construct()
}//end class
