<?php

/**
 * FederatedShareService refusals: federation off, an unknown recipient, a
 * missing secret, a sanitised-away suspend reason and a partner removal that
 * meets shares no longer active.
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
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\Secret;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Exception\NotFoundException;
use OCA\Keepiq\Service\FederatedNotificationDelivery;
use OCA\Keepiq\Service\FederatedShareAuditTrail;
use OCA\Keepiq\Service\FederatedShareMessenger;
use OCA\Keepiq\Service\FederatedShareService;
use OCA\Keepiq\Service\FederatedShareSources;
use OCA\Keepiq\Service\FederationPartnerService;
use OCA\Keepiq\Service\FederationRootService;
use OCA\Keepiq\Service\PartnerRecipient;
use OCA\Keepiq\Service\PartnerShareRevoker;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Federation\ICloudIdManager;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(FederatedShareService::class)]
#[UsesClass(FederatedShare::class)]
#[UsesClass(Secret::class)]
#[UsesClass(StringPrimaryKey::class)]
#[UsesClass(PartnerShareRevoker::class)]
#[UsesClass(PartnerRecipient::class)]
class FederatedShareServiceGapsTest extends TestCase {
	private const FINGERPRINT = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

	/**
	 * The share rows.
	 *
	 * @var FederatedShareMapper&MockObject
	 */
	private FederatedShareMapper&MockObject $mapper;

	/**
	 * The secret sources.
	 *
	 * @var FederatedShareSources&MockObject
	 */
	private FederatedShareSources&MockObject $sources;

	/**
	 * Federation support.
	 *
	 * @var FederationRootService&MockObject
	 */
	private FederationRootService&MockObject $root;

	/**
	 * Cloud id resolution.
	 *
	 * @var ICloudIdManager&MockObject
	 */
	private ICloudIdManager&MockObject $cloudIds;

	/**
	 * The audit trail.
	 *
	 * @var FederatedShareAuditTrail&MockObject
	 */
	private FederatedShareAuditTrail&MockObject $audit;

	/**
	 * The service under test.
	 *
	 * @return FederatedShareService
	 */
	private function service(): FederatedShareService {
		$this->mapper = $this->createMock(originalClassName: FederatedShareMapper::class);
		$this->sources = $this->createMock(originalClassName: FederatedShareSources::class);
		$this->root = $this->createMock(originalClassName: FederationRootService::class);
		$this->cloudIds = $this->createMock(originalClassName: ICloudIdManager::class);
		$this->audit = $this->createMock(originalClassName: FederatedShareAuditTrail::class);

		return new FederatedShareService(
			shareMapper: $this->mapper,
			sources: $this->sources,
			partners: $this->createMock(originalClassName: FederationPartnerService::class),
			root: $this->root,
			cloudIdManager: $this->cloudIds,
			messenger: $this->createMock(originalClassName: FederatedShareMessenger::class),
			random: $this->createMock(originalClassName: ISecureRandom::class),
			delivery: $this->createMock(originalClassName: FederatedNotificationDelivery::class),
			audit: $this->audit,
		);
	}//end service()

	/**
	 * Alice's own secret.
	 *
	 * @return Secret
	 */
	private function secret(): Secret {
		$secret = new Secret();
		$secret->setId('s-1');
		$secret->setOwnerType('user');
		$secret->setOwnerId('alice');

		return $secret;
	}//end secret()

	/**
	 * Without federation support nothing is shared and no secret is read.
	 *
	 * @return void
	 */
	public function testCreateRefusesWhenFederationIsUnavailable(): void {
		$service = $this->service();
		$this->root->method('isSupported')->willReturn(false);
		$this->sources->expects($this->never())->method('find');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('federation_unavailable');
		$service->create(secretId: 's-1', userId: 'alice', recipient: new PartnerRecipient(cloudId: 'bob@b.example', certFingerprint: self::FINGERPRINT), ciphertext: ['key' => 'K']);
	}//end testCreateRefusesWhenFederationIsUnavailable()

	/**
	 * A secret that does not exist reads as not found.
	 *
	 * @return void
	 */
	public function testCreateReportsAMissingSecretAsNotFound(): void {
		$service = $this->service();
		$this->root->method('isSupported')->willReturn(true);
		$this->sources->method('find')->with('s-404')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(NotFoundException::class);
		$this->expectExceptionMessage('Secret not found');
		$service->create(secretId: 's-404', userId: 'alice', recipient: new PartnerRecipient(cloudId: 'bob@b.example', certFingerprint: self::FINGERPRINT), ciphertext: ['key' => 'K']);
	}//end testCreateReportsAMissingSecretAsNotFound()

	/**
	 * A cloud id that does not resolve is reported as `unknown_recipient`.
	 *
	 * @return void
	 */
	public function testCreateReportsAnUnresolvableRecipient(): void {
		$service = $this->service();
		$this->root->method('isSupported')->willReturn(true);
		$this->sources->method('find')->willReturn($this->secret());
		$this->cloudIds->expects($this->once())->method('resolveCloudId')->with('not a cloud id')
			->willThrowException(new InvalidArgumentException('bad'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('unknown_recipient');
		$service->create(secretId: 's-1', userId: 'alice', recipient: new PartnerRecipient(cloudId: 'not a cloud id', certFingerprint: self::FINGERPRINT), ciphertext: ['key' => 'K']);
	}//end testCreateReportsAnUnresolvableRecipient()

	/**
	 * A reason with nothing left after sanitising is recorded as `unverified`.
	 *
	 * @return void
	 */
	public function testSuspendFallsBackToUnverifiedForAnEmptyReason(): void {
		$service = $this->service();
		$row = new FederatedShare();
		$row->setId('fs-1');
		$row->setOwnerId('alice');
		$row->setStatus(FederatedShare::STATUS_ACTIVE);
		$this->mapper->method('findById')->willReturn($row);
		$this->mapper->method('updateIfActive')->willReturn(1);
		$this->audit->expects($this->once())->method('recordOutbound')->with(
			$this->anything(),
			$row,
			'alice',
			['reason' => 'unverified'],
		);

		$result = $service->suspend(shareId: 'fs-1', userId: 'alice', reason: '123 !!');

		$this->assertSame(expected: FederatedShare::STATUS_SUSPENDED, actual: $result->getStatus());
	}//end testSuspendFallsBackToUnverifiedForAnEmptyReason()

	/**
	 * A partner removal counts only the shares it actually suspended.
	 *
	 * @return void
	 */
	public function testSuspendForPartnerSkipsSharesNoLongerActive(): void {
		$service = $this->service();
		$live = new FederatedShare();
		$live->setId('fs-live');
		$gone = new FederatedShare();
		$gone->setId('fs-gone');
		$this->mapper->method('findByPartner')->with(partnerId: 'p-1')->willReturn([$gone, $live]);
		$this->mapper->method('updateIfActive')->willReturnCallback(
			callback: static fn (FederatedShare $share): int => ($share->getId() === 'fs-live' ? 1 : 0)
		);
		$this->audit->expects($this->once())->method('recordOutbound');

		$this->assertSame(expected: 1, actual: $service->suspendForPartner(partnerId: 'p-1'));
	}//end testSuspendForPartnerSkipsSharesNoLongerActive()
}//end class
