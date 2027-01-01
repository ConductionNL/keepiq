<?php

/**
 * Unit tests for PortalAssertionVerifier: HS256 with portaliq's secret, issuer portaliq, use assertion, unexpired, lifetime at most 60 seconds (REQ-PHO-005).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Portal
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

namespace OCA\Keepiq\Tests\Unit\Portal;

use OCA\Keepiq\Portal\PortalAssertionVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The frozen assertion wire format.
 */
class PortalAssertionVerifierTest extends TestCase {
	private const SECRET = 'portaliq-signing-secret-0123456789';
	private const NOW = 1797148800;

	/**
	 * Sign claims with a header.
	 *
	 * @param array<string, mixed> $claims The claims
	 * @param string               $secret The secret
	 * @param string               $alg    The header algorithm
	 *
	 * @return string
	 */
	public static function sign(array $claims, string $secret = self::SECRET, string $alg = 'HS256'): string {
		$b64  = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
		$head = $b64((string)json_encode(['alg' => $alg, 'typ' => 'JWT']));
		$body = $b64((string)json_encode($claims));

		return $head . '.' . $body . '.' . $b64(hash_hmac('sha256', $head . '.' . $body, $secret, true));
	}//end sign()

	/**
	 * Valid claims.
	 *
	 * @param array<string, mixed> $override Changes
	 *
	 * @return array<string, mixed>
	 */
	public static function claims(array $override = []): array {
		return array_merge(
			[
				'sub' => 'portal:fatima',
				'audience' => 'client',
				'organisation' => 'conduction',
				'trust' => 'substantial',
				'jti' => 'jti-1',
				'use' => 'assertion',
				'iat' => self::NOW - 5,
				'exp' => self::NOW + 55,
				'iss' => 'portaliq',
				'clientOrganisation' => 'client-zuiddrecht',
			],
			$override
		);
	}//end claims()

	/**
	 * The verifier at a fixed time.
	 *
	 * @return PortalAssertionVerifier
	 */
	private function verifier(): PortalAssertionVerifier {
		return new PortalAssertionVerifier(secretOverride: self::SECRET, now: self::NOW);
	}//end verifier()

	/**
	 * A valid assertion verifies and returns its claims.
	 *
	 * @return void
	 */
	public function testAValidAssertionVerifies(): void {
		$claims = $this->verifier()->verify(jwt: self::sign(claims: self::claims()));
		$this->assertSame('portal:fatima', $claims['sub'] ?? null);
		$this->assertSame('client-zuiddrecht', $claims['clientOrganisation'] ?? null);
	}//end testAValidAssertionVerifies()

	/**
	 * An issue time up to the leeway ahead of now, with a lifetime of exactly 60 seconds, still verifies.
	 *
	 * @return void
	 */
	public function testAnIssueTimeAtTheLeewayVerifies(): void {
		$claims = $this->verifier()->verify(jwt: self::sign(claims: self::claims(override: ['iat' => self::NOW + 60, 'exp' => self::NOW + 120])));
		$this->assertSame('portal:fatima', $claims['sub'] ?? null);
	}//end testAnIssueTimeAtTheLeewayVerifies()

	/**
	 * Every way an assertion is refused.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function refused(): array {
		return [
			'wrong secret' => [self::sign(claims: self::claims(), secret: 'another-secret-0123456789')],
			'alg none' => [self::sign(claims: self::claims(), alg: 'none')],
			'expired' => [self::sign(claims: self::claims(override: ['iat' => self::NOW - 70, 'exp' => self::NOW - 10]))],
			'lifetime over 60 seconds' => [self::sign(claims: self::claims(override: ['iat' => self::NOW - 5, 'exp' => self::NOW + 120]))],
			'no expiry' => [self::sign(claims: self::claims(override: ['exp' => null]))],
			'no issue time' => [self::sign(claims: self::claims(override: ['iat' => null]))],
			'issue time as text' => [self::sign(claims: self::claims(override: ['iat' => (string)(self::NOW - 5)]))],
			'issued beyond the leeway' => [self::sign(claims: self::claims(override: ['iat' => self::NOW + 61, 'exp' => self::NOW + 90]))],
			'issued after its expiry' => [self::sign(claims: self::claims(override: ['iat' => self::NOW + 30, 'exp' => self::NOW + 20]))],
			'another issuer' => [self::sign(claims: self::claims(override: ['iss' => 'docudesk']))],
			'not an assertion' => [self::sign(claims: self::claims(override: ['use' => 'session']))],
			'no subject' => [self::sign(claims: self::claims(override: ['sub' => '']))],
			'malformed' => ['not.a-jwt'],
			'empty' => [''],
		];
	}//end refused()

	/**
	 * A refused assertion answers null.
	 *
	 * @param string $jwt The assertion
	 *
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testARefusedAssertion(string $jwt): void {
		$this->assertNull($this->verifier()->verify(jwt: $jwt));
	}//end testARefusedAssertion()

	/**
	 * Without a usable signing secret nothing verifies.
	 *
	 * @return void
	 */
	public function testWithoutASecretNothingVerifies(): void {
		$verifier = new PortalAssertionVerifier(secretOverride: 'short', now: self::NOW);
		$this->assertNull($verifier->verify(jwt: self::sign(claims: self::claims(), secret: 'short')));
	}//end testWithoutASecretNothingVerifies()
}//end class
