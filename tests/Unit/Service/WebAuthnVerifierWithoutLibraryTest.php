<?php

/**
 * Unit tests for WebAuthnVerifier on a server without its WebAuthn library.
 *
 * The verifier runs on the WebAuthn library Nextcloud core ships; without
 * it, every ceremony is refused rather than failing on a missing class.
 * These tests run only where that library is absent (a plain unit run);
 * WebAuthnVerifierTest covers the ceremonies where it is present.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\EnrolmentProof;
use OCA\Keepiq\Db\EnrolledCredential;
use OCA\Keepiq\Exception\PasskeyCounterException;
use OCA\Keepiq\Exception\PasskeyVerificationException;
use OCA\Keepiq\Service\ExtensionCeremonySteps;
use OCA\Keepiq\Service\PasskeyCeremony;
use OCA\Keepiq\Service\WebAuthnVerifier;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponseValidator;

/**
 * Without the server's WebAuthn library every ceremony is refused; the
 * library-free helpers behave the same either way.
 */
class WebAuthnVerifierWithoutLibraryTest extends TestCase {
	private WebAuthnVerifier $verifier;

	/**
	 * A verifier over mocked extension steps.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->verifier = new WebAuthnVerifier(extensionSteps: $this->createMock(originalClassName: ExtensionCeremonySteps::class));
	}//end setUp()

	/**
	 * Skip a test that needs the WebAuthn library to be absent.
	 *
	 * @return void
	 */
	private function requireNoLibrary(): void {
		if (class_exists(AuthenticatorAttestationResponseValidator::class) === true
			|| class_exists(AuthenticatorAssertionResponseValidator::class) === true
		) {
			$this->markTestSkipped('The WebAuthn library is present; WebAuthnVerifierTest covers the ceremonies');
		}
	}//end requireNoLibrary()

	/**
	 * Call one of the verifier's private helpers.
	 *
	 * @param string $method The helper
	 * @param array<string,mixed> $args Its named arguments
	 *
	 * @return mixed
	 */
	private function helper(string $method, array $args): mixed {
		$reflection = new ReflectionMethod(WebAuthnVerifier::class, $method);

		return $reflection->invoke($reflection->isStatic() === true ? null : $this->verifier, ...$args);
	}//end helper()

	/**
	 * An enrolment is refused as a verification failure, not an error.
	 *
	 * @return void
	 */
	public function testEnrolmentIsRefusedWithoutTheLibrary(): void {
		$this->requireNoLibrary();
		$this->expectException(PasskeyVerificationException::class);
		$this->expectExceptionMessage('The server WebAuthn library is not available');

		$this->verifier->verifyEnrolment(
			uid: 'alice',
			rpId: 'cloud.example.com',
			proof: new EnrolmentProof(challenge: 'c', assertionChallenge: 'a', attestation: [], assertion: []),
		);
	}//end testEnrolmentIsRefusedWithoutTheLibrary()

	/**
	 * An unlock is refused as a verification failure, never as a counter
	 * failure (which would suspend the credential).
	 *
	 * @return void
	 */
	public function testUnlockIsRefusedWithoutTheLibrary(): void {
		$this->requireNoLibrary();
		try {
			$this->verifier->verifyUnlock(
				ceremony: new PasskeyCeremony(uid: 'alice', rpId: 'cloud.example.com', extension: true),
				challenge: 'c',
				assertion: [],
				enrolled: new EnrolledCredential(credentialId: 'Y3JlZA', publicKey: 'UEs', counter: 1),
			);
			$this->fail('An unlock without the WebAuthn library must be refused');
		} catch (PasskeyVerificationException $exception) {
			$this->assertNotInstanceOf(PasskeyCounterException::class, $exception);
			$this->assertSame('The server WebAuthn library is not available', $exception->getMessage());
		}
	}//end testUnlockIsRefusedWithoutTheLibrary()
	/**
	 * A verification refusal passes through as is; any other failure is
	 * wrapped as a verification refusal that keeps the cause.
	 *
	 * @return void
	 */
	public function testRefusalWrapsAnyOtherFailure(): void {
		$refused = new PasskeyVerificationException(message: 'bad origin');
		$this->assertSame($refused, $this->helper(method: 'refusal', args: ['throwable' => $refused]));

		$cause = new RuntimeException('broken CBOR');
		$wrapped = $this->helper(method: 'refusal', args: ['throwable' => $cause]);
		$this->assertInstanceOf(PasskeyVerificationException::class, $wrapped);
		$this->assertNotInstanceOf(PasskeyCounterException::class, $wrapped);
		$this->assertSame('broken CBOR', $wrapped->getMessage());
		$this->assertSame($cause, $wrapped->getPrevious());
	}//end testRefusalWrapsAnyOtherFailure()

	/**
	 * Client data of the other ceremony is refused; the expected type passes.
	 *
	 * @return void
	 */
	public function testClientDataOfTheOtherCeremonyIsRefused(): void {
		$this->assertNull($this->helper(method: 'assertClientDataType', args: ['actual' => 'webauthn.get', 'expected' => 'webauthn.get']));

		$this->expectException(PasskeyVerificationException::class);
		$this->expectExceptionMessage('The client data type is not webauthn.create');
		$this->helper(method: 'assertClientDataType', args: ['actual' => 'webauthn.get', 'expected' => 'webauthn.create']);
	}//end testClientDataOfTheOtherCeremonyIsRefused()

	/**
	 * Raw bytes round-trip through unpadded base64url; text that does not
	 * decode yields an empty string.
	 *
	 * @return void
	 */
	public function testBase64UrlRoundTripsAndRefusesGarbage(): void {
		$this->assertSame('-_8', $this->helper(method: 'b64url', args: ['raw' => "\xfb\xff"]));
		$this->assertSame("\xfb\xff", $this->helper(method: 'fromB64url', args: ['value' => '-_8']));
		$this->assertSame('', $this->helper(method: 'fromB64url', args: ['value' => '***']));
	}//end testBase64UrlRoundTripsAndRefusesGarbage()
}//end class
