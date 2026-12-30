<?php

/**
 * Keepiq PortalAssertionVerifier
 *
 * @category Portal
 * @package  OCA\Keepiq\Portal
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

namespace OCA\Keepiq\Portal;

use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Verifies portaliq's `X-Portal-Subject` HS256 assertion, the only identity
 * of a portal-driven request to keepiq. Same wire format and secret
 * derivation as the fleet's other receivers (filinq, openregister): HS256
 * only, portaliq's dedicated `jwt_signing_secret` read through IAppConfig
 * (it is stored sensitive), issuer `portaliq`, use `assertion`, `exp` in
 * the future and a lifetime of at most 60 seconds. Self-contained: no
 * portaliq import.
 *
 * The method verify() returns the claims only when every check passes and null
 * otherwise; it never throws and never tells the caller which check failed.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
 */
class PortalAssertionVerifier {
	public const HEADER = 'X-Portal-Subject';

	private const ALG = 'HS256';
	private const ISSUER = 'portaliq';
	private const USE_ASSERTION = 'assertion';
	private const PORTALIQ_APP_ID = 'portaliq';
	private const SECRET_KEY = 'jwt_signing_secret';
	private const MIN_SECRET_LENGTH = 16;
	private const IAT_LEEWAY = 60;
	private const MAX_LIFETIME = 60;

	/**
	 * Constructor. Tests pass a plain secret and a clock.
	 *
	 * @param IAppConfig|null      $appConfig      Reads portaliq's sensitive signing secret (decrypted)
	 * @param LoggerInterface|null $logger         Rejection reasons at debug level only
	 * @param string|null          $secretOverride A plain signing secret for tests
	 * @param integer|null         $now            A fixed clock for tests
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private readonly ?IAppConfig $appConfig = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?string $secretOverride = null,
		private readonly ?int $now = null,
	) {
	}//end __construct()

	/**
	 * Verify an assertion and return its claims, or null.
	 *
	 * @param string $jwt The raw header value
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-portal-endpoints-accept-only-a-verified-portal-assertion-req-pho-005
	 */
	public function verify(string $jwt): ?array {
		$secret = $this->secret();
		if ($secret === null) {
			return $this->reject(reason: 'no usable signing secret');
		}

		$claims = $this->signedClaims(jwt: $jwt, secret: $secret);
		if (is_string($claims) === true) {
			return $this->reject(reason: $claims);
		}

		$refusal = $this->claimsRefusal(claims: $claims);
		if ($refusal !== null) {
			return $this->reject(reason: $refusal);
		}

		return $claims;
	}//end verify()

	/**
	 * Structure, algorithm, HMAC signature and JSON claims.
	 *
	 * @param string $jwt    The compact JWT
	 * @param string $secret The signing secret
	 *
	 * @return array<string, mixed>|string The claims, or the refusal reason
	 */
	private function signedClaims(string $jwt, string $secret): array|string {
		$parts = explode('.', $jwt);
		$refusal = $this->structureRefusal(parts: $parts)
			?? $this->algorithmRefusal(head: $parts[0])
			?? $this->signatureRefusal(parts: $parts, secret: $secret);
		if ($refusal !== null) {
			return $refusal;
		}

		$claims = json_decode($this->b64UrlDecode(encoded: $parts[1]), true);
		if (is_array($claims) === false) {
			return 'malformed claims';
		}

		return $claims;
	}//end signedClaims()

	/**
	 * Why the token is not three non-empty dot-separated parts, or null.
	 *
	 * @param array<int,string> $parts The token split on dots
	 *
	 * @return string|null
	 */
	private function structureRefusal(array $parts): ?string {
		if (count($parts) !== 3 || in_array('', $parts, true) === true) {
			return 'malformed structure';
		}

		return null;
	}//end structureRefusal()

	/**
	 * Why the token header does not name the one accepted algorithm, or null.
	 *
	 * @param string $head The encoded header part
	 *
	 * @return string|null
	 */
	private function algorithmRefusal(string $head): ?string {
		$header = json_decode($this->b64UrlDecode(encoded: $head), true);
		if (is_array($header) === false || ($header['alg'] ?? '') !== self::ALG) {
			return 'unexpected algorithm';
		}

		return null;
	}//end algorithmRefusal()

	/**
	 * Why the signature does not match the header and body under the secret, or null.
	 *
	 * @param array<int,string> $parts The three token parts
	 * @param string $secret The shared secret
	 *
	 * @return string|null
	 */
	private function signatureRefusal(array $parts, string $secret): ?string {
		[$head, $body, $signature] = $parts;
		$expected = $this->b64UrlEncode(bytes: hash_hmac('sha256', $head . '.' . $body, $secret, true));
		if (hash_equals($expected, $signature) === false) {
			return 'signature mismatch';
		}

		return null;
	}//end signatureRefusal()

	/**
	 * Use, issuer, lifetime and subject.
	 *
	 * @param array<string, mixed> $claims The signed claims
	 *
	 * @return string|null The refusal reason, or null
	 */
	private function claimsRefusal(array $claims): ?string {
		if (($claims['use'] ?? '') !== self::USE_ASSERTION) {
			return 'not an assertion';
		}

		if (($claims['iss'] ?? '') !== self::ISSUER) {
			return 'unexpected issuer';
		}

		return $this->subjectRefusal(claims: $claims) ?? $this->timeRefusal(claims: $claims);
	}//end claimsRefusal()

	/**
	 * Why the claims name no subject, or null.
	 *
	 * @param array<string,mixed> $claims The signed claims
	 *
	 * @return string|null
	 */
	private function subjectRefusal(array $claims): ?string {
		if (is_string($claims['sub'] ?? null) === false || $claims['sub'] === '') {
			return 'missing subject';
		}

		return null;
	}//end subjectRefusal()

	/**
	 * Why the assertion's times are refused: expired, or an implausible
	 * issue time or a lifetime over 60 seconds. Null when they hold.
	 *
	 * @param array<string, mixed> $claims The claims
	 *
	 * @return string|null
	 */
	private function timeRefusal(array $claims): ?string {
		$now     = ($this->now ?? time());
		$claims += ['exp' => null, 'iat' => null];
		if (is_int($claims['exp']) === false || $claims['exp'] <= $now) {
			return 'expired or missing exp';
		}

		if ($this->isPlausibleIssue(claims: $claims, now: $now) === false) {
			return 'implausible iat or lifetime';
		}

		return null;
	}//end timeRefusal()

	/**
	 * Whether the issue time is plausible for an unexpired assertion: an integer,
	 * not ahead of now beyond the leeway, not after the expiry, and at most
	 * MAX_LIFETIME seconds before it.
	 *
	 * @param array{exp: int, iat: mixed} $claims The claims, with an integer expiry
	 * @param int                         $now    The current time
	 *
	 * @return bool
	 */
	private function isPlausibleIssue(array $claims, int $now): bool {
		$iat = $claims['iat'];

		return is_int($iat) === true
			&& $iat <= ($now + self::IAT_LEEWAY)
			&& $iat <= $claims['exp']
			&& ($claims['exp'] - $iat) <= self::MAX_LIFETIME;
	}//end isPlausibleIssue()

	/**
	 * Portaliq's dedicated secret, or null when it is missing or short.
	 *
	 * @return string|null
	 */
	private function secret(): ?string {
		$secret = $this->configuredSecret();
		if ($secret === null || strlen($secret) < self::MIN_SECRET_LENGTH) {
			return null;
		}

		return $secret;
	}//end secret()

	/**
	 * The secret as configured: the override when set, else portaliq's app setting, else null.
	 *
	 * @return string|null
	 */
	private function configuredSecret(): ?string {
		if ($this->secretOverride !== null || $this->appConfig === null) {
			return $this->secretOverride;
		}

		return $this->appConfig->getValueString(self::PORTALIQ_APP_ID, self::SECRET_KEY, '', lazy: false);
	}//end configuredSecret()

	/**
	 * Fail closed with the reason in the debug log only.
	 *
	 * @param string $reason The rejection reason
	 *
	 * @return null
	 */
	private function reject(string $reason): null {
		$this->logger?->debug('Keepiq: portal assertion rejected', ['reason' => $reason, 'app' => 'keepiq']);
		return null;
	}//end reject()

	/**
	 * Base64-url encode without padding.
	 *
	 * @param string $bytes Raw bytes
	 *
	 * @return string
	 */
	private function b64UrlEncode(string $bytes): string {
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}//end b64UrlEncode()

	/**
	 * Base64-url decode.
	 *
	 * @param string $encoded Encoded text
	 *
	 * @return string Raw bytes
	 */
	private function b64UrlDecode(string $encoded): string {
		$pad = (4 - (strlen($encoded) % 4));
		if ($pad < 4) {
			$encoded .= str_repeat('=', $pad);
		}

		return (string)base64_decode(strtr($encoded, '-_', '+/'));
	}//end b64UrlDecode()
}//end class
