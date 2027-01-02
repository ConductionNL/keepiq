<?php

/**
 * Unit tests for PasskeyEnrolmentCeremony.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Exception\PasskeyVerificationException;
use OCA\Keepiq\Service\EnrolmentProof;
use OCA\Keepiq\Service\PasskeyChallengeStore;
use OCA\Keepiq\Service\PasskeyEnrolmentCeremony;
use OCA\Keepiq\Service\VerifiedPasskey;
use OCA\Keepiq\Service\WebAuthnVerifier;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The enrolment ceremony issues one challenge pair, spends it once, and refuses and logs every failed proof.
 */
class PasskeyEnrolmentCeremonyTest extends TestCase {
	/**
	 * @var PasskeyChallengeStore&MockObject
	 */
	private $challenges;

	/**
	 * @var WebAuthnVerifier&MockObject
	 */
	private $verifier;

	/**
	 * @var IRequest&MockObject
	 */
	private $request;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * Fresh collaborators for each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->challenges = $this->createMock(PasskeyChallengeStore::class);
		$this->verifier = $this->createMock(WebAuthnVerifier::class);
		$this->request = $this->createMock(IRequest::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The ceremony under test.
	 *
	 * @return PasskeyEnrolmentCeremony
	 */
	private function ceremony(): PasskeyEnrolmentCeremony {
		return new PasskeyEnrolmentCeremony($this->challenges, $this->verifier, $this->request, $this->logger);
	}//end ceremony()

	/**
	 * A taken challenge pair.
	 *
	 * @return array{challenge: string, assertionChallenge: string}
	 */
	private function pending(): array {
		return ['challenge' => 'raw-challenge', 'assertionChallenge' => 'raw-assertion'];
	}//end pending()

	/**
	 * A well-formed enrolment request.
	 *
	 * @return array<string,mixed>
	 */
	private function dto(): array {
		return ['attestation' => ['a' => 1], 'assertion' => ['b' => 2], 'credentialId' => 'cred-1'];
	}//end dto()

	/**
	 * Issuing hands out both challenges as unpadded base64url.
	 *
	 * @return void
	 */
	public function testIssueReturnsBase64UrlChallenges(): void {
		$this->challenges->expects($this->once())->method('issue')->with('alice')->willReturn([
			'challenge' => "\xfb\xff\xfe",
			'assertionChallenge' => 'ab',
		]);

		$this->assertSame(
			['challenge' => '-__-', 'assertionChallenge' => 'YWI'],
			$this->ceremony()->issue('alice')
		);
	}//end testIssueReturnsBase64UrlChallenges()

	/**
	 * Taking passes the stored pair through, and null when nothing is pending.
	 *
	 * @return void
	 */
	public function testTakePassesTheStoredPairThrough(): void {
		$this->challenges->method('take')->willReturnMap([
			['alice', $this->pending()],
			['bob', null],
		]);

		$this->assertSame($this->pending(), $this->ceremony()->take('alice'));
		$this->assertNull($this->ceremony()->take('bob'));
	}//end testTakePassesTheStoredPairThrough()

	/**
	 * The web relying party id drops the port from the server host.
	 *
	 * @return void
	 */
	public function testWebRpIdDropsThePort(): void {
		$this->request->method('getServerHost')->willReturn('cloud.example.org:8443');

		$this->assertSame('cloud.example.org', $this->ceremony()->webRpId());
	}//end testWebRpIdDropsThePort()

	/**
	 * A web credential is verified against the server host.
	 *
	 * @return void
	 */
	public function testVerifyBindsAWebCredentialToTheServerHost(): void {
		$verified = new VerifiedPasskey('cred-1', 'pk', 'aaguid', 3);
		$this->request->method('getServerHost')->willReturn('cloud.example.org:8080');
		$this->verifier->expects($this->once())->method('verifyEnrolment')
			->with(
				'alice',
				'cloud.example.org',
				$this->callback(fn (EnrolmentProof $proof): bool => $proof->challenge === 'raw-challenge'
					&& $proof->assertionChallenge === 'raw-assertion'
					&& $proof->attestation === ['a' => 1]
					&& $proof->assertion === ['b' => 2])
			)->willReturn($verified);

		$this->assertSame($verified, $this->ceremony()->verify('alice', $this->pending(), null, $this->dto()));
	}//end testVerifyBindsAWebCredentialToTheServerHost()

	/**
	 * An extension credential is verified against its own relying party.
	 *
	 * @return void
	 */
	public function testVerifyBindsAnExtensionCredentialToItsOwnRelyingParty(): void {
		$verified = new VerifiedPasskey('cred-1', 'pk', 'aaguid', 0);
		$this->request->expects($this->never())->method('getServerHost');
		$this->verifier->expects($this->once())->method('verifyEnrolment')
			->with('alice', 'ext.example.org', $this->isInstanceOf(EnrolmentProof::class))
			->willReturn($verified);

		$this->assertSame($verified, $this->ceremony()->verify('alice', $this->pending(), 'ext.example.org', $this->dto()));
	}//end testVerifyBindsAnExtensionCredentialToItsOwnRelyingParty()

	/**
	 * Every failed check refuses with the same generic message and logs the real reason.
	 *
	 * @param array|null $pending   The taken pair.
	 * @param array      $dto       The request.
	 * @param string     $reason    The reason the log must carry.
	 * @param bool       $verifies  Whether the verifier is reached.
	 *
	 * @return void
	 */
	#[DataProvider('refusalProvider')]
	public function testEveryFailureRefusesGenericallyAndLogsTheReason(?array $pending, array $dto, string $reason, bool $verifies): void {
		$this->request->method('getServerHost')->willReturn('cloud.example.org');
		if ($verifies === true) {
			$this->verifier->method('verifyEnrolment')->willReturn(new VerifiedPasskey('cred-1', 'pk', 'aaguid', 0));
		} else {
			$this->verifier->expects($this->never())->method('verifyEnrolment');
		}

		$this->logger->expects($this->once())->method('warning')->with(
			'Passkey enrolment refused for {uid}: {reason}',
			['app' => 'keepiq', 'uid' => 'alice', 'reason' => $reason]
		);

		try {
			$this->ceremony()->verify('alice', $pending, null, $dto);
			$this->fail('The enrolment should have been refused');
		} catch (InvalidArgumentException $exception) {
			$this->assertSame('The passkey could not be verified', $exception->getMessage());
		}
	}//end testEveryFailureRefusesGenericallyAndLogsTheReason()

	/**
	 * The refusal cases.
	 *
	 * @return array<string, array{0: array|null, 1: array, 2: string, 3: bool}>
	 */
	public static function refusalProvider(): array {
		$pending = ['challenge' => 'raw-challenge', 'assertionChallenge' => 'raw-assertion'];
		$dto = ['attestation' => ['a' => 1], 'assertion' => ['b' => 2], 'credentialId' => 'cred-1'];

		return [
			'no pending challenge' => [null, $dto, 'no pending or an expired enrolment challenge', false],
			'attestation missing' => [$pending, ['assertion' => ['b' => 2], 'credentialId' => 'cred-1'], 'attestation or assertion missing', false],
			'assertion missing' => [$pending, ['attestation' => ['a' => 1], 'credentialId' => 'cred-1'], 'attestation or assertion missing', false],
			'attestation not a list' => [$pending, ['attestation' => 'x', 'assertion' => ['b' => 2], 'credentialId' => 'cred-1'], 'attestation or assertion missing', false],
			'assertion not a list' => [$pending, ['attestation' => ['a' => 1], 'assertion' => 'x', 'credentialId' => 'cred-1'], 'attestation or assertion missing', false],
			'credential id differs' => [$pending, ['credentialId' => 'other'] + $dto, 'credential id differs from the attested one', true],
			'credential id absent' => [$pending, ['attestation' => ['a' => 1], 'assertion' => ['b' => 2]], 'credential id differs from the attested one', true],
		];
	}//end refusalProvider()

	/**
	 * A verifier refusal is logged with its own message and surfaced generically.
	 *
	 * @return void
	 */
	public function testAVerifierRefusalIsLoggedAndSurfacedGenerically(): void {
		$this->request->method('getServerHost')->willReturn('cloud.example.org');
		$this->verifier->method('verifyEnrolment')->willThrowException(new PasskeyVerificationException('bad attestation'));
		$this->logger->expects($this->once())->method('warning')->with(
			'Passkey enrolment refused for {uid}: {reason}',
			['app' => 'keepiq', 'uid' => 'alice', 'reason' => 'bad attestation']
		);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The passkey could not be verified');
		$this->ceremony()->verify('alice', $this->pending(), null, $this->dto());
	}//end testAVerifierRefusalIsLoggedAndSurfacedGenerically()
}//end class
