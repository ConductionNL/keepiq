<?php

/**
 * Keepiq Served To
 *
 * Who a row is served to and over which client path, and whether serving it
 * is a value fetch that is audited (a listing is not).
 *
 * @category Service
 * @package  OCA\Keepiq\Service\PrivilegedAccess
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

namespace OCA\Keepiq\Service\PrivilegedAccess;

/**
 * The user and client path a row is served to.
 */
final class ServedTo {

	/**
	 * Whether a use or refusal is audited.
	 *
	 * @var bool
	 */
	private bool $audited = false;

	/**
	 * Constructor.
	 *
	 * @param string $userId  The user it is served to
	 * @param string $channel Which client path serves it (web, extension, offline)
	 */
	public function __construct(
		public readonly string $userId,
		public readonly string $channel,
	) {
	}//end __construct()

	/**
	 * The same address, served as an audited value fetch.
	 *
	 * @return self
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-use-of-a-privileged-login-needs-an-approved-time-window
	 */
	public function audited(): self {
		$copy          = clone $this;
		$copy->audited = true;
		return $copy;
	}//end audited()

	/**
	 * Whether a use or refusal is audited.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/user-sharing/spec.md#requirement-use-of-a-privileged-login-needs-an-approved-time-window
	 */
	public function isAudited(): bool {
		return $this->audited;
	}//end isAudited()
}//end class
