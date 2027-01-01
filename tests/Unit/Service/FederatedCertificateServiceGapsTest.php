<?php

/**
 * FederatedCertificateService edges: federation not supported, a payload
 * cloud id that does not resolve, and a failed partner request whose status
 * is read from the exception's response.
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
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\FederatedCertificateService;
use OCA\Keepiq\Service\FederationPartnerAuditTrail;
use OCA\Keepiq\Service\FederationPartnerService;
use OCA\Keepiq\Service\FederationRootService;
use OCA\Keepiq\Service\ShareService;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\OCM\Events\OCMEndpointRequestEvent;
use OCP\OCM\IOCMDiscoveryService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Keepiq\Support\FailedRequestStatus;

#[CoversClass(FederatedCertificateService::class)]
#[UsesClass(FailedRequestStatus::class)]
#[UsesClass(FederationPartner::class)]
#[UsesClass(FederationPartnerAuditTrail::class)]
#[AllowMockObjectsWithoutExpectations]
class FederatedCertificateServiceGapsTest extends TestCase {
	/**
	 * The partner registry.
	 *
	 * @var FederationPartnerService&MockObject
	 */
	private FederationPartnerService&MockObject $partners;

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
	 * The OCM client.
	 *
	 * @var IOCMDiscoveryService&MockObject
	 */
	private IOCMDiscoveryService&MockObject $ocm;

	/**
	 * The service under test.
	 *
	 * @return FederatedCertificateService
	 */
	private function service(): FederatedCertificateService {
		$this->partners = $this->createMock(FederationPartnerService::class);
		$this->root = $this->createMock(FederationRootService::class);
		$this->cloudIds = $this->createMock(ICloudIdManager::class);
		$this->ocm = $this->createMock(IOCMDiscoveryService::class);

		return new FederatedCertificateService(
			partners: $this->partners,
			root: $this->root,
			shareService: $this->createStub(ShareService::class),
			cloudIdManager: $this->cloudIds,
			userManager: $this->createStub(IUserManager::class),
			config: $this->createStub(IConfig::class),
			ocmDiscovery: $this->ocm,
			logger: $this->createStub(LoggerInterface::class),
			partnerMapper: $this->createStub(FederationPartnerMapper::class),
		);
	}//end service()

	/**
	 * Without federation support no partner is even consulted.
	 *
	 * @return void
	 */
	public function testOutboundIsUnavailableWithoutFederationSupport(): void {
		$service = $this->service();
		$this->root->method('isSupported')->willReturn(false);
		$this->partners->expects($this->never())->method('all');

		$this->assertFalse($service->outboundAvailable());
	}//end testOutboundIsUnavailableWithoutFederationSupport()

	/**
	 * A lookup without federation support is refused before resolving the id.
	 *
	 * @return void
	 */
	public function testLookupRefusesWithoutFederationSupport(): void {
		$service = $this->service();
		$this->root->method('isSupported')->willReturn(false);
		$this->cloudIds->expects($this->never())->method('resolveCloudId');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('federation_unavailable');
		$service->lookup(cloudId: 'bob@b.example', userId: 'alice');
	}//end testLookupRefusesWithoutFederationSupport()

	/**
	 * A valid-looking cloud id that fails to resolve gets the unknown answer.
	 *
	 * @return void
	 */
	public function testAnswerIsUnknownWhenTheCloudIdDoesNotResolve(): void {
		$service = $this->service();
		$this->partners->method('inboundPartnerForSigner')->willReturn(new FederationPartner());
		$this->cloudIds->method('isValidCloudId')->willReturn(true);
		$this->cloudIds->expects($this->once())->method('resolveCloudId')->with('bob@a.example')
			->willThrowException(new InvalidArgumentException('bad'));

		$this->assertNull($service->answer(signer: 'https://b.example', payload: ['cloudId' => 'bob@a.example']));
	}//end testAnswerIsUnknownWhenTheCloudIdDoesNotResolve()

	/**
	 * A failed request carrying a 404 response reads as an unknown recipient.
	 *
	 * @return void
	 */
	public function testLookupReadsTheStatusOfAFailedRequest(): void {
		if (class_exists(OCMEndpointRequestEvent::class) === false) {
			$this->markTestSkipped(message: 'Federation needs the OCM APIs of Nextcloud 33 or later.');
		}

		$service = $this->service();
		$this->root->method('isSupported')->willReturn(true);
		$resolved = $this->createStub(ICloudId::class);
		$resolved->method('getRemote')->willReturn('b.example');
		$resolved->method('getId')->willReturn('bob@b.example');
		$this->cloudIds->method('resolveCloudId')->willReturn($resolved);
		$this->cloudIds->method('getCloudId')->willReturn($resolved);
		$partner = new FederationPartner();
		$partner->setBaseUrl('https://b.example');
		$this->partners->method('requireOutboundPartner')->willReturnMap([['b.example', $partner]]);
		$this->ocm->method('requestRemoteOcmEndpoint')->willThrowException(
			new class('not found') extends RuntimeException {
				/**
				 * The response the failure carried.
				 *
				 * @return object
				 */
				public function getResponse(): object {
					return new class {
						/**
						 * Its status.
						 *
						 * @return int
						 */
						public function getStatusCode(): int {
							return 404;
						}
					};
				}
			}
		);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('unknown_recipient');
		$service->lookup(cloudId: 'bob@b.example', userId: 'alice');
	}//end testLookupReadsTheStatusOfAFailedRequest()

	/**
	 * A failure to work out the asking owner's cloud id reads as an
	 * unreachable partner, like a failed request, not as a raw exception.
	 *
	 * @return void
	 */
	public function testAFailingOwnerCloudIdReadsAsAnUnreachablePartner(): void {
		if (class_exists(OCMEndpointRequestEvent::class) === false) {
			$this->markTestSkipped(message: 'Federation needs the OCM APIs of Nextcloud 33 or later.');
		}

		$service = $this->service();
		$this->root->method('isSupported')->willReturn(true);
		$resolved = $this->createStub(ICloudId::class);
		$resolved->method('getRemote')->willReturn('b.example');
		$resolved->method('getId')->willReturn('bob@b.example');
		$this->cloudIds->method('resolveCloudId')->willReturn($resolved);
		$this->cloudIds->method('getCloudId')->willThrowException(new RuntimeException('no cloud id'));
		$partner = new FederationPartner();
		$partner->setBaseUrl('https://b.example');
		$this->partners->method('requireOutboundPartner')->willReturnMap([['b.example', $partner]]);
		$this->ocm->expects($this->never())->method('requestRemoteOcmEndpoint');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('partner_unreachable');
		$service->lookup(cloudId: 'bob@b.example', userId: 'alice');
	}//end testAFailingOwnerCloudIdReadsAsAnUnreachablePartner()
}//end class
