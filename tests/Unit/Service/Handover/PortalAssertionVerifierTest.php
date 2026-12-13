<?php

/**
 * Keepiq - PortalAssertionVerifier tests
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Handover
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

namespace OCA\Keepiq\Tests\Unit\Service\Handover;

use OCA\Keepiq\Portal\PortalAssertionVerifier;
use PHPUnit\Framework\TestCase;

/**
 * HS256 only, issuer portaliq, use assertion, unexpired, at most 60 seconds.
 */
class PortalAssertionVerifierTest extends TestCase {
	private const SECRET = 'portaliq-signing-secret-32-chars';
	private const NOW = 1_800_000_000;

	/**
	 * A signed assertion.
	 *
	 * @param array<string, mixed> $claims Claim overrides
	 * @param string               $alg    The header algorithm
	 * @param string               $secret The signing secret
	 *
	 * @return string
	 */
	public static function token(array $claims = [], string $alg = 'HS256', string $secret = self::SECRET): string {
		$enc    = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
		$claims = array_merge(
			['sub' => 'subject-fatima', 'audience' => 'client', 'organisation' => 'conduction', 'trust' => 'substantial', 'jti' => 'jti-1', 'use' => 'assertion', 'iat' => self::NOW - 5, 'exp' => self::NOW + 55, 'iss' => 'portaliq', 'clientOrganisation' => 'client-zuiddrecht'],
			$claims
		);
		$head = $enc((string)json_encode(['alg' => $alg, 'typ' => 'JWT']));
		$body = $enc((string)json_encode($claims));

		return $head . '.' . $body . '.' . $enc(hash_hmac('sha256', $head . '.' . $body, $secret, true));
	}

	/**
	 * A verifier at a fixed time.
	 *
	 * @return PortalAssertionVerifier
	 */
	private function verifier(): PortalAssertionVerifier {
		return new PortalAssertionVerifier(secretOverride: self::SECRET, now: self::NOW);
	}

	/**
	 * A good assertion verifies with its scope claim.
	 *
	 * @return void
	 */
	public function testGoodAssertion(): void {
		$this->assertSame('client-zuiddrecht', $this->verifier()->verify(jwt: self::token())['clientOrganisation']);
	}

	/**
	 * Every bad variant is null.
	 *
	 * @return void
	 */
	public function testRefusals(): void {
		$bad = [
			'wrong secret' => self::token(secret: 'another-secret-of-enough-length'),
			'none alg' => self::token(alg: 'none'),
			'session token' => self::token(claims: ['use' => null]),
			'other issuer' => self::token(claims: ['iss' => 'someone']),
			'expired' => self::token(claims: ['exp' => self::NOW - 1]),
			'too long' => self::token(claims: ['iat' => self::NOW - 100, 'exp' => self::NOW + 10]),
			'future iat' => self::token(claims: ['iat' => self::NOW + 120, 'exp' => self::NOW + 150]),
			'no subject' => self::token(claims: ['sub' => '']),
			'garbage' => 'a.b',
		];
		foreach ($bad as $case => $jwt) {
			$this->assertNull($this->verifier()->verify(jwt: $jwt), $case);
		}
	}

	/**
	 * A short secret fails closed.
	 *
	 * @return void
	 */
	public function testShortSecretFailsClosed(): void {
		$this->assertNull((new PortalAssertionVerifier(secretOverride: 'short', now: self::NOW))->verify(jwt: self::token(secret: 'short')));
	}
}
