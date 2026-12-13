<?php

/**
 * Keepiq Passwork Sync Exception
 *
 * @category Exception
 * @package  OCA\Keepiq\Exception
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

namespace OCA\Keepiq\Exception;

use RuntimeException;

/**
 * A refused Passwork sync setting or call, with its HTTP status and the check
 * that refused it.
 */
class PassworkSyncException extends RuntimeException {
	/**
	 * Constructor.
	 *
	 * @param string $message The message
	 * @param int    $status  The HTTP status
	 * @param string $check   The check that refused
	 */
	public function __construct(
		string $message,
		private int $status = 400,
		private string $check = '',
	) {
		parent::__construct(message: $message, code: $status);
	}//end __construct()

	/**
	 * The HTTP status.
	 *
	 * @return int
	 */
	public function getStatus(): int {
		return $this->status;
	}//end getStatus()

	/**
	 * The check that refused.
	 *
	 * @return string
	 */
	public function getCheck(): string {
		return $this->check;
	}//end getCheck()
}//end class
