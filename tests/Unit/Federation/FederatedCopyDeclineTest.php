<?php

/**
 * A recipient who deletes the read-only copy they accepted declines the
 * share, and the owner's instance learns it at once
 * (sharing-federated-recipients task 4.4, decision of 4 Oct 2026).
 *
 * Bob's side runs through SecretTrashService, the service behind
 * DELETE /api/v1/secrets/{id} and DELETE /api/v1/secrets/{id}/purge; Alice's
 * side through the registered OCM provider, as Nextcloud calls it.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Federation
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-bob-deletes-his-copy
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Federation;

use DateTime;
use OCA\Keepiq\Db\EncryptionSuiteMapper;
use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederatedInboundMapper;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\SecretMapper;
use OCA\Keepiq\Event\Audit\AuditEvent;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Event\Audit\AuditMetadataPolicy;
use OCA\Keepiq\Federation\KeepiqSecretFederationProvider;
use OCA\Keepiq\Service\AuditService;
use OCA\Keepiq\Service\FederatedCopyDeclineService;
use OCA\Keepiq\Service\FederatedCopyService;
use OCA\Keepiq\Service\FederatedDeclineReceiver;
use OCA\Keepiq\Service\FederatedInboundService;
use OCA\Keepiq\Service\FederatedRemoteChangeService;
use OCA\Keepiq\Service\FederatedShareAuditTrail;
use OCA\Keepiq\Service\FederatedSharePuller;
use OCA\Keepiq\Service\FederatedShareReceiver;
use OCA\Keepiq\Service\FederationPartnerService;
use OCA\Keepiq\Service\SecretService;
use OCA\Keepiq\Service\SecretSharingRevoker;
use OCA\Keepiq\Service\SecretTrashService;
use OCA\Keepiq\Service\SecretTypeService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\ICrypto;
use OCP\Security\Signature\IIncomingSignedRequest;
use OCP\Share\Exceptions\ShareNotFound;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/FederationFixtures.php';
require_once __DIR__ . '/OcmDoubles.php';

#[AllowMockObjectsWithoutExpectations]
class FederatedCopyDeclineTest extends TestCase {
	use FederationFixtures;

	private const SHARE_ID = '6d1f6c1e-0000-4000-8000-000000000001';
	private const SHARED_SECRET = 'the-shared-secret';

	private FederatedInbound $inbound;

	private Secret $copy;

	/** What Alice's database holds of her share, or null once it is deleted */
	private ?FederatedShare $outbound;

	/** @var FakeCloudFederationNotification[] */
	private array $sent = [];

	/** @var string[] */
	private array $sentTo = [];

	/** @var AuditEvent[] */
	private array $audit = [];

	private int $pulls = 0;

	/** @var \Closure|null Runs once while the signature of the next request Alice receives is checked */
	private ?\Closure $meanwhile = null;

	/** @var string|null The verified signer of the incoming request */
	private ?string $signer = 'cloud.city.example';

	protected function setUp(): void {
		$this->skipWithoutFederation();
		$this->inbound = new FederatedInbound();
		$this->inbound->setId('in-1');
		$this->inbound->setRecipientUid('bob');
		$this->inbound->setSenderCloudId('alice@cloud.city.example');
		$this->inbound->setPartnerId('p-cloud.city.example');
		$this->inbound->setRemoteShareId(self::SHARE_ID);
		$this->inbound->setName('Supplier portal');
		$this->inbound->setSharedSecretEnc('enc(' . self::SHARED_SECRET . ')');
		$this->inbound->setSecretId('copy-1');
		$this->inbound->setStatus(FederatedInbound::STATUS_ACCEPTED);

		$this->copy = new Secret();
		$this->copy->setId('copy-1');
		$this->copy->setName('Supplier portal');
		$this->copy->setOwnerType('user');
		$this->copy->setOwnerId('bob');
		$this->copy->setReadOnly(true);
		$this->copy->setFederatedSource('alice@cloud.city.example');
		$this->copy->setKey('CIPHER-KEY-FOR-BOB');

		$this->outbound = new FederatedShare();
		$this->outbound->setId(self::SHARE_ID);
		$this->outbound->setSourceSecretId('src');
		$this->outbound->setOwnerId('alice');
		$this->outbound->setRecipientCloudId('bob@cloud.partner.example');
		$this->outbound->setPartnerId('p-cloud.partner.example');
		$this->outbound->setRecipientCertFingerprint(str_repeat('a', 64));
		$this->outbound->setKey('CIPHER-KEY-FOR-BOB');
		$this->outbound->setSharedSecretHash(hash('sha256', self::SHARED_SECRET));
		$this->outbound->setStatus(FederatedShare::STATUS_ACTIVE);
		$this->outbound->setNotifyAttempts(0);
	}

	private function auditTrail(): FederatedShareAuditTrail {
		$dispatcher = $this->createStub(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (AuditEvent $event): void {
				$this->audit[] = $event;
			}
		);

		return new FederatedShareAuditTrail($dispatcher);
	}

	private function ocmSender(): ICloudFederationProviderManager {
		$ocm = $this->createMock(ICloudFederationProviderManager::class);
		$ocm->method('sendCloudNotification')->willReturnCallback(
			function (string $remote, FakeCloudFederationNotification $notification): IResponse {
				$this->sent[] = $notification;
				$this->sentTo[] = $remote;
				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn(201);
				return $response;
			}
		);

		return $ocm;
	}

	private function crypto(): ICrypto {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(
			static fn (string $c): string => ($c === 'undecryptable') ? throw new \RuntimeException('bad key') : substr($c, 4, -1)
		);

		return $crypto;
	}

	private function inboundMapper(): FederatedInboundMapper {
		$mapper = $this->createMock(FederatedInboundMapper::class);
		$mapper->method('findBySecretId')->willReturnCallback(
			fn (string $secretId): array => ($this->inbound->getSecretId() === $secretId) ? [$this->inbound] : []
		);
		$mapper->method('findByRemoteShareId')->willReturnCallback(
			fn (string $remoteId): array => ($remoteId === self::SHARE_ID) ? [$this->inbound] : []
		);
		$mapper->method('findById')->willReturnCallback(
			fn (string $id): FederatedInbound => ($id === $this->inbound->getId()) ? $this->inbound : throw new DoesNotExistException('none')
		);
		$mapper->method('update')->willReturnArgument(0);

		return $mapper;
	}

	/**
	 * Bob's answers under "Incoming from other organisations", with the real
	 * decline service behind them.
	 */
	private function bobsIncoming(): FederatedInboundService {
		return new FederatedInboundService(
			inboundMapper: $this->inboundMapper(),
			copies: $this->createStub(FederatedCopyService::class),
			audit: $this->auditTrail(),
			declines: $this->declines(),
		);
	}

	private function declines(?FederatedCopyService $copies = null): FederatedCopyDeclineService {
		$factory = $this->createStub(ICloudFederationFactory::class);
		$factory->method('getCloudFederationNotification')->willReturnCallback(static fn () => new FakeCloudFederationNotification());

		return new FederatedCopyDeclineService(
			inboundMapper: $this->inboundMapper(),
			crypto: $this->crypto(),
			providerManager: $this->ocmSender(),
			factory: $factory,
			cloudIdManager: $this->cloudIdManager(),
			audit: $this->auditTrail(),
			copies: $copies,
		);
	}

	/**
	 * Bob's trash, with the real decline service behind it.
	 */
	private function bobsTrash(Secret $secret): SecretTrashService {
		$secrets = $this->createStub(SecretService::class);
		$secrets->method('findOwned')->willReturn($secret);
		$secrets->method('inTransaction')->willReturnCallback(static fn (\Closure $write) => $write());
		$audit = $this->createStub(AuditService::class);

		return new SecretTrashService(
			mapper: $this->createStub(SecretMapper::class),
			secretService: $secrets,
			sharingRevoker: $this->createStub(SecretSharingRevoker::class),
			auditService: $audit,
			logger: $this->createStub(LoggerInterface::class),
			federatedDeclines: $this->declines(),
		);
	}

	private function signedBy(): IOCMDiscoveryService {
		$ocm = $this->createMock(IOCMDiscoveryService::class);
		$ocm->method('getIncomingSignedRequest')->willReturnCallback(
			function () {
				if ($this->meanwhile !== null) {
					$meanwhile = $this->meanwhile;
					$this->meanwhile = null;
					$meanwhile();
				}
				if ($this->signer === null) {
					return null;
				}
				$signed = $this->createMock(IIncomingSignedRequest::class);
				$signed->method('getOrigin')->willReturn($this->signer);
				return $signed;
			}
		);
		$ocm->method('requestRemoteOcmEndpoint')->willReturnCallback(
			function (): IResponse {
				$this->pulls++;
				return $this->createStub(IResponse::class);
			}
		);

		return $ocm;
	}

	private function partners(): FederationPartnerService {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(false);
		$mapper = $this->partnerMapper([
			$this->partner('cloud.city.example', true, true),
			$this->partner('cloud.partner.example', true, true),
			$this->partner('cloud.other.example', true, true),
		]);
		$mapper->method('findById')->willReturnCallback(fn (string $id) => $this->partner(substr($id, 2), true, true));

		return new FederationPartnerService($mapper, $this->createStub(IClientService::class), $config);
	}

	/**
	 * Bob's OCM provider (the receiving side).
	 */
	private function bobsProvider(): KeepiqSecretFederationProvider {
		$ocm = $this->signedBy();
		$crypto = $this->crypto();
		$partnerMapper = $this->partnerMapper([$this->partner('cloud.city.example', true, true)]);
		$secrets = $this->createStub(SecretMapper::class);
		$secrets->method('findById')->willReturnCallback(
			fn (string $id): Secret => ($id === $this->copy->getId()) ? $this->copy : throw new DoesNotExistException('none')
		);
		$changes = new FederatedRemoteChangeService(
			inboundMapper: $this->inboundMapper(),
			partners: $this->partners(),
			ocmDiscovery: $ocm,
			crypto: $crypto,
			copies: new FederatedCopyService(
				puller: new FederatedSharePuller($partnerMapper, $ocm, $crypto, $this->cloudIdManager()),
				secretMapper: $secrets,
				suiteMapper: $this->createStub(EncryptionSuiteMapper::class),
				typeService: $this->createStub(SecretTypeService::class),
			),
			audit: $this->auditTrail(),
			declines: $this->declines(),
		);

		return new KeepiqSecretFederationProvider($this->createStub(FederatedShareReceiver::class), $changes);
	}

	/**
	 * Alice's OCM provider (the owner's side).
	 */
	private function alicesProvider(): KeepiqSecretFederationProvider {
		$shares = $this->createStub(FederatedShareMapper::class);
		$shares->method('findById')->willReturnCallback(
			fn (string $id): FederatedShare => ($this->outbound !== null && $id === self::SHARE_ID) ? clone $this->outbound : throw new DoesNotExistException('none')
		);
		$shares->method('deleteIfPending')->willReturnCallback(
			function (FederatedShare $row, string $pending): int {
				if ($this->outbound === null || $this->outbound->getPendingNotification() !== $pending) {
					return 0;
				}

				$this->outbound = null;
				return 1;
			}
		);
		// $this->outbound is what the database holds; a read gets a copy.
		$shares->method('update')->willReturnCallback(
			function (FederatedShare $row): FederatedShare {
				$this->outbound = clone $row;
				return $row;
			}
		);
		$shares->method('updateIfStatus')->willReturnCallback(
			function (FederatedShare $row, string $status, string $ending): int {
				if ($this->outbound === null
					|| $this->outbound->getStatus() !== $status
					|| $this->outbound->getPendingNotification() === $ending
				) {
					return 0;
				}

				$this->outbound = clone $row;
				return 1;
			}
		);

		$changes = $this->createMock(FederatedRemoteChangeService::class);
		$changes->method('senderOf')->willReturn('');
		$changes->expects($this->never())->method('handle');

		return new KeepiqSecretFederationProvider(
			$this->createStub(FederatedShareReceiver::class),
			$changes,
			new FederatedDeclineReceiver(
				shareMapper: $shares,
				partners: $this->partners(),
				ocmDiscovery: $this->signedBy(),
				audit: $this->auditTrail(),
			),
		);
	}

	/**
	 * The audit entries carry identifiers only.
	 */
	private function assertIdentifiersOnly(): void {
		$this->assertNotSame([], $this->audit);
		foreach ($this->audit as $event) {
			$entry = json_encode([$event->getObjectId(), $event->getObjectName(), $event->getMetadata()]);
			foreach (['CIPHER-KEY-FOR-BOB', self::SHARED_SECRET, hash('sha256', self::SHARED_SECRET)] as $secret) {
				$this->assertStringNotContainsString($secret, $entry);
			}
			$this->assertSame([], array_diff(array_keys($event->getMetadata()), AuditMetadataPolicy::WHITELIST[$event->getEventType()]));
		}
	}

	private function assertOneDeclineSent(): void {
		$this->assertCount(1, $this->sent);
		$message = $this->sent[0]->getMessage();
		$this->assertSame('SHARE_DECLINED', $message['notificationType']);
		$this->assertSame('keepiq-secret', $message['resourceType']);
		$this->assertSame(self::SHARE_ID, $message['providerId']);
		$this->assertSame(self::SHARE_ID, $message['notification']['providerId']);
		// The secret itself: Alice's instance holds only its hash.
		$this->assertSame(self::SHARED_SECRET, $message['notification']['sharedSecret']);
		$this->assertSame('cloud.city.example', $this->sentTo[0]);
		$this->assertStringNotContainsString('CIPHER-KEY-FOR-BOB', json_encode($message));
	}

	public function testTrashingAnAcceptedCopyDeclinesTheShareAndTellsTheOwner(): void {
		$this->bobsTrash($this->copy)->trash('copy-1', 'bob');

		$this->assertSame(FederatedInbound::STATUS_DECLINED, $this->inbound->getStatus());
		// The link stays while the copy is in the trash, for a restore.
		$this->assertSame('copy-1', $this->inbound->getSecretId());
		$this->assertOneDeclineSent();
		$this->assertSame(AuditEventTypes::FEDERATED_SHARE_DECLINED, $this->audit[0]->getEventType());
		$this->assertSame('bob', $this->audit[0]->getActorId());
		$this->assertIdentifiersOnly();
	}

	/**
	 * Bob declines a share he never accepted: Alice's instance is told at
	 * once, the same way as when he deletes an accepted copy.
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-bob-declines-a-pending-share
	 */
	public function testDecliningAPendingShareTellsTheOwner(): void {
		$this->inbound->setStatus(FederatedInbound::STATUS_PENDING);
		$this->inbound->setSecretId(null);

		$row = $this->bobsIncoming()->decline('in-1', 'bob');

		$this->assertSame(FederatedInbound::STATUS_DECLINED, $row->getStatus());
		$this->assertOneDeclineSent();
		$this->assertSame(AuditEventTypes::FEDERATED_SHARE_DECLINED, $this->audit[0]->getEventType());
		$this->assertIdentifiersOnly();
	}

	/**
	 * The decline of a pending share reaches Alice's provider and her share
	 * shows declined, with its retries dropped.
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-bob-declines-a-pending-share
	 */
	public function testThePendingDeclineEndsTheOwnersShare(): void {
		$this->inbound->setStatus(FederatedInbound::STATUS_PENDING);
		$this->inbound->setSecretId(null);
		$this->outbound->setPendingNotification('SHARE_UPDATED');
		$this->outbound->setNotifyAttempts(1);
		$this->signer = 'cloud.partner.example';

		$this->bobsIncoming()->decline('in-1', 'bob');
		$message = $this->sent[0]->getMessage();
		$this->audit = [];
		$this->alicesProvider()->notificationReceived($message['notificationType'], $message['providerId'], $message['notification']);

		$this->assertSame(FederatedShare::STATUS_DECLINED, $this->outbound->getStatus());
		$this->assertNull($this->outbound->getPendingNotification());
		$this->assertSame(0, $this->outbound->getNotifyAttempts());
	}

	/**
	 * Only Bob's own pending share can be declined, and a refusal sends nothing.
	 */
	public function testDecliningSomeoneElsesShareSendsNothing(): void {
		$this->inbound->setStatus(FederatedInbound::STATUS_PENDING);
		$this->inbound->setRecipientUid('carol');

		try {
			$this->bobsIncoming()->decline('in-1', 'bob');
			$this->fail('declined another user\'s share');
		} catch (\OCA\Keepiq\Exception\NotFoundException) {
			// Not Bob's.
		}

		$this->assertSame([], $this->sent);
	}

	public function testPurgingACopyThatIsStillAcceptedTellsTheOwner(): void {
		// Trashed before decline existed: the share is still accepted.
		$this->copy->setTrashedAt(new DateTime('2026-10-01T00:00:00Z'));

		$this->bobsTrash($this->copy)->purge('copy-1', 'bob');

		$this->assertSame(FederatedInbound::STATUS_DECLINED, $this->inbound->getStatus());
		$this->assertNull($this->inbound->getSecretId());
		$this->assertOneDeclineSent();
	}

	public function testPurgingAnOrdinarySecretLeavesEveryShareLinked(): void {
		$this->copy->setReadOnly(false);

		$this->declines()->copyPurged($this->copy, 'bob');

		$this->assertSame('copy-1', $this->inbound->getSecretId());
		$this->assertSame(FederatedInbound::STATUS_ACCEPTED, $this->inbound->getStatus());
		$this->assertSame([], $this->sent);
	}

	public function testPurgingLeavesAnotherUsersShareLinked(): void {
		$this->inbound->setRecipientUid('carol');

		$this->declines()->copyPurged($this->copy, 'bob');

		$this->assertSame('copy-1', $this->inbound->getSecretId());
		$this->assertSame([], $this->sent);
	}

	public function testRestoringACopyOfAnotherUsersShareEndsNothingAndSendsNothing(): void {
		$this->inbound->setRecipientUid('carol');
		$this->inbound->setStatus(FederatedInbound::STATUS_DECLINED);

		$this->assertSame(FederatedCopyDeclineService::RESTORE_ENDED, $this->declines()->copyRestored($this->copy, 'bob'));
		$this->assertSame(FederatedInbound::STATUS_DECLINED, $this->inbound->getStatus());
		$this->assertSame([], $this->sent);
	}

	public function testRestoringACopyOfAStillAcceptedShareResumesWithoutTellingTheOwner(): void {
		$this->assertSame(FederatedCopyDeclineService::RESTORE_RESUMED, $this->declines()->copyRestored($this->copy, 'bob'));
		$this->assertSame([], $this->sent);
	}

	public function testATakenBackShareResumesEvenWhenItsPullFails(): void {
		$this->inbound->setStatus(FederatedInbound::STATUS_DECLINED);
		$copies = $this->createMock(FederatedCopyService::class);
		$copies->expects($this->once())->method('refresh')->with(row: $this->inbound)->willThrowException(new \RuntimeException('pull failed'));

		$this->assertSame(FederatedCopyDeclineService::RESTORE_RESUMED, $this->declines($copies)->copyRestored($this->copy, 'bob'));
		$this->assertSame(FederatedInbound::STATUS_ACCEPTED, $this->inbound->getStatus());
		$this->assertCount(1, $this->sent);
		$this->assertSame(AuditEventTypes::FEDERATED_SHARE_ACCEPTED, $this->audit[0]->getEventType());
	}

	public function testAnOwnerThatCannotBeAddressedIsUnreachable(): void {
		$this->inbound->setStatus(FederatedInbound::STATUS_DECLINED);
		$this->inbound->setSharedSecretEnc('undecryptable');

		$declines = $this->declines();
		$this->assertSame(FederatedCopyDeclineService::RESTORE_UNREACHABLE, $declines->copyRestored($this->copy, 'bob'));
		$this->assertFalse($declines->tellOwner($this->inbound));
		$this->assertSame(FederatedInbound::STATUS_DECLINED, $this->inbound->getStatus());
		$this->assertSame([], $this->sent);
	}

	public function testTrashingAnOrdinarySecretTellsNoOne(): void {
		$own = new Secret();
		$own->setId('copy-1');
		$own->setOwnerType('user');
		$own->setOwnerId('bob');
		$own->setReadOnly(false);

		$this->bobsTrash($own)->trash('copy-1', 'bob');

		$this->assertSame(FederatedInbound::STATUS_ACCEPTED, $this->inbound->getStatus());
		$this->assertSame([], $this->sent);
	}

	public function testAnotherUsersShareIsLeftAlone(): void {
		$this->inbound->setRecipientUid('carol');

		$this->bobsTrash($this->copy)->trash('copy-1', 'bob');

		$this->assertSame(FederatedInbound::STATUS_ACCEPTED, $this->inbound->getStatus());
		$this->assertSame([], $this->sent);
	}

	public function testAnUpdateForADeclinedShareRepeatsTheDeclineAndPullsNothing(): void {
		$this->inbound->setStatus(FederatedInbound::STATUS_DECLINED);
		$this->inbound->setSecretId(null);

		$this->bobsProvider()->notificationReceived(
			'SHARE_UPDATED',
			self::SHARE_ID,
			['sharedSecret' => hash('sha256', self::SHARED_SECRET), 'providerId' => self::SHARE_ID],
		);

		$this->assertSame(0, $this->pulls);
		$this->assertOneDeclineSent();
	}

	public function testTheOwnersShareShowsDeclinedAndStopsRetrying(): void {
		// A change that did not arrive yet is waiting for its retry.
		$this->outbound->setPendingNotification('SHARE_UPDATED');
		$this->outbound->setNotifyAttempts(2);
		$this->outbound->setNextNotifyAt(new DateTime('+5 minutes'));
		$this->signer = 'cloud.partner.example';

		$result = $this->alicesProvider()->notificationReceived(
			'SHARE_DECLINED',
			self::SHARE_ID,
			['sharedSecret' => self::SHARED_SECRET, 'providerId' => self::SHARE_ID],
		);

		$this->assertSame([], $result);
		$this->assertSame(FederatedShare::STATUS_DECLINED, $this->outbound->getStatus());
		$this->assertNull($this->outbound->getPendingNotification());
		$this->assertNull($this->outbound->getNextNotifyAt());
		$this->assertSame(AuditEventTypes::FEDERATED_SHARE_RECIPIENT_DECLINED, $this->audit[0]->getEventType());
		$this->assertNull($this->audit[0]->getActorId());
		$this->assertSame(
			['federatedShareId' => self::SHARE_ID, 'recipientCloudId' => 'bob@cloud.partner.example', 'partnerId' => 'p-cloud.partner.example'],
			$this->audit[0]->getMetadata()
		);
		$this->assertIdentifiersOnly();
	}

	public function testTheProviderNamesTheRecipientAsTheSignerOfADecline(): void {
		$provider = $this->alicesProvider();

		$this->assertSame('bob@cloud.partner.example', $provider->getFederationIdFromSharedSecret(self::SHARED_SECRET, ['providerId' => self::SHARE_ID]));
		// The hash Alice keeps is not the secret.
		$this->assertSame('', $provider->getFederationIdFromSharedSecret(hash('sha256', self::SHARED_SECRET), ['providerId' => self::SHARE_ID]));
		$this->assertSame('', $provider->getFederationIdFromSharedSecret(self::SHARED_SECRET, ['providerId' => 'other']));
	}

	/**
	 * The trail says why a revoked share went: the recipient's decline, with
	 * identifiers only and no local actor.
	 */
	private function assertTheDeclineEndedTheRevocation(): void {
		$this->assertCount(1, $this->audit);
		$this->assertSame(AuditEventTypes::FEDERATED_SHARE_RECIPIENT_DECLINED, $this->audit[0]->getEventType());
		$this->assertNull($this->audit[0]->getActorId());
		$this->assertSame(
			['federatedShareId' => self::SHARE_ID, 'recipientCloudId' => 'bob@cloud.partner.example', 'partnerId' => 'p-cloud.partner.example'],
			$this->audit[0]->getMetadata()
		);
		$this->assertIdentifiersOnly();
	}

	/**
	 * A decline for a share whose revocation is still on its way shows the
	 * copy is gone, which is what the unshare was for: the revocation
	 * finishes as a delivered unshare does, and the row goes.
	 */
	public function testADeclineFinishesARevocationOnItsWay(): void {
		$this->outbound->setStatus(FederatedShare::STATUS_REVOKED);
		$this->outbound->setPendingNotification('SHARE_UNSHARED');
		$this->signer = 'cloud.partner.example';

		$result = $this->alicesProvider()->notificationReceived('SHARE_DECLINED', self::SHARE_ID, ['sharedSecret' => self::SHARED_SECRET, 'providerId' => self::SHARE_ID]);

		$this->assertSame([], $result);
		$this->assertNull($this->outbound);
		$this->assertTheDeclineEndedTheRevocation();
	}

	/**
	 * Alice revokes while the signature of Bob's decline is checked (a
	 * partner can stall that check), and the revoke's own unshare fails.
	 * The decline must not replace the revocation: it finishes it.
	 */
	public function testADeclineNeverUndoesARevokeThatLandedMeanwhile(): void {
		$this->signer = 'cloud.partner.example';
		$this->meanwhile = function (): void {
			$this->outbound->setStatus(FederatedShare::STATUS_REVOKED);
			$this->outbound->setPendingNotification('SHARE_UNSHARED');
			$this->outbound->setNotifyAttempts(1);
		};

		$result = $this->alicesProvider()->notificationReceived('SHARE_DECLINED', self::SHARE_ID, ['sharedSecret' => self::SHARED_SECRET, 'providerId' => self::SHARE_ID]);

		$this->assertSame([], $result);
		$this->assertNull($this->outbound);
		$this->assertTheDeclineEndedTheRevocation();
	}

	/**
	 * The retry job gave an update up while the signature of Bob's decline
	 * was checked: the decline still counts.
	 */
	public function testADeclineStillCountsWhenARetryGaveUpMeanwhile(): void {
		$this->signer = 'cloud.partner.example';
		$this->meanwhile = function (): void {
			$this->outbound->setStatus(FederatedShare::STATUS_FAILED);
			$this->outbound->setPendingNotification('SHARE_UPDATED');
		};

		$result = $this->alicesProvider()->notificationReceived('SHARE_DECLINED', self::SHARE_ID, ['sharedSecret' => self::SHARED_SECRET, 'providerId' => self::SHARE_ID]);

		$this->assertSame([], $result);
		$this->assertSame(FederatedShare::STATUS_DECLINED, $this->outbound->getStatus());
		$this->assertNull($this->outbound->getPendingNotification());
		$this->assertCount(1, $this->audit);
		$this->assertSame(AuditEventTypes::FEDERATED_SHARE_RECIPIENT_DECLINED, $this->audit[0]->getEventType());
	}

	/**
	 * @return array<string,array{0:bool}>
	 */
	public static function suspensions(): array {
		return [
			'suspended before the decline' => [false],
			'the owner suspends while the decline is checked' => [true],
		];
	}

	/**
	 * A decline of a suspended share declines it for good (decision of
	 * 25 Nov 2026): its ciphertext goes, so neither Bob's later accept nor
	 * Alice's Resume can serve it again. The trail tells Alice that Bob's
	 * copy is gone and that the share was suspended.
	 *
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-decline-while-suspended-ends-the-share
	 */
	#[DataProvider('suspensions')]
	public function testADeclineEndsASuspendedShareForGood(bool $meanwhile): void {
		$this->signer = 'cloud.partner.example';
		$suspend = function (): void {
			$this->outbound->setStatus(FederatedShare::STATUS_SUSPENDED);
		};
		if ($meanwhile === true) {
			$this->meanwhile = $suspend;
		} else {
			$suspend();
		}

		$provider = $this->alicesProvider();
		$result = $provider->notificationReceived('SHARE_DECLINED', self::SHARE_ID, ['sharedSecret' => self::SHARED_SECRET, 'providerId' => self::SHARE_ID]);

		$this->assertSame([], $result);
		$this->assertSame(
			expected: [FederatedShare::STATUS_DECLINED, null, null, null, null, null],
			actual: [
				$this->outbound->getStatus(),
				$this->outbound->getKey(),
				$this->outbound->getLogin(),
				$this->outbound->getAdditionalFields(),
				$this->outbound->getTotp(),
				$this->outbound->getPasskeys(),
			]
		);
		$this->assertCount(1, $this->audit);
		$this->assertSame(AuditEventTypes::FEDERATED_SHARE_RECIPIENT_DECLINED, $this->audit[0]->getEventType());
		$this->assertNull($this->audit[0]->getActorId());
		$this->assertSame(
			[
				'federatedShareId' => self::SHARE_ID,
				'recipientCloudId' => 'bob@cloud.partner.example',
				'partnerId' => 'p-cloud.partner.example',
				'was' => 'suspended',
			],
			$this->audit[0]->getMetadata()
		);
		$this->assertIdentifiersOnly();

		$this->meanwhile = null;
		$this->expectException(ShareNotFound::class);
		$provider->notificationReceived('SHARE_ACCEPTED', self::SHARE_ID, ['sharedSecret' => self::SHARED_SECRET, 'providerId' => self::SHARE_ID]);
	}

	/**
	 * A revocation whose retries gave up leaves the share failed with the
	 * unshare still pending and never retried: a decline finishes it.
	 */
	public function testADeclineFinishesARevocationThatGaveUp(): void {
		$this->outbound->setStatus(FederatedShare::STATUS_FAILED);
		$this->outbound->setPendingNotification('SHARE_UNSHARED');
		$this->signer = 'cloud.partner.example';

		$result = $this->alicesProvider()->notificationReceived('SHARE_DECLINED', self::SHARE_ID, ['sharedSecret' => self::SHARED_SECRET, 'providerId' => self::SHARE_ID]);

		$this->assertSame([], $result);
		$this->assertNull($this->outbound);
		$this->assertTheDeclineEndedTheRevocation();
	}

	/**
	 * @return array<string,array{0:string|null,1:string,2:string}>
	 */
	public static function refusedDeclines(): array {
		return [
			'unsigned' => [null, self::SHARED_SECRET, self::SHARE_ID],
			'another partner' => ['cloud.other.example', self::SHARED_SECRET, self::SHARE_ID],
			'a stranger' => ['cloud.evil.example', self::SHARED_SECRET, self::SHARE_ID],
			'the hash instead of the secret' => ['cloud.partner.example', hash('sha256', self::SHARED_SECRET), self::SHARE_ID],
			'wrong secret' => ['cloud.partner.example', 'guess', self::SHARE_ID],
			'unknown share' => ['cloud.partner.example', self::SHARED_SECRET, '6d1f6c1e-0000-4000-8000-0000000000ff'],
		];
	}

	#[DataProvider('refusedDeclines')]
	public function testARefusedDeclineChangesNothing(?string $signer, string $secret, string $shareId): void {
		$this->signer = $signer;

		try {
			$this->alicesProvider()->notificationReceived('SHARE_DECLINED', $shareId, ['sharedSecret' => $secret, 'providerId' => $shareId]);
			$this->fail('the decline was applied');
		} catch (ShareNotFound) {
			// The one answer for every refusal.
		}

		$this->assertSame(FederatedShare::STATUS_ACTIVE, $this->outbound->getStatus());
		$this->assertSame([], $this->audit);
	}
}
