<?php

/**
 * Unit tests for the web passkey unlock ceremony over mocked collaborators.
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

use InvalidArgumentException;
use OCA\Keepiq\Db\EnrolledCredential;
use OCA\Keepiq\Db\PasskeyCredential;
use OCA\Keepiq\Exception\PasskeyVerificationException;
use OCA\Keepiq\Service\PasskeyCeremony;
use OCA\Keepiq\Service\PasskeyChallengeStore;
use OCA\Keepiq\Service\PasskeyEnrolmentCeremony;
use OCA\Keepiq\Service\PasskeyUnlockCeremony;
use OCA\Keepiq\Service\WebAuthnVerifier;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An unlock is verified against the credential's own relying party and
 * every failure is refused with one generic message.
 */
#[CoversClass(PasskeyUnlockCeremony::class)]
#[UsesClass(PasskeyCredential::class)]
#[UsesClass(EnrolledCredential::class)]
#[UsesClass(PasskeyCeremony::class)]
#[AllowMockObjectsWithoutExpectations]
class PasskeyUnlockCeremonyTest extends TestCase {
	private PasskeyChallengeStore&MockObject $challenges;

	private WebAuthnVerifier&MockObject $verifier;

	/**
	 * The refusal reasons logged.
	 *
	 * @var string[]
	 */
	private array $refusals = [];

	private PasskeyUnlockCeremony $ceremony;

	/**
	 * The ceremony over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->challenges = $this->createMock(PasskeyChallengeStore::class);
		$this->verifier = $this->createMock(WebAuthnVerifier::class);
		$enrolment = $this->createStub(PasskeyEnrolmentCeremony::class);
		$enrolment->method('webRpId')->willReturn('cloud.example');
		$enrolment->method('b64url')->willReturnCallback(static fn (string $raw): string => 'b64:' . $raw);
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message, array $context): void {
			$this->refusals[] = $context['reason'];
		});

		$this->ceremony = new PasskeyUnlockCeremony(
			challenges: $this->challenges,
			verifier: $this->verifier,
			enrolment: $enrolment,
			logger: $logger,
		);
	}//end setUp()

	/**
	 * A credential of the given client kind.
	 *
	 * @param string $clientKind web or extension
	 *
	 * @return PasskeyCredential
	 */
	private static function credential(string $clientKind): PasskeyCredential {
		$credential = new PasskeyCredential();
		$credential->setClientKind($clientKind);
		$credential->setRpId('ext.example');
		$credential->setCredentialId('cred-1');
		$credential->setPublicKey('pk');
		$credential->setSignCount(3);
		return $credential;
	}//end credential()

	/**
	 * Expect the generic refusal.
	 *
	 * @param callable $call The refused call
	 *
	 * @return void
	 */
	private function assertRefused(callable $call): void {
		try {
			$call();
		} catch (InvalidArgumentException $exception) {
			$this->assertSame('The passkey could not be verified', $exception->getMessage());
			return;
		}

		$this->fail('The call was not refused');
	}//end assertRefused()

	/**
	 * The challenge is issued encoded and taken raw.
	 *
	 * @return void
	 */
	public function testIssuesAndTakesTheChallenge(): void {
		$this->challenges->expects($this->once())->method('issueUnlock')->with('alice')->willReturn('RAW');
		$this->challenges->expects($this->once())->method('takeUnlock')->with('alice')->willReturn('RAW');

		$this->assertSame('b64:RAW', $this->ceremony->issue(uid: 'alice'));
		$this->assertSame('RAW', $this->ceremony->take(uid: 'alice'));
	}//end testIssuesAndTakesTheChallenge()

	/**
	 * The credential id is the assertion's non-empty string rawId.
	 *
	 * @return void
	 */
	public function testCredentialIdOfTheAssertion(): void {
		$this->assertSame('raw-1', $this->ceremony->credentialIdOf(assertion: ['rawId' => 'raw-1']));
		$this->assertSame('', $this->ceremony->credentialIdOf(assertion: ['rawId' => '']));
		$this->assertSame('', $this->ceremony->credentialIdOf(assertion: ['rawId' => 12]));
		$this->assertSame('', $this->ceremony->credentialIdOf(assertion: []));
	}//end testCredentialIdOfTheAssertion()

	/**
	 * A web credential verifies against the server host, an extension
	 * credential against its own relying party.
	 *
	 * @return void
	 */
	public function testVerifiesAgainstTheCredentialsRelyingParty(): void {
		$this->verifier->expects($this->exactly(2))->method('verifyUnlock')
			->willReturnCallback(static fn (PasskeyCeremony $ceremony, string $challenge, array $assertion, EnrolledCredential $enrolled): int => match ($ceremony->rpId) {
				'cloud.example' => 10 + $enrolled->counter,
				'ext.example' => 20 + $enrolled->counter,
			});

		$this->assertSame(13, $this->ceremony->verify(uid: 'alice', challenge: 'C', credential: self::credential(clientKind: 'web'), assertion: []));
		$this->assertSame(23, $this->ceremony->verify(uid: 'alice', challenge: 'C', credential: self::credential(clientKind: 'extension'), assertion: []));
		$this->assertSame([], $this->refusals);
	}//end testVerifiesAgainstTheCredentialsRelyingParty()

	/**
	 * A missing challenge, missing credential or failed verification is refused.
	 *
	 * @return void
	 */
	public function testRefusesAFailedUnlock(): void {
		$this->verifier->expects($this->once())->method('verifyUnlock')
			->willThrowException(new PasskeyVerificationException('bad signature'));

		$this->assertRefused(fn () => $this->ceremony->verify(uid: 'alice', challenge: null, credential: self::credential(clientKind: 'web'), assertion: []));
		$this->assertRefused(fn () => $this->ceremony->verify(uid: 'alice', challenge: 'C', credential: null, assertion: []));
		$this->assertRefused(fn () => $this->ceremony->verify(uid: 'alice', challenge: 'C', credential: self::credential(clientKind: 'web'), assertion: []));

		$this->assertSame(
			['no pending or an expired unlock challenge', 'the assertion names no offered passkey', 'bad signature'],
			$this->refusals
		);
	}//end testRefusesAFailedUnlock()
}//end class
