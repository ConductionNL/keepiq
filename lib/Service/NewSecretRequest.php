<?php

/**
 * Keepiq New Secret Request
 *
 * What a new pending request asks for: the Secret it writes to, the suite the
 * values are sealed to, the fields to fill in and an optional expiry. Whether
 * it is a re-request is set with asReRequest(); who asks travels beside it.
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

use DateTime;

/**
 * The input of SecretRequestService::create().
 */
final class NewSecretRequest {

	/**
	 * Whether the request renews access to an existing Secret.
	 *
	 * @var boolean
	 */
	private bool $reRequest = false;

	/**
	 * Constructor.
	 *
	 * @param string          $secretId          The Secret the request writes to
	 * @param string          $encryptionSuiteId The recipient's active suite ID
	 * @param RequestedFields $requestedFields   Field names to fill in, with the schemas of the custom ones
	 * @param DateTime|null   $expiresAt         Optional expiry
	 */
	public function __construct(
		public readonly string $secretId,
		public readonly string $encryptionSuiteId,
		public readonly RequestedFields $requestedFields,
		public readonly DateTime|null $expiresAt=null,
	) {
	}//end __construct()

	/**
	 * The same request, marked as a re-request.
	 *
	 * @return self
	 *
	 * @spec openspec/specs/secret-requests/spec.md
	 */
	public function asReRequest(): self {
		$copy            = clone $this;
		$copy->reRequest = true;
		return $copy;
	}//end asReRequest()

	/**
	 * The same request, encrypted to another suite (an application's active one).
	 *
	 * @param string $encryptionSuiteId The suite the request is encrypted to
	 *
	 * @return self
	 *
	 * @spec openspec/changes/implement-secret-requests/tasks.md#task-3.3
	 */
	public function withSuite(string $encryptionSuiteId): self {
		$copy            = new self(
			secretId: $this->secretId,
			encryptionSuiteId: $encryptionSuiteId,
			requestedFields: $this->requestedFields,
			expiresAt: $this->expiresAt
		);
		$copy->reRequest = $this->reRequest;
		return $copy;
	}//end withSuite()

	/**
	 * Whether this is a re-request.
	 *
	 * @return boolean
	 */
	public function isReRequest(): bool {
		return $this->reRequest;
	}//end isReRequest()
}//end class
