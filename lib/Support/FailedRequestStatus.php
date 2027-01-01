<?php

/**
 * Keepiq FailedRequestStatus
 *
 * @category Support
 * @package  OCA\Keepiq\Support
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

namespace OCA\Keepiq\Support;

use Throwable;

/**
 * The HTTP status a failed outbound request carried. A client exception that
 * holds the remote's response exposes it through `getResponse()`; any other
 * failure (a refused connection, a timeout) carried no status.
 *
 * @spec openspec/specs/federated-sharing/spec.md#requirement-certificate-lookup-is-signed-allowlisted-and-verified-in-the-browser
 */
final class FailedRequestStatus {

	/**
	 * The status the failure's response carried, or 0 when it carried none.
	 *
	 * @param Throwable $exception The failure
	 *
	 * @return int
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-certificate-lookup-is-signed-allowlisted-and-verified-in-the-browser
	 */
	public function statusOf(Throwable $exception): int {
		if (method_exists($exception, 'getResponse') === true) {
			$response = $exception->getResponse();
			if (is_object($response) === true && method_exists($response, 'getStatusCode') === true) {
				return (int)$response->getStatusCode();
			}
		}

		return 0;
	}//end statusOf()
}//end class
