<?php

/**
 * Unit tests for the browser-extension passkey ceremony over mocked
 * collaborators: the binding to the app password, the challenge pairs, the
 * refusals and the audit trail, without the server's WebAuthn library.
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
use OCA\Keepiq\Db\PasskeyMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Exception\PasskeyCounterException;
use OCA\Keepiq\Exception\PasskeyVerificationException;
use OCA\Keepiq\Service\EnrolmentProof;
use OCA\Keepiq\Service\ExtensionAppPassword;
use OCA\Keepiq\Service\ExtensionCeremonySteps;
use OCA\Keepiq\Service\ExtensionChallengeStore;
use OCA\Keepiq\Service\ExtensionPasskeyCeremony;
use OCA\Keepiq\Service\PasskeyCeremony;
use OCA\Keepiq\Service\PasskeyEnrolmentCeremony;
use OCA\Keepiq\Service\TrustedExtensionOrigins;
use OCA\Keepiq\Service\VerifiedPasskey;
use OCA\Keepiq\Service\WebAuthnVerifier;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The extension ceremony binds to the app password, spends its challenges
 * once, and refuses every failed check with one generic message.
 */
#[CoversClass(ExtensionPasskeyCeremony::class)]
#[CoversClass(ExtensionCeremonySteps::class)]
#[UsesClass(AuditEventFactory::class)]
#[UsesClass(AuditEvent::class)]
#[UsesClass(PasskeyCredential::class)]
#[UsesClass(VerifiedPasskey::class)]
#[UsesClass(EnrolledCredential::class)]
#[UsesClass(EnrolmentProof::class)]
#[UsesClass(PasskeyCeremony::class)]
#[AllowMockObjectsWithoutExpectations]
class ExtensionPasskeyCeremonyTest extends TestCase {
	private const UID = 'alice';

	private ExtensionAppPassword&MockObject $appPassword;

	private ExtensionChallengeStore&MockObject $challenges;

	private TrustedExtensionOrigins&MockObject $origins;

	private WebAuthnVerifier&MockObject $verifier;

	private PasskeyEnrolmentCeremony&Stub $web;

	private PasskeyMapper&MockObject $mapper;

	/**
	 * The audit event types dispatched.
	 *
	 * @var string[]
	 */
	private array $audited = [];

	/**
	 * The refusal reasons logged.
	 *
	 * @var string[]
	 */
	private array $refusals = [];

	private ExtensionPasskeyCeremony $ceremony;

	/**
	 * The ceremony over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->appPassword = $this->createMock(ExtensionAppPassword::class);
		$this->challenges = $this->createMock(ExtensionChallengeStore::class);
		$this->origins = $this->createMock(TrustedExtensionOrigins::class);
		$this->verifier = $this->createMock(WebAuthnVerifier::class);
		$this->web = $this->createStub(PasskeyEnrolmentCeremony::class);
		$this->web->method('webRpId')->willReturn('cloud.example');
		$this->web->method('b64url')->willReturnCallback(static fn (string $raw): string => 'b64:' . $raw);
		$this->mapper = $this->createMock(PasskeyMapper::class);

		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event): void {
			$this->audited[] = $event->getEventType();
		});
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message, array $context): void {
			$this->refusals[] = $context['action'] . ': ' . $context['reason'];
		});

		$this->ceremony = new ExtensionPasskeyCeremony(
			appPassword: $this->appPassword,
			challenges: $this->challenges,
			origins: $this->origins,
			verifier: $this->verifier,
			web: $this->web,
			mapper: $this->mapper,
			dispatcher: $dispatcher,
			logger: $logger,
		);
	}//end setUp()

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
			$this->assertContains(AuditEventTypes::PASSKEY_REFUSED, $this->audited);
			return;
		}

		$this->fail('The call was not refused');
	}//end assertRefused()

	/**
	 * An extension credential of the given app password.
	 *
	 * @param int $tokenId The token id
	 *
	 * @return PasskeyCredential
	 */
	private static function credential(int $tokenId): PasskeyCredential {
		$credential = new PasskeyCredential();
		$credential->setTokenId($tokenId);
		$credential->setUserHandle('handle');
		$credential->setCredentialId('cred-1');
		$credential->setPublicKey('pk');
		$credential->setSignCount(4);
		$credential->setStatus('active');
		return $credential;
	}//end credential()

	/**
	 * An enrolment issues the encoded pair, the server host and a handle
	 * derived from the challenge.
	 *
	 * @return void
	 */
	public function testIssuesAnEnrolmentPairBoundToTheAppPassword(): void {
		$this->appPassword->method('tokenId')->willReturnMap([[self::UID, 7]]);
		$this->origins->expects($this->once())->method('trusted')->willReturn(['chrome-extension://abc']);
		$this->challenges->expects($this->once())->method('issue')
			->with(self::UID, 7, 'enrol')
			->willReturn(['challenge' => 'C1', 'assertionChallenge' => 'C2']);

		$issued = $this->ceremony->issueEnrolment(uid: self::UID);

		$expectedHandle = rtrim(strtr(base64_encode(hash_hmac('sha256', 'keepiq-extension-user-handle', 'C1', true)), '+/', '-_'), '=');
		$this->assertSame(
			['challenge' => 'b64:C1', 'assertionChallenge' => 'b64:C2', 'rpId' => 'cloud.example', 'userHandle' => $expectedHandle],
			$issued
		);
		$this->assertSame([], $this->audited);
	}//end testIssuesAnEnrolmentPairBoundToTheAppPassword()

	/**
	 * An enrolment without an app password is refused before any challenge.
	 *
	 * @return void
	 */
	public function testRefusesAnEnrolmentWithoutAnAppPassword(): void {
		$this->appPassword->method('tokenId')->willReturn(null);
		$this->challenges->expects($this->never())->method('issue');

		$this->assertRefused(fn () => $this->ceremony->issueEnrolment(uid: self::UID));
		$this->assertSame(['enrol: the request did not authenticate with an app password'], $this->refusals);
	}//end testRefusesAnEnrolmentWithoutAnAppPassword()

	/**
	 * An enrolment while extension passkeys are closed is refused.
	 *
	 * @return void
	 */
	public function testRefusesAnEnrolmentWhileClosed(): void {
		$this->appPassword->method('tokenId')->willReturn(7);
		$this->origins->method('trusted')->willThrowException(new PasskeyVerificationException('switched off'));
		$this->challenges->expects($this->never())->method('issue');

		$this->assertRefused(fn () => $this->ceremony->issueEnrolment(uid: self::UID));
		$this->assertSame(['enrol: switched off'], $this->refusals);
	}//end testRefusesAnEnrolmentWhileClosed()

	/**
	 * Taking an enrolment spends the pair; without a token or a pair there is none.
	 *
	 * @return void
	 */
	public function testTakesTheEnrolmentPair(): void {
		$this->appPassword->method('tokenId')->willReturnOnConsecutiveCalls(null, 7, 7);
		$this->challenges->expects($this->exactly(2))->method('take')
			->with(self::UID, 7, 'enrol')
			->willReturnOnConsecutiveCalls(null, ['challenge' => 'C1', 'assertionChallenge' => 'C2']);

		$this->assertNull($this->ceremony->takeEnrolment(uid: self::UID));
		$this->assertNull($this->ceremony->takeEnrolment(uid: self::UID));
		$this->assertSame(
			['tokenId' => 7, 'challenge' => 'C1', 'assertionChallenge' => 'C2'],
			$this->ceremony->takeEnrolment(uid: self::UID)
		);
	}//end testTakesTheEnrolmentPair()

	/**
	 * A verified enrolment with the attested credential id is audited and returned.
	 *
	 * @return void
	 */
	public function testVerifiesAnEnrolment(): void {
		$verified = new VerifiedPasskey(credentialId: 'cred-1', publicKey: 'pk', aaguid: 'aa', counter: 0);
		$this->verifier->expects($this->once())->method('verifyEnrolment')
			->willReturnCallback(function (string $uid, string $rpId, EnrolmentProof $proof, bool $extension) use ($verified): VerifiedPasskey {
				$this->assertSame('cloud.example', $rpId);
				$this->assertSame('C1', $proof->challenge);
				$this->assertSame('C2', $proof->assertionChallenge);
				$this->assertTrue($extension);
				return $verified;
			});

		$result = $this->ceremony->verifyEnrolment(
			uid: self::UID,
			pending: ['tokenId' => 7, 'challenge' => 'C1', 'assertionChallenge' => 'C2'],
			dto: ['attestation' => ['a' => 1], 'assertion' => ['b' => 2], 'credentialId' => 'cred-1'],
		);

		$this->assertSame($verified, $result['verified']);
		$this->assertSame(7, $result['tokenId']);
		$this->assertSame('cloud.example', $result['rpId']);
		$this->assertNotSame('', $result['userHandle']);
		$this->assertSame([AuditEventTypes::PASSKEY_ENROLLED], $this->audited);
	}//end testVerifiesAnEnrolment()

	/**
	 * Each failed enrolment check is refused.
	 *
	 * @return void
	 */
	public function testRefusesABrokenEnrolment(): void {
		$pending = ['tokenId' => 7, 'challenge' => 'C1', 'assertionChallenge' => 'C2'];
		$dto = ['attestation' => ['a' => 1], 'assertion' => ['b' => 2], 'credentialId' => 'cred-1'];

		$this->assertRefused(fn () => $this->ceremony->verifyEnrolment(uid: self::UID, pending: null, dto: $dto));
		$this->assertRefused(fn () => $this->ceremony->verifyEnrolment(uid: self::UID, pending: $pending, dto: ['assertion' => ['b' => 2]]));

		$this->verifier->method('verifyEnrolment')->willReturnOnConsecutiveCalls(
			$this->throwException(new PasskeyVerificationException('bad signature')),
			new VerifiedPasskey(credentialId: 'cred-other', publicKey: 'pk', aaguid: 'aa', counter: 0),
		);
		$this->assertRefused(fn () => $this->ceremony->verifyEnrolment(uid: self::UID, pending: $pending, dto: $dto));
		$this->assertRefused(fn () => $this->ceremony->verifyEnrolment(uid: self::UID, pending: $pending, dto: $dto));

		$this->assertSame(
			[
				'enrol: no app password, or no pending or an expired enrolment challenge',
				'enrol: attestation or assertion missing',
				'enrol: bad signature',
				'enrol: credential id differs from the attested one',
			],
			$this->refusals
		);
		$this->assertNotContains(AuditEventTypes::PASSKEY_ENROLLED, $this->audited);
	}//end testRefusesABrokenEnrolment()

	/**
	 * Taking an unlock spends the challenge; without a token or a challenge there is none.
	 *
	 * @return void
	 */
	public function testTakesTheUnlockChallenge(): void {
		$this->appPassword->method('tokenId')->willReturnOnConsecutiveCalls(null, 7, 7);
		$this->challenges->expects($this->exactly(2))->method('take')
			->with(self::UID, 7, 'unlock')
			->willReturnOnConsecutiveCalls(null, ['challenge' => 'U1', 'assertionChallenge' => null]);

		$this->assertNull($this->ceremony->takeUnlock(uid: self::UID));
		$this->assertNull($this->ceremony->takeUnlock(uid: self::UID));
		$this->assertSame(['tokenId' => 7, 'challenge' => 'U1'], $this->ceremony->takeUnlock(uid: self::UID));
	}//end testTakesTheUnlockChallenge()

	/**
	 * An unlock challenge is offered only with an app password while open.
	 *
	 * @return void
	 */
	public function testIssuesAnUnlockOnlyWhileOpen(): void {
		$this->appPassword->method('tokenId')->willReturn(7);
		$this->origins->method('trusted')->willReturnOnConsecutiveCalls(
			$this->throwException(new PasskeyVerificationException('closed')),
			['chrome-extension://abc'],
		);
		$this->challenges->expects($this->once())->method('issue')
			->with(self::UID, 7, 'unlock')
			->willReturn(['challenge' => 'U1', 'assertionChallenge' => null]);

		$this->assertNull($this->ceremony->issueUnlock(uid: self::UID));
		$this->assertSame(
			['tokenId' => 7, 'challenge' => 'b64:U1', 'rpId' => 'cloud.example'],
			$this->ceremony->issueUnlock(uid: self::UID)
		);
	}//end testIssuesAnUnlockOnlyWhileOpen()

	/**
	 * A verified unlock returns the new counter and is audited.
	 *
	 * @return void
	 */
	public function testVerifiesAnUnlock(): void {
		$this->verifier->expects($this->once())->method('verifyUnlock')
			->with(new PasskeyCeremony(uid: 'handle', rpId: 'cloud.example', extension: true), 'U1', ['x' => 1], new EnrolledCredential(credentialId: 'cred-1', publicKey: 'pk', counter: 4))
			->willReturn(5);

		$counter = $this->ceremony->verifyUnlock(
			uid: self::UID,
			pending: ['tokenId' => 7, 'challenge' => 'U1'],
			credential: self::credential(tokenId: 7),
			assertion: ['x' => 1],
		);

		$this->assertSame(5, $counter);
		$this->assertSame([AuditEventTypes::PASSKEY_UNLOCKED], $this->audited);
	}//end testVerifiesAnUnlock()

	/**
	 * An unlock without a challenge, credential or of another app password is refused.
	 *
	 * @return void
	 */
	public function testRefusesAnUnboundUnlock(): void {
		$this->verifier->expects($this->never())->method('verifyUnlock');
		$pending = ['tokenId' => 7, 'challenge' => 'U1'];

		$this->assertRefused(fn () => $this->ceremony->verifyUnlock(uid: self::UID, pending: null, credential: self::credential(tokenId: 7), assertion: []));
		$this->assertRefused(fn () => $this->ceremony->verifyUnlock(uid: self::UID, pending: $pending, credential: null, assertion: []));
		$this->assertRefused(fn () => $this->ceremony->verifyUnlock(uid: self::UID, pending: $pending, credential: self::credential(tokenId: 8), assertion: []));

		$this->assertSame(
			[
				'unlock: no app password, or no pending or an expired unlock challenge',
				'unlock: the assertion names no passkey of this app password',
				'unlock: the assertion names no passkey of this app password',
			],
			$this->refusals
		);
	}//end testRefusesAnUnboundUnlock()

	/**
	 * A counter that did not increase suspends the credential; another
	 * failure only refuses.
	 *
	 * @return void
	 */
	public function testACounterFailureSuspendsTheCredential(): void {
		$this->verifier->method('verifyUnlock')->willReturnOnConsecutiveCalls(
			$this->throwException(new PasskeyCounterException('counter went back')),
			$this->throwException(new PasskeyVerificationException('bad signature')),
		);
		$suspended = self::credential(tokenId: 7);
		$this->mapper->expects($this->once())->method('update')->with($suspended)->willReturnArgument(0);
		$pending = ['tokenId' => 7, 'challenge' => 'U1'];

		$this->assertRefused(fn () => $this->ceremony->verifyUnlock(uid: self::UID, pending: $pending, credential: $suspended, assertion: []));
		$this->assertSame('suspended', $suspended->getStatus());
		$this->assertSame([AuditEventTypes::PASSKEY_SUSPENDED, AuditEventTypes::PASSKEY_REFUSED], $this->audited);

		$other = self::credential(tokenId: 7);
		$this->assertRefused(fn () => $this->ceremony->verifyUnlock(uid: self::UID, pending: $pending, credential: $other, assertion: []));
		$this->assertSame('active', $other->getStatus());
		$this->assertSame(['unlock: counter went back', 'unlock: bad signature'], $this->refusals);
		$this->assertNotContains(AuditEventTypes::PASSKEY_UNLOCKED, $this->audited);
	}//end testACounterFailureSuspendsTheCredential()

	/**
	 * The step lists hold the trusted origins; building them needs the
	 * server's WebAuthn library, constructing them does not.
	 *
	 * @return void
	 */
	public function testStepListsAreBuiltOverTheTrustedOrigins(): void {
		$steps = new ExtensionCeremonySteps(origins: $this->origins);

		$origins = (new \ReflectionProperty(ExtensionCeremonySteps::class, 'origins'))->getValue($steps);
		$this->assertSame($this->origins, $origins);
	}//end testStepListsAreBuiltOverTheTrustedOrigins()
}//end class
