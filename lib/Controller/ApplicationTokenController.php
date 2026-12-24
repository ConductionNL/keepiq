<?php

/**
 * Keepiq Application Token Controller
 *
 * Public OAuth-style token endpoint that exchanges a signed JWT
 * assertion (private_key_jwt grant) for a short-lived opaque Bearer
 * access token. The endpoint is anonymous (#[PublicPage]) — security
 * is enforced via signature verification against the registered
 * application's certificate public key.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\JwtAuthServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use RuntimeException;

/**
 * Public token-exchange endpoint (`POST /api/v1/token`).
 */
class ApplicationTokenController extends Controller {
	/**
	 * Constructor for ApplicationTokenController.
	 *
	 * @param IRequest $request The HTTP request
	 * @param JwtAuthServiceInterface $service The JWT auth service
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private JwtAuthServiceInterface $service,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Exchange a JWT-Bearer assertion for an opaque access token.
	 *
	 * Accepts an OAuth-style form-or-JSON request body with two
	 * parameters:
	 *
	 * - `grant_type` — must be `urn:ietf:params:oauth:grant-type:jwt-bearer`.
	 * - `assertion`  — the Compact-Serialized JWS signed with the
	 *   application's registered private key.
	 *
	 * Nextcloud's dispatcher binds request parameters to method arguments by
	 * EXACT name, so the camelCase argument `$grantType` never received the
	 * snake_case `grant_type` that RFC 7523 §2.1 — and this app's own
	 * `.well-known/doriath` discovery document — tell every client to send.
	 * `$grantType` was therefore always the empty-string default, the endpoint
	 * answered `400 unsupported_grant_type` to every well-formed request, and
	 * no standards-compliant client could obtain a token at all. Read the
	 * canonical wire name off the request and keep the camelCase argument as a
	 * fallback for callers already written against it.
	 *
	 * @param string $grantType The grant type (camelCase fallback spelling;
	 *                          the canonical wire name is `grant_type`)
	 * @param string $assertion The JWS compact serialization
	 *
	 * @return JSONResponse
	 *
	 * @openapi-status 400 401
	 *
	 * @spec openspec/changes/openconnector-secret-store-api/specs/secret-store-api/spec.md
	 *
	 * @no-admin-idor-exempt the assertion is the authorisation. The service
	 * verifies its signature against the key the named application
	 * registered, so a caller only gets a token for an application whose
	 * private key it holds; failures are throttled.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'keepiqTokenExchange')]
	#[AnonRateLimit(limit: 10, period: 60)]
	public function exchange(string $grantType = '', string $assertion = ''): JSONResponse {
		$grant = $this->resolveGrantType(fallback: $grantType);

		if ($grant !== 'urn:ietf:params:oauth:grant-type:jwt-bearer') {
			return $this->throttledError(
				error: 'unsupported_grant_type',
				description: 'Only urn:ietf:params:oauth:grant-type:jwt-bearer is supported',
				status: Http::STATUS_BAD_REQUEST
			);
		}

		if ($assertion === '') {
			return $this->throttledError(
				error: 'invalid_request',
				description: 'assertion parameter is required',
				status: Http::STATUS_BAD_REQUEST
			);
		}

		try {
			return new JSONResponse(data: $this->service->exchangeAssertion($assertion));
		} catch (RuntimeException $e) {
			// Failed exchange: register a brute-force attempt so repeated invalid
			// assertions are progressively throttled (secret-store-api D7).
			return $this->throttledError(
				error: 'invalid_grant',
				description: $e->getMessage(),
				status: Http::STATUS_UNAUTHORIZED
			);
		}
	}//end exchange()

	/**
	 * Build an OAuth error response that counts as a brute-force attempt.
	 *
	 * @param string $error       The OAuth error code
	 * @param string $description The human-readable error description
	 * @param int    $status      The HTTP status code
	 *
	 * @return JSONResponse The throttled error response
	 */
	private function throttledError(string $error, string $description, int $status): JSONResponse {
		$response = new JSONResponse(
			data: ['error' => $error, 'error_description' => $description],
			statusCode: $status
		);
		$response->throttle(['action' => 'keepiqTokenExchange']);
		return $response;
	}//end throttledError()

	/**
	 * Resolve the OAuth grant type from the request.
	 *
	 * The canonical wire name is the snake_case `grant_type` (RFC 7523 §2.1).
	 * `$fallback` carries the camelCase spelling that Nextcloud's dispatcher is
	 * able to bind directly, so callers written against either name work.
	 *
	 * @param string $fallback The dispatcher-bound camelCase `grantType` value
	 *
	 * @return string The requested grant type, or an empty string when absent
	 */
	private function resolveGrantType(string $fallback): string {
		$canonical = $this->request->getParam('grant_type');
		if (is_string($canonical) === true && $canonical !== '') {
			return $canonical;
		}

		return $fallback;
	}//end resolveGrantType()
}//end class
