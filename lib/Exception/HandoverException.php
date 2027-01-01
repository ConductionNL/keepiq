<?php

/**
 * Keepiq HandoverException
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
use Throwable;

/**
 * A refused handover operation with the HTTP status the caller answers and
 * a message that is safe to show. Portal refusals always use 404 with one
 * fixed body, so a guess cannot tell a missing item from a foreign one.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
 */
class HandoverException extends RuntimeException {
	/**
	 * Constructor.
	 *
	 * @param string                $message  A message safe to show
	 * @param integer               $status   The HTTP status
	 * @param string                $check    The failed check, for the audit and debug log
	 * @param Throwable|null        $previous The cause
	 * @param array<string, string> $context  The verified subject and client of a portal refusal
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		string $message,
		private int $status = 404,
		private string $check = '',
		?Throwable $previous = null,
		private array $context = [],
	) {
		parent::__construct(message: $message, code: $status, previous: $previous);
	}//end __construct()

	/**
	 * The HTTP status to answer.
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
	 */
	public function getStatus(): int {
		return $this->status;
	}//end getStatus()

	/**
	 * The failed check, never shown to a portal caller.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
	 */
	public function getCheck(): string {
		return $this->check;
	}//end getCheck()

	/**
	 * The verified subject and client of a portal refusal, when the assertion
	 * verified; never the assertion itself. Used only to audit the refusal.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/portal-handover/specs/secret-audit-trail/spec.md#requirement-handover-events-are-captured
	 */
	public function getContext(): array {
		return $this->context;
	}//end getContext()
}//end class
