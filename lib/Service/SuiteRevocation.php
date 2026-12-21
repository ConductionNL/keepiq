<?php

/**
 * Keepiq Suite Revocation
 *
 * Why and by whom an encryption suite is revoked, how many usable emergency
 * contacts the revoke clears (audit only), and whether an administrator
 * revokes it as compromised (set with asCompromise()).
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
 * The terms of EncryptionSuiteService::revokeSuite().
 */
final class SuiteRevocation {

	/**
	 * Whether the suite's secrets are treated as compromised (admin force-revoke).
	 *
	 * @var boolean
	 */
	private bool $compromise = false;

	/**
	 * Constructor.
	 *
	 * @param string  $reason            The reason for revocation
	 * @param string  $revokedBy         The user who revokes the suite
	 * @param integer $contactsDestroyed Usable emergency contacts cleared by the revoke (audit only)
	 */
	public function __construct(
		public readonly string $reason,
		public readonly string $revokedBy,
		public readonly int $contactsDestroyed=0,
	) {
	}//end __construct()

	/**
	 * The same revocation, as the administrator's explicit compromise decision (ADR-005).
	 *
	 * @return self
	 *
	 * @spec openspec/specs/encryption-suites/spec.md
	 */
	public function asCompromise(): self {
		$copy             = clone $this;
		$copy->compromise = true;
		return $copy;
	}//end asCompromise()

	/**
	 * Whether the suite is revoked as compromised.
	 *
	 * @return boolean
	 */
	public function isCompromise(): bool {
		return $this->compromise;
	}//end isCompromise()
}//end class
