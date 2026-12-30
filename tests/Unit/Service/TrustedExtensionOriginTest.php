<?php

/**
 * Unit tests for TrustedExtensionOrigin — the origin step of an extension ceremony.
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

use OCA\Keepiq\Exception\PasskeyVerificationException;
use OCA\Keepiq\Service\TrustedExtensionOrigin;
use OCA\Keepiq\Service\TrustedExtensionOrigins;
use OCP\IAppConfig;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PHPUnit\Framework\TestCase;
use Webauthn\AttestationStatement\AttestationObject;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CollectedClientData;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialSource;

/**
 * The origin step accepts only a client data origin that is a trusted extension origin.
 *
 * @spec openspec/changes/extension-passkey-enrolment/specs/extension-passkey-trust/spec.md#requirement-extension-ceremonies-pass-only-for-trusted-extension-origins
 */
class TrustedExtensionOriginTest extends TestCase {
	private const CHROME = 'chrome-extension://abcdefghijklmnopabcdefghijklmnop';

	/**
	 * Skip when the WebAuthn library of the Nextcloud server is not on the autoloader.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(CollectedClientData::class) === false) {
			$this->markTestSkipped(message: 'Needs the WebAuthn library from the Nextcloud server (3rdparty)');
		}
	}//end setUp()

	/**
	 * Run the step for a client data origin, with the given admin origin list.
	 *
	 * @param string $origin    The origin the extension page reports
	 * @param string $adminList The stored admin list
	 *
	 * @return void
	 */
	private function process(string $origin, string $adminList = '[]'): void {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(true);
		$appConfig->method('getValueString')->willReturn($adminList);

		$data     = [
			'type'      => 'webauthn.create',
			'challenge' => Base64UrlSafe::encodeUnpadded('challenge'),
			'origin'    => $origin,
		];
		$response = new AuthenticatorAttestationResponse(
			clientDataJSON: new CollectedClientData(rawData: json_encode($data), data: $data),
			attestationObject: $this->createMock(originalClassName: AttestationObject::class),
		);

		(new TrustedExtensionOrigin(origins: new TrustedExtensionOrigins(appConfig: $appConfig)))->process(
			publicKeyCredentialSource: $this->createMock(originalClassName: PublicKeyCredentialSource::class),
			authenticatorResponse: $response,
			publicKeyCredentialOptions: new PublicKeyCredentialRequestOptions(challenge: 'challenge', userVerification: 'preferred'),
			userHandle: null,
			host: 'cloud.example.org',
		);
	}//end process()

	/**
	 * A trusted extension origin passes the step.
	 *
	 * @return void
	 */
	public function testATrustedExtensionOriginPasses(): void {
		$this->process(origin: self::CHROME, adminList: json_encode([self::CHROME]));
		$this->addToAssertionCount(count: 1);
	}//end testATrustedExtensionOriginPasses()

	/**
	 * An origin that is not trusted is refused.
	 *
	 * @return void
	 */
	public function testAnUntrustedOriginIsRefused(): void {
		$this->expectException(exception: PasskeyVerificationException::class);
		$this->expectExceptionMessage(message: 'The extension origin is not trusted');
		$this->process(origin: 'chrome-extension://ponmlkjihgfedcbaponmlkjihgfedcba');
	}//end testAnUntrustedOriginIsRefused()

	/**
	 * The web origin of the relying party is not an extension origin and is refused.
	 *
	 * @return void
	 */
	public function testTheRelyingPartyWebOriginIsRefused(): void {
		$this->expectException(exception: PasskeyVerificationException::class);
		$this->process(origin: 'https://cloud.example.org');
	}//end testTheRelyingPartyWebOriginIsRefused()
}//end class
