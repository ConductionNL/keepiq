<?php

/**
 * FederatedDeclineReceiver edges: a second decline, a share gone or changed
 * while it was read, an unverifiable signature and an empty share id.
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

use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\FederatedDeclineReceiver;
use OCA\Keepiq\Service\FederatedShareAuditTrail;
use OCA\Keepiq\Service\FederationPartnerService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\IIncomingSignedRequest;
use OCP\Share\Exceptions\ShareNotFound;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(FederatedDeclineReceiver::class)]
#[UsesClass(FederatedShare::class)]
#[UsesClass(FederationPartner::class)]
#[UsesTrait(StringPrimaryKey::class)]
#[AllowMockObjectsWithoutExpectations]
class FederatedDeclineReceiverGapsTest extends TestCase {

	private const SHARE_ID = 'share-1';

	private const SHARED_SECRET = 'the-shared-secret';

	/**
	 * The shareMapper under test or mocked
	 *
	 * @var FederatedShareMapper&Stub
	 */
	private FederatedShareMapper&MockObject $shareMapper;

	/**
	 * The ocm under test or mocked
	 *
	 * @var IOCMDiscoveryService&MockObject
	 */
	private IOCMDiscoveryService&Stub $ocm;

	/**
	 * The audit under test or mocked
	 *
	 * @var FederatedShareAuditTrail&MockObject
	 */
	private FederatedShareAuditTrail&MockObject $audit;

	/**
	 * The receiver under test or mocked
	 *
	 * @var FederatedDeclineReceiver
	 */
	private FederatedDeclineReceiver $receiver;

	/**
	 * A receiver whose partner and signature checks pass for the share.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		if (interface_exists(IIncomingSignedRequest::class) === false) {
			$this->markTestSkipped(message: 'Signed OCM requests need Nextcloud 33 or later.');
		}

		$this->shareMapper = $this->createMock(FederatedShareMapper::class);
		$this->ocm = $this->createStub(IOCMDiscoveryService::class);
		$this->audit = $this->createMock(FederatedShareAuditTrail::class);

		$signed = $this->createStub(IIncomingSignedRequest::class);
		$signed->method('getOrigin')->willReturn('cloud.partner.example');
		$this->ocm->method('getIncomingSignedRequest')->willReturn($signed);

		$partner = new FederationPartner();
		$partner->setId('p-1');
		$partners = $this->createStub(FederationPartnerService::class);
		$partners->method('outboundPartnerForRemote')->willReturn($partner);

		$this->receiver = new FederatedDeclineReceiver(
			shareMapper: $this->shareMapper,
			partners: $partners,
			ocmDiscovery: $this->ocm,
			audit: $this->audit,
		);
	}//end setUp()

	/**
	 * A share as the database holds it.
	 *
	 * @param string $status The share status
	 *
	 * @return FederatedShare
	 */
	private function share(string $status): FederatedShare {
		$row = new FederatedShare();
		$row->setId(self::SHARE_ID);
		$row->setSourceSecretId('src');
		$row->setRecipientCloudId('bob@cloud.partner.example');
		$row->setPartnerId('p-1');
		$row->setKey('CIPHER');
		$row->setSharedSecretHash(hash('sha256', self::SHARED_SECRET));
		$row->setStatus($status);
		$row->setNotifyAttempts(0);

		return $row;
	}//end share()

	/**
	 * A second decline of a declined share writes nothing and records nothing.
	 *
	 * @return void
	 */
	public function testASecondDeclineChangesNothing(): void {
		$this->shareMapper->method('findById')->willReturn($this->share(status: FederatedShare::STATUS_DECLINED));
		$this->shareMapper->expects($this->never())->method('updateIfStatus');
		$this->audit->expects($this->never())->method('recordOutbound');

		$this->assertSame(expected: [], actual: $this->receiver->handle(providerId: self::SHARE_ID, notification: ['sharedSecret' => self::SHARED_SECRET]));
	}//end testASecondDeclineChangesNothing()

	/**
	 * A decline whose write loses and whose row is then gone ends quietly.
	 *
	 * @return void
	 */
	public function testADeclineOfAShareGoneMeanwhileEndsQuietly(): void {
		$calls = 0;
		$this->shareMapper->method('findById')->willReturnCallback(
			function () use (&$calls): FederatedShare {
				$calls++;
				if ($calls > 1) {
					throw new DoesNotExistException('gone');
				}

				return $this->share(status: FederatedShare::STATUS_ACTIVE);
			}
		);
		$this->shareMapper->expects($this->once())->method('updateIfStatus')->willReturn(0);
		$this->audit->expects($this->never())->method('recordOutbound');

		$this->assertSame(expected: [], actual: $this->receiver->handle(providerId: self::SHARE_ID, notification: ['sharedSecret' => self::SHARED_SECRET]));
		$this->assertSame(expected: 2, actual: $calls);
	}//end testADeclineOfAShareGoneMeanwhileEndsQuietly()

	/**
	 * A resume whose write loses twice, the row still declined on the
	 * reread, is refused as an ended share.
	 *
	 * @return void
	 */
	public function testAResumeThatLosesTwiceIsRefused(): void {
		$this->shareMapper->method('findById')->willReturnCallback(
			fn (): FederatedShare => $this->share(status: FederatedShare::STATUS_DECLINED)
		);
		$this->shareMapper->method('findBySourceSecret')->willReturn([]);
		$this->shareMapper->expects($this->exactly(count: 2))->method('updateIfStatus')->willReturn(0);
		$this->audit->expects($this->never())->method('recordOutbound');

		$this->expectException(exception: ShareNotFound::class);
		$this->receiver->resume(providerId: self::SHARE_ID, notification: ['sharedSecret' => self::SHARED_SECRET]);
	}//end testAResumeThatLosesTwiceIsRefused()

	/**
	 * A signature that cannot be checked refuses the request.
	 *
	 * @return void
	 */
	public function testAnUncheckableSignatureIsRefused(): void {
		$ocm = $this->createStub(IOCMDiscoveryService::class);
		$ocm->method('getIncomingSignedRequest')->willThrowException(new RuntimeException('bad signature'));
		$receiver = new FederatedDeclineReceiver(
			shareMapper: $this->shareMapper,
			partners: $this->createStub(FederationPartnerService::class),
			ocmDiscovery: $ocm,
			audit: $this->audit,
		);
		$this->shareMapper->method('findById')->willReturn($this->share(status: FederatedShare::STATUS_ACTIVE));
		$this->shareMapper->expects($this->never())->method('updateIfStatus');

		$this->expectException(exception: ShareNotFound::class);
		$receiver->handle(providerId: self::SHARE_ID, notification: ['sharedSecret' => self::SHARED_SECRET]);
	}//end testAnUncheckableSignatureIsRefused()

	/**
	 * An empty share id names no recipient and reads nothing.
	 *
	 * @return void
	 */
	public function testAnEmptyShareIdHasNoRecipient(): void {
		$this->shareMapper->expects($this->never())->method('findById');

		$this->assertSame(expected: '', actual: $this->receiver->recipientOf(presented: self::SHARED_SECRET, notification: ['providerId' => '']));
	}//end testAnEmptyShareIdHasNoRecipient()
}//end class
