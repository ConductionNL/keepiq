<?php

/**
 * Unit tests for PasskeyService (passkey-vault-login §5.1).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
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

namespace OCA\Keepiq\Tests\Unit\Service;

use OCA\Keepiq\Service\EnrolmentProof;
use OCA\Keepiq\Db\EnrolledCredential;
use InvalidArgumentException;
use OCA\Keepiq\Db\EncryptionSuite;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\PasskeyCredential;
use OCA\Keepiq\Db\PasskeyMapper;
use OCA\Keepiq\Exception\PasskeyVerificationException;
use OCA\Keepiq\Service\PasskeyCeremony;
use OCA\Keepiq\Service\PasskeyChallengeStore;
use OCA\Keepiq\Service\PasskeyEnrolmentCeremony;
use OCA\Keepiq\Service\ExtensionAppPassword;
use OCA\Keepiq\Service\ExtensionChallengeStore;
use OCA\Keepiq\Service\ExtensionPasskeyCeremony;
use OCA\Keepiq\Service\PasskeyService;
use OCA\Keepiq\Service\TrustedExtensionOrigins;
use OCA\Keepiq\Service\PasskeyUnlockCeremony;
use OCA\Keepiq\Service\VerifiedPasskey;
use OCA\Keepiq\Service\WebAuthnVerifier;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the passkey vault-login service.
 */
class PasskeyServiceTest extends TestCase {
	private PasskeyService $service;

	private PasskeyMapper&MockObject $mapper;

	private EncryptionSuiteMapper&MockObject $suiteMapper;

	private PasskeyChallengeStore&MockObject $challenges;

	private WebAuthnVerifier&MockObject $verifier;

	private IRequest&MockObject $request;

	private LoggerInterface&MockObject $logger;

	/**
	 * The token id of the request's app password, or null.
	 *
	 * @var int|null
	 */
	private ?int $tokenId = null;

	private ExtensionChallengeStore&MockObject $extensionChallenges;

	/**
	 * Build the service over mocked mappers with a suite at epoch 3, a
	 * pending challenge pair, and a verifier that accepts the ceremony and
	 * reports the attestation's own credential id.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->mapper = $this->createMock(originalClassName: PasskeyMapper::class);
		$this->suiteMapper = $this->createMock(originalClassName: EncryptionSuiteMapper::class);

		$suite = new EncryptionSuite();
		$suite->setUnlockKeyEpoch(3);
		$this->suiteMapper->method('findActiveByOwner')->willReturn($suite);

		$this->challenges = $this->createMock(originalClassName: PasskeyChallengeStore::class);
		$this->challenges->method('take')->willReturn(['challenge' => 'C1', 'assertionChallenge' => 'C2']);
		$this->challenges->method('issueUnlock')->willReturn('U1');
		$this->verifier = $this->createMock(originalClassName: WebAuthnVerifier::class);
		$this->verifier->method('verifyEnrolment')->willReturnCallback(
			static fn (string $uid, string $rpId, EnrolmentProof $proof) => new VerifiedPasskey(
				credentialId: (string)($proof->attestation['id'] ?? ''),
				publicKey: 'PK',
				aaguid: '00112233-4455-6677-8899-aabbccddeeff',
				counter: 1,
			)
		);
		$this->request = $this->createMock(originalClassName: IRequest::class);
		$this->request->method('getServerHost')->willReturn('cloud.example.com:8443');
		$this->logger = $this->createMock(originalClassName: LoggerInterface::class);
		$this->extensionChallenges = $this->createMock(originalClassName: ExtensionChallengeStore::class);
		$this->extensionChallenges->method('issue')->willReturn(['challenge' => 'X1', 'assertionChallenge' => 'X2']);
		$this->extensionChallenges->method('take')->willReturn(['challenge' => 'X1', 'assertionChallenge' => 'X2']);

		$this->service = $this->service(challenges: $this->challenges, verifier: $this->verifier);
	}//end setUp()

	/**
	 * The service over the given challenge store and verifier.
	 *
	 * @param PasskeyChallengeStore $challenges The challenge store
	 * @param WebAuthnVerifier $verifier The verifier
	 *
	 * @return PasskeyService
	 */
	private function service(PasskeyChallengeStore $challenges, WebAuthnVerifier $verifier): PasskeyService {
		$enrolment = new PasskeyEnrolmentCeremony(
			challenges: $challenges,
			verifier: $verifier,
			request: $this->request,
			logger: $this->logger,
		);

		$appPassword = $this->createMock(originalClassName: ExtensionAppPassword::class);
		$appPassword->method('tokenId')->willReturnCallback(fn (): ?int => $this->tokenId);
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(true);
		$appConfig->method('getValueString')->willReturn('[]');

		return new PasskeyService(
			mapper: $this->mapper,
			suiteMapper: $this->suiteMapper,
			ceremony: $enrolment,
			unlockCeremony: new PasskeyUnlockCeremony(
				challenges: $challenges,
				verifier: $verifier,
				enrolment: $enrolment,
				logger: $this->logger,
			),
			extension: new ExtensionPasskeyCeremony(
				appPassword: $appPassword,
				challenges: $this->extensionChallenges,
				origins: new TrustedExtensionOrigins(appConfig: $appConfig),
				verifier: $verifier,
				web: $enrolment,
				mapper: $this->mapper,
				dispatcher: $this->createMock(originalClassName: IEventDispatcher::class),
				logger: $this->logger,
			),
		);
	}//end service()

	/**
	 * An enrolment request whose ceremony names the given credential.
	 *
	 * @param string $credentialId The credential id
	 * @param array<string,mixed> $extra Further fields
	 *
	 * @return array<string,mixed>
	 */
	private static function enrolment(string $credentialId, array $extra = []): array {
		return $extra + [
			'credentialId' => $credentialId,
			'prfSalt' => 's',
			'wrappedUnlockKey' => 'e',
			'attestation' => ['id' => $credentialId],
			'assertion' => ['id' => $credentialId],
		];
	}//end enrolment()

	/**
	 * A credential owned by alice.
	 *
	 * @param string $id The credential id
	 * @param int $epoch The unlock-key epoch it targets
	 *
	 * @return PasskeyCredential
	 */
	private function makeCredential(string $id, int $epoch = 3): PasskeyCredential {
		$credential = new PasskeyCredential();
		$credential->setId($id);
		$credential->setOwnerId('alice');
		$credential->setCredentialId('cred-' . $id);
		$credential->setPublicKey('PK');
		$credential->setPrfSalt('salt');
		$credential->setWrappedUnlockKey('envelope');
		$credential->setUnlockKeyEpoch($epoch);
		$credential->setStatus('active');

		return $credential;
	}//end makeCredential()

	/**
	 * Enrollment binds the envelope to the CURRENT suite epoch and rejects
	 * a missing envelope (§5.1 / §2.5).
	 *
	 * @return void
	 */
	public function testEnrollBindsCurrentEpoch(): void {
		$this->mapper->method('findByCredentialId')->willReturn(null);
		$this->mapper->expects($this->once())->method('insert')->willReturnArgument(0);

		$credential = $this->service->enroll(
			uid: 'alice',
			dto: self::enrolment(credentialId: 'cred-x', extra: ['label' => 'Touch ID']),
		);

		$this->assertSame(3, $credential->getUnlockKeyEpoch());
		$this->assertSame('alice', $credential->getOwnerId());
	}//end testEnrollBindsCurrentEpoch()

	/**
	 * Enrollment without a wrapped envelope is rejected (§2.5).
	 *
	 * @return void
	 */
	public function testEnrollRejectsMissingEnvelope(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->service->enroll(uid: 'alice', dto: ['credentialId' => 'x', 'prfSalt' => 'y']);
	}//end testEnrollRejectsMissingEnvelope()

	/**
	 * A duplicate credential id is rejected (§enrollment).
	 *
	 * @return void
	 */
	public function testEnrollRejectsDuplicate(): void {
		$this->mapper->method('findByCredentialId')->willReturn($this->makeCredential('dup'));
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(InvalidArgumentException::class);
		$this->service->enroll(
			uid: 'alice',
			dto: self::enrolment(credentialId: 'cred-dup'),
		);
	}//end testEnrollRejectsDuplicate()

	/**
	 * loginOptions returns only epoch-current, verified credentials, without
	 * any envelope, and marks a trailing-epoch credential and one without a
	 * verified public key stale (§2.2 / §D4).
	 *
	 * @return void
	 */
	public function testLoginOptionsRefusesStaleEpoch(): void {
		$current = $this->makeCredential('cur', 3);
		$old = $this->makeCredential('old', 2);
		$unverified = $this->makeCredential('unv', 3);
		$unverified->setPublicKey('');
		$this->mapper->method('findActiveByOwner')->willReturn([$current, $old, $unverified]);

		// The trailing-epoch credential is marked stale (an update).
		$staled = [];
		$this->mapper->method('update')->willReturnCallback(static function (PasskeyCredential $c) use (&$staled) {
			$staled[] = [$c->getId(), $c->getStatus()];

			return $c;
		});

		$options = $this->service->loginOptions('alice');

		$this->assertCount(1, $options['credentials']);
		$this->assertSame(
			['id' => 'cur', 'credentialId' => 'cred-cur', 'prfSalt' => 'salt', 'unlockKeyEpoch' => 3],
			$options['credentials'][0]
		);
		$this->assertSame([['old', 'stale'], ['unv', 'stale']], $staled);
		$this->assertSame(3, $options['unlockKeyEpoch']);
		$this->assertSame('VTE', $options['challenge']);
		$this->assertStringNotContainsString('envelope', (string)json_encode($options));
	}//end testLoginOptionsRefusesStaleEpoch()

	/**
	 * Revoke enforces the owner guard — a stranger cannot delete another
	 * user's passkey (§5.1 IDOR).
	 *
	 * @return void
	 */
	public function testRevokeRejectsCrossOwner(): void {
		$this->mapper->method('findById')->willReturn($this->makeCredential('c1'));
		$this->mapper->expects($this->never())->method('delete');

		$this->expectException(InvalidArgumentException::class);
		$this->service->revoke(uid: 'mallory', id: 'c1');
	}//end testRevokeRejectsCrossOwner()

	/**
	 * The owner can revoke their own passkey (§5.1).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/extension-biometric-unlock/spec.md#scenario-revoking-a-lost-laptops-extension-credential
	 */
	public function testRevokeByOwner(): void {
		$credential = $this->makeCredential('c1');
		$this->mapper->method('findById')->willReturn($credential);
		$this->mapper->expects($this->once())->method('delete')->with($credential);

		$this->service->revoke(uid: 'alice', id: 'c1');
	}//end testRevokeByOwner()

	/**
	 * A password change marks all the owner's envelopes stale; a
	 * compromise rotation deletes them all (§D4).
	 *
	 * @return void
	 */
	public function testStalenessAndRotationHooks(): void {
		$this->mapper->expects($this->once())->method('markOwnerStale')->with('alice');
		$this->service->markStaleOnPasswordChange('alice');

		$this->mapper->expects($this->once())->method('deleteByOwner')->with('alice');
		$this->service->deleteAllOnRotation('alice');
	}//end testStalenessAndRotationHooks()

	/**
	 * A missing credential surfaces as DoesNotExist, never a silent pass
	 * (§5.1).
	 *
	 * @return void
	 */
	public function testRevokeMissingThrows(): void {
		$this->mapper->method('findById')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(DoesNotExistException::class);
		$this->service->revoke(uid: 'alice', id: 'missing');
	}//end testRevokeMissingThrows()

	/**
	 * A credential of a given client kind and relying party.
	 *
	 * @param string $id The credential id
	 * @param string $kind web or extension
	 * @param string|null $rpId The relying party id
	 *
	 * @return PasskeyCredential
	 */
	private function makeClientCredential(string $id, string $kind, ?string $rpId, ?int $tokenId = null): PasskeyCredential {
		$credential = $this->makeCredential($id);
		$credential->setClientKind($kind);
		$credential->setRpId($rpId);
		$credential->setTokenId($tokenId);

		return $credential;
	}//end makeClientCredential()

	/**
	 * The web app never receives an extension credential. The extension
	 * receives only the credentials bound to the app password it
	 * authenticated with and to this server's host, and without an app
	 * password it receives neither a challenge nor a credential.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/extension-biometric-unlock/spec.md#requirement-extension-credentials-are-visible-and-revocable-in-the-web-app
	 * @spec openspec/changes/extension-passkey-enrolment/specs/extension-passkey-trust/spec.md#requirement-extension-credentials-follow-their-app-password
	 */
	public function testLoginOptionsSeparatesWebAndExtensionCredentials(): void {
		$this->mapper->method('findActiveByOwner')->willReturn([
			$this->makeClientCredential('web1', 'web', null),
			$this->makeClientCredential('ext1', 'extension', 'cloud.example.com', 7),
			$this->makeClientCredential('ext2', 'extension', 'cloud.example.com', 8),
			$this->makeClientCredential('ext3', 'extension', 'abcdefghijklmnop', 7),
		]);

		$web = $this->service->loginOptions('alice');
		$this->assertSame(['web1'], array_column($web['credentials'], 'id'));

		$this->tokenId = 7;
		$extension = $this->service->loginOptions(uid: 'alice', client: 'extension');
		$this->assertSame(['ext1'], array_column($extension['credentials'], 'id'));
		$this->assertSame('cloud.example.com', $extension['rpId']);
		$this->assertSame('WDE', $extension['challenge']);
		$this->assertStringNotContainsString('envelope', (string)json_encode($extension));

		$this->tokenId = null;
		$noAppPassword = $this->service->loginOptions(uid: 'alice', client: 'extension');
		$this->assertSame([], $noAppPassword['credentials']);
		$this->assertNull($noAppPassword['challenge']);
	}//end testLoginOptionsSeparatesWebAndExtensionCredentials()

	/**
	 * Enrolment stores the client kind; an extension enrolment from a request
	 * without an app password, and an unknown kind, are refused.
	 *
	 * @return void
	 */
	public function testEnrollStoresClientKindAndRpId(): void {
		$this->mapper->method('findByCredentialId')->willReturn(null);
		$this->mapper->method('insert')->willReturnArgument(0);

		$web = $this->service->enroll(uid: 'alice', dto: self::enrolment(credentialId: 'w'));
		$this->assertSame('web', $web->getClientKind());
		$this->assertSame('web', $web->jsonSerialize()['clientKind']);

		foreach ([['clientKind' => 'extension'], ['clientKind' => 'desktop']] as $extra) {
			try {
				$this->service->enroll(uid: 'alice', dto: self::enrolment(credentialId: 'x', extra: $extra));
				$this->fail('enrol accepted ' . json_encode($extra));
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}//end testEnrollStoresClientKindAndRpId()

	/**
	 * Golden: each refusal of an enrolment, in check order, with its message,
	 * none of them reaching the duplicate lookup.
	 *
	 * @return void
	 */
	public function testEnrollRefusesInCheckOrder(): void {
		$this->mapper->expects($this->never())->method('findByCredentialId');
		$this->mapper->expects($this->never())->method('insert');
		$this->verifier->expects($this->never())->method('verifyEnrolment');
		$base = self::enrolment(credentialId: 'c');
		$cases = [
			[['prfSalt' => ''] + $base, 'credentialId, prfSalt and wrappedUnlockKey are required'],
			[['credentialId' => '', 'clientKind' => 'desktop'] + $base, 'credentialId, prfSalt and wrappedUnlockKey are required'],
			[['clientKind' => 'desktop'] + $base, 'clientKind must be web or extension'],
			[['clientKind' => 'extension', 'prfSalt' => ''] + $base, 'credentialId, prfSalt and wrappedUnlockKey are required'],
			[['clientKind' => 'extension'] + $base, 'The passkey could not be verified'],
		];
		foreach ($cases as [$dto, $message]) {
			try {
				$this->service->enroll(uid: 'alice', dto: $dto);
				$this->fail('enrolled ' . json_encode($dto));
			} catch (InvalidArgumentException $exception) {
				$this->assertSame($message, $exception->getMessage());
			}
		}
	}//end testEnrollRefusesInCheckOrder()

	/**
	 * Golden: an enrolment stores every field it was given, an empty client
	 * kind as web and empty optional fields as null, as an active credential.
	 *
	 * @return void
	 */
	public function testEnrollStoresEveryField(): void {
		$this->mapper->expects($this->once())->method('findByCredentialId')->with('alice', 'c')->willReturn(null);
		$this->mapper->method('insert')->willReturnArgument(0);

		$credential = $this->service->enroll(
			uid: 'alice',
			dto: self::enrolment(
				credentialId: 'c',
				extra: ['publicKey' => 'CLAIMED', 'aaguid' => 'CLAIMED', 'label' => '', 'transports' => 'usb,nfc', 'clientKind' => ''],
			),
		);

		$this->assertSame(
			['alice', 'c', 'PK', 's', 'e', 3, null, 'usb,nfc', '00112233-4455-6677-8899-aabbccddeeff', 'web', null, 'active', 1],
			[
				$credential->getOwnerId(), $credential->getCredentialId(), $credential->getPublicKey(), $credential->getPrfSalt(),
				$credential->getWrappedUnlockKey(), $credential->getUnlockKeyEpoch(), $credential->getLabel(), $credential->getTransports(),
				$credential->getAaguid(), $credential->getClientKind(), $credential->getRpId(), $credential->getStatus(),
				$credential->getSignCount(),
			]
		);
		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $credential->getId());
		$this->assertNotNull($credential->getCreatedAt());
	}//end testEnrollStoresEveryField()

	/**
	 * A service whose challenge store returns the given pending pair and
	 * whose verifier is the given mock.
	 *
	 * @param array{challenge: string, assertionChallenge: string}|null $pending The pending pair
	 * @param WebAuthnVerifier&MockObject $verifier The verifier
	 *
	 * @return PasskeyService
	 */
	private function serviceWith(?array $pending, WebAuthnVerifier&MockObject $verifier): PasskeyService {
		$challenges = $this->createMock(originalClassName: PasskeyChallengeStore::class);
		$challenges->expects($this->once())->method('take')->with('alice')->willReturn($pending);

		return $this->service(challenges: $challenges, verifier: $verifier);
	}//end serviceWith()

	/**
	 * Assert an enrolment is refused with the generic message, logged with
	 * its reason, and stores nothing.
	 *
	 * @param PasskeyService $service The service
	 * @param array<string,mixed> $dto The enrolment request
	 * @param string $reason The logged reason
	 *
	 * @return void
	 */
	private function assertRefused(PasskeyService $service, array $dto, string $reason): void {
		$this->mapper->expects($this->never())->method('insert');
		$this->logger->expects($this->once())->method('warning')->with(
			$this->anything(),
			$this->callback(static fn (array $context): bool => $context['reason'] === $reason && $context['uid'] === 'alice')
		);

		try {
			$service->enroll(uid: 'alice', dto: $dto);
			$this->fail('enrolled without a verified ceremony');
		} catch (InvalidArgumentException $exception) {
			$this->assertSame('The passkey could not be verified', $exception->getMessage());
		}
	}//end assertRefused()

	/**
	 * Without a pending (unexpired, same-user) challenge the enrolment is
	 * refused before the ceremony is even looked at.
	 *
	 * @return void
	 */
	public function testEnrollRefusesWithoutAPendingChallenge(): void {
		$verifier = $this->createMock(originalClassName: WebAuthnVerifier::class);
		$verifier->expects($this->never())->method('verifyEnrolment');

		$this->assertRefused(
			service: $this->serviceWith(pending: null, verifier: $verifier),
			dto: self::enrolment(credentialId: 'c'),
			reason: 'no pending or an expired enrolment challenge',
		);
	}//end testEnrollRefusesWithoutAPendingChallenge()

	/**
	 * An enrolment without its attestation or proof assertion is refused.
	 *
	 * @return void
	 */
	public function testEnrollRefusesWithoutTheCeremony(): void {
		$verifier = $this->createMock(originalClassName: WebAuthnVerifier::class);
		$verifier->expects($this->never())->method('verifyEnrolment');

		$this->assertRefused(
			service: $this->serviceWith(pending: ['challenge' => 'C1', 'assertionChallenge' => 'C2'], verifier: $verifier),
			dto: ['credentialId' => 'c', 'prfSalt' => 's', 'wrappedUnlockKey' => 'e', 'attestation' => ['id' => 'c']],
			reason: 'attestation or assertion missing',
		);
	}//end testEnrollRefusesWithoutTheCeremony()

	/**
	 * A ceremony the verifier refuses is refused and logged with the failed
	 * check; the web relying party is the server host without its port and
	 * the verifier gets the taken challenge pair.
	 *
	 * @return void
	 */
	public function testEnrollRefusesAFailedVerification(): void {
		$verifier = $this->createMock(originalClassName: WebAuthnVerifier::class);
		$verifier->expects($this->once())->method('verifyEnrolment')
			->with('alice', 'cloud.example.com', new EnrolmentProof(challenge: 'C1', assertionChallenge: 'C2', attestation: ['id' => 'c'], assertion: ['id' => 'c']))
			->willThrowException(new PasskeyVerificationException('Invalid signature.'));

		$this->assertRefused(
			service: $this->serviceWith(pending: ['challenge' => 'C1', 'assertionChallenge' => 'C2'], verifier: $verifier),
			dto: self::enrolment(credentialId: 'c'),
			reason: 'Invalid signature.',
		);
	}//end testEnrollRefusesAFailedVerification()

	/**
	 * A claimed credential id other than the attested one is refused: the
	 * envelope would be wrapped for a credential that was never proven.
	 *
	 * @return void
	 */
	public function testEnrollRefusesACredentialIdOtherThanTheAttestedOne(): void {
		$verifier = $this->createMock(originalClassName: WebAuthnVerifier::class);
		$verifier->method('verifyEnrolment')->willReturn(new VerifiedPasskey('attested', 'PK', 'aaguid', 1));

		$this->assertRefused(
			service: $this->serviceWith(pending: ['challenge' => 'C1', 'assertionChallenge' => 'C2'], verifier: $verifier),
			dto: self::enrolment(credentialId: 'claimed'),
			reason: 'credential id differs from the attested one',
		);
	}//end testEnrollRefusesACredentialIdOtherThanTheAttestedOne()

	/**
	 * An extension credential is verified with the extension step list
	 * against this server's host, whatever rpId the client names, under a
	 * random user handle, and is bound to the request's app password.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/extension-passkey-enrolment/specs/extension-biometric-unlock/spec.md#requirement-enrol-a-platform-passkey-for-extension-unlock
	 */
	public function testEnrollVerifiesAnExtensionAgainstTheServerHost(): void {
		$this->tokenId = 7;
		$verifier = $this->createMock(originalClassName: WebAuthnVerifier::class);
		$verifier->expects($this->once())->method('verifyEnrolment')
			->with(
				$this->logicalNot($this->equalTo('alice')),
				'cloud.example.com',
				$this->callback(static fn (EnrolmentProof $proof): bool => $proof->challenge === 'X1' && $proof->assertionChallenge === 'X2'),
				true,
			)
			->willReturn(new VerifiedPasskey('c', 'PK', 'aaguid', 1));
		$this->mapper->method('insert')->willReturnArgument(0);

		$credential = $this->service(challenges: $this->challenges, verifier: $verifier)->enroll(
			uid: 'alice',
			dto: self::enrolment(credentialId: 'c', extra: ['clientKind' => 'extension', 'rpId' => 'abcdefghijklmnop']),
		);

		$this->assertSame('extension', $credential->getClientKind());
		$this->assertSame('cloud.example.com', $credential->getRpId());
		$this->assertSame(7, $credential->getTokenId());
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', (string)$credential->getUserHandle());
	}//end testEnrollVerifiesAnExtensionAgainstTheServerHost()

	/**
	 * The challenge pair is spent by a request that fails its field checks,
	 * so a refused attempt cannot leave it open for a retry.
	 *
	 * @return void
	 */
	public function testEnrollSpendsTheChallengeOnARefusedRequest(): void {
		$verifier = $this->createMock(originalClassName: WebAuthnVerifier::class);
		$service = $this->serviceWith(pending: ['challenge' => 'C1', 'assertionChallenge' => 'C2'], verifier: $verifier);

		$this->expectException(InvalidArgumentException::class);
		$service->enroll(uid: 'alice', dto: ['credentialId' => 'c']);
	}//end testEnrollSpendsTheChallengeOnARefusedRequest()

	/**
	 * The enrolment challenge pair is issued through the store and returned
	 * base64url-encoded.
	 *
	 * @return void
	 */
	public function testEnrolmentChallengeIssuesThroughTheStore(): void {
		$challenges = $this->createMock(originalClassName: PasskeyChallengeStore::class);
		$challenges->expects($this->once())->method('issue')->with('alice')
			->willReturn(['challenge' => "\xfb\xff", 'assertionChallenge' => "\x00\x01"]);
		$service = $this->service(challenges: $challenges, verifier: $this->verifier);

		$this->assertSame(['challenge' => '-_8', 'assertionChallenge' => 'AAE'], $service->enrolmentChallenge(uid: 'alice'));
	}//end testEnrolmentChallengeIssuesThroughTheStore()

	/**
	 * A web credential is always verified against the server host, never a
	 * relying party the client names.
	 *
	 * @return void
	 */
	public function testEnrollBindsAWebCredentialToTheServerHost(): void {
		$verifier = $this->createMock(originalClassName: WebAuthnVerifier::class);
		$verifier->expects($this->once())->method('verifyEnrolment')
			->with('alice', 'cloud.example.com')
			->willReturn(new VerifiedPasskey('c', 'PK', 'aaguid', 1));
		$this->mapper->method('insert')->willReturnArgument(0);

		$this->serviceWith(pending: ['challenge' => 'C1', 'assertionChallenge' => 'C2'], verifier: $verifier)->enroll(
			uid: 'alice',
			dto: self::enrolment(credentialId: 'c', extra: ['rpId' => 'evil.test']),
		);
	}//end testEnrollBindsAWebCredentialToTheServerHost()
	/**
	 * The owner's credentials are listed straight from the mapper.
	 *
	 * @return void
	 */
	public function testListForOwnerReturnsTheMapperRows(): void {
		$rows = [$this->makeCredential(id: 'p1'), $this->makeCredential(id: 'p2')];
		$this->mapper->expects($this->once())->method('findByOwner')->with('alice')->willReturn($rows);

		$this->assertSame($rows, $this->service->listForOwner(uid: 'alice'));
	}//end testListForOwnerReturnsTheMapperRows()

	/**
	 * The extension's enrolment challenge is issued server-side, bound to
	 * the request's app password, with the relying party and a user handle.
	 *
	 * @return void
	 */
	public function testEnrolmentChallengeForTheExtensionIsBoundToTheAppPassword(): void {
		$this->tokenId = 7;
		$extensionChallenges = $this->createMock(originalClassName: ExtensionChallengeStore::class);
		$extensionChallenges->expects($this->once())->method('issue')->with('alice', 7, 'enrol')
			->willReturn(['challenge' => "\xfb\xff", 'assertionChallenge' => "\x00\x01"]);
		$this->extensionChallenges = $extensionChallenges;
		$service = $this->service(challenges: $this->challenges, verifier: $this->verifier);

		$issued = $service->enrolmentChallenge(uid: 'alice', client: 'extension');

		$this->assertSame('-_8', $issued['challenge']);
		$this->assertSame('AAE', $issued['assertionChallenge']);
		$this->assertSame('cloud.example.com', $issued['rpId']);
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $issued['userHandle']);
	}//end testEnrolmentChallengeForTheExtensionIsBoundToTheAppPassword()

	/**
	 * A verified web unlock releases the answering credential's envelope
	 * and stores its new counter and last-used stamp.
	 *
	 * @return void
	 */
	public function testUnlockReleasesTheEnvelopeOfTheAnsweringCredential(): void {
		$other = $this->makeCredential(id: 'p0');
		$credential = $this->makeCredential(id: 'p1');
		$credential->setClientKind('web');
		$credential->setSignCount(4);
		$this->mapper->method('findActiveByOwner')->with('alice')->willReturn([$other, $credential]);
		$this->challenges->expects($this->once())->method('takeUnlock')->with('alice')->willReturn('U-raw');
		$assertion = ['rawId' => 'cred-p1'];
		$this->verifier->expects($this->once())->method('verifyUnlock')
			->with(new PasskeyCeremony(uid: 'alice', rpId: 'cloud.example.com', extension: false), 'U-raw', $assertion, new EnrolledCredential(credentialId: 'cred-p1', publicKey: 'PK', counter: 4))
			->willReturn(9);
		$this->mapper->expects($this->once())->method('update')->with($this->identicalTo($credential));

		$released = $this->service->unlock(uid: 'alice', assertion: $assertion);

		$this->assertSame(['id' => 'p1', 'credentialId' => 'cred-p1', 'wrappedUnlockKey' => 'envelope', 'unlockKeyEpoch' => 3], $released);
		$this->assertSame(9, $credential->getSignCount());
		$this->assertNotNull($credential->getLastUsedAt());
	}//end testUnlockReleasesTheEnvelopeOfTheAnsweringCredential()

	/**
	 * An assertion naming no offered credential (or no credential at all) is
	 * refused before the verifier runs, and nothing is written; an empty id
	 * never matches a credential stored without one.
	 *
	 * @return void
	 */
	public function testUnlockRefusesAnAssertionNamingNoOfferedCredential(): void {
		$blank = $this->makeCredential(id: 'p2');
		$blank->setCredentialId('');
		$this->mapper->method('findActiveByOwner')->willReturn([$this->makeCredential(id: 'p1'), $blank]);
		$this->challenges->method('takeUnlock')->willReturn('U-raw');
		$this->verifier->expects($this->never())->method('verifyUnlock');
		$this->mapper->expects($this->never())->method('update');

		foreach ([['rawId' => 'cred-other'], ['rawId' => ''], []] as $assertion) {
			try {
				$this->service->unlock(uid: 'alice', assertion: $assertion);
				$this->fail('An assertion naming no offered credential must be refused');
			} catch (InvalidArgumentException $exception) {
				$this->assertNotSame('', $exception->getMessage());
			}
		}
	}//end testUnlockRefusesAnAssertionNamingNoOfferedCredential()

	/**
	 * The extension unlock takes the challenge of the request's app
	 * password, offers only that app password's credentials and verifies
	 * with the extension step list under the credential's user handle.
	 *
	 * @return void
	 */
	public function testUnlockByTheExtensionVerifiesTheAppPasswordCredential(): void {
		$this->tokenId = 7;
		$extensionChallenges = $this->createMock(originalClassName: ExtensionChallengeStore::class);
		$extensionChallenges->expects($this->once())->method('take')->with('alice', 7, 'unlock')
			->willReturn(['challenge' => 'X1', 'assertionChallenge' => null]);
		$this->extensionChallenges = $extensionChallenges;

		$web = $this->makeCredential(id: 'p1');
		$credential = $this->makeCredential(id: 'e1');
		$credential->setClientKind('extension');
		$credential->setTokenId(7);
		$credential->setRpId('cloud.example.com');
		$credential->setUserHandle('handle');
		$credential->setSignCount(5);
		$this->mapper->method('findActiveByOwner')->willReturn([$web, $credential]);
		$assertion = ['rawId' => 'cred-e1'];
		$verifier = $this->createMock(originalClassName: WebAuthnVerifier::class);
		$verifier->expects($this->once())->method('verifyUnlock')
			->with(new PasskeyCeremony(uid: 'handle', rpId: 'cloud.example.com', extension: true), 'X1', $assertion, new EnrolledCredential(credentialId: 'cred-e1', publicKey: 'PK', counter: 5))
			->willReturn(6);
		$this->mapper->expects($this->once())->method('update')->with($this->identicalTo($credential));

		$released = $this->service(challenges: $this->challenges, verifier: $verifier)
			->unlock(uid: 'alice', assertion: $assertion, client: 'extension');

		$this->assertSame('e1', $released['id']);
		$this->assertSame('envelope', $released['wrappedUnlockKey']);
		$this->assertSame(6, $credential->getSignCount());
	}//end testUnlockByTheExtensionVerifiesTheAppPasswordCredential()

	/**
	 * Recording a use stamps the owner's credential; a missing or foreign
	 * credential is ignored without a write.
	 *
	 * @return void
	 */
	public function testRecordUseStampsOnlyAnOwnedCredential(): void {
		$owned = $this->makeCredential(id: 'p1');
		$foreign = $this->makeCredential(id: 'p2');
		$foreign->setOwnerId('bob');
		$this->mapper->method('findById')->willReturnCallback(
			static fn (string $id): PasskeyCredential => match ($id) {
				'p1' => $owned,
				'p2' => $foreign,
				default => throw new DoesNotExistException('missing'),
			}
		);
		$this->mapper->expects($this->once())->method('update')->with($this->identicalTo($owned));

		$this->service->recordUse(uid: 'alice', id: 'missing');
		$this->service->recordUse(uid: 'alice', id: 'p2');
		$this->service->recordUse(uid: 'alice', id: 'p1');

		$this->assertNotNull($owned->getLastUsedAt());
		$this->assertNull($foreign->getLastUsedAt());
	}//end testRecordUseStampsOnlyAnOwnedCredential()

	/**
	 * Without an active suite the epoch defaults to 1.
	 *
	 * @return void
	 */
	public function testLoginOptionsDefaultToEpochOneWithoutASuite(): void {
		$this->suiteMapper = $this->createMock(originalClassName: EncryptionSuiteMapper::class);
		$this->suiteMapper->method('findActiveByOwner')->willThrowException(new DoesNotExistException('none'));
		$this->mapper->method('findActiveByOwner')->willReturn([$this->makeCredential(id: 'p1', epoch: 1)]);

		$options = $this->service(challenges: $this->challenges, verifier: $this->verifier)->loginOptions(uid: 'alice');

		$this->assertSame(1, $options['unlockKeyEpoch']);
		$this->assertCount(1, $options['credentials']);
		$this->assertSame(1, $options['credentials'][0]['unlockKeyEpoch']);
	}//end testLoginOptionsDefaultToEpochOneWithoutASuite()
}//end class
