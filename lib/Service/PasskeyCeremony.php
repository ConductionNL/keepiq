<?php

/**
 * Keepiq Passkey Ceremony
 *
 * Who and where a passkey ceremony runs for: the WebAuthn user handle,
 * the relying party id the ceremony must be bound to, and whether a
 * browser extension runs it.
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
 * The user, relying party and runner of one passkey ceremony.
 *
 * @spec openspec/specs/passkey-vault-login/spec.md#requirement-passkey-enrollment-requires-an-unlocked-vault
 */
final class PasskeyCeremony {

	/**
	 * Constructor.
	 *
	 * @param string $uid       The user the ceremony runs for (the WebAuthn user handle)
	 * @param string $rpId      The relying party id the ceremony must be bound to
	 * @param bool   $extension Whether a browser extension runs the ceremony
	 */
	public function __construct(
		public readonly string $uid,
		public readonly string $rpId,
		public readonly bool $extension,
	) {
	}//end __construct()
}//end class
