<?php

/**
 * Unit tests for a pull that cannot reach the sender.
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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Federation;

use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Db\StringPrimaryKey;
use OCA\Keepiq\Service\FederatedSharePuller;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\OCM\Events\OCMEndpointRequestEvent;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Any failure before the sender answers is the one opaque `pull_failed`.
 */
#[CoversClass(FederatedSharePuller::class)]
#[UsesClass(FederatedInbound::class)]
#[UsesClass(FederationPartner::class)]
#[UsesTrait(StringPrimaryKey::class)]
class FederatedSharePullerTest extends TestCase {

	/**
	 * Skip on a Nextcloud without the OCM endpoint requests of Nextcloud 33.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (class_exists(OCMEndpointRequestEvent::class) === false) {
			$this->markTestSkipped(message: 'Federation needs the OCM APIs of Nextcloud 33 or later.');
		}
	}//end setUp()

	/**
	 * A request to the sender's OCM endpoint that throws is reported as pull_failed, without its cause.
	 *
	 * @return void
	 */
	public function testARequestThatThrowsIsAFailedPull(): void {
		$row = new FederatedInbound();
		$row->setRecipientUid('bob');
		$row->setPartnerId('partner-1');
		$row->setRemoteShareId('share/1');
		$row->setSharedSecretEnc('enc');
		$partner = new FederationPartner();
		$partner->setBaseUrl('https://alice.example');
		$partners = $this->createStub(FederationPartnerMapper::class);
		$partners->method('findById')->willReturnMap([['partner-1', $partner]]);
		$bob = $this->createStub(ICloudId::class);
		$bob->method('getId')->willReturn('bob@bob.example');
		$cloudIds = $this->createStub(ICloudIdManager::class);
		$cloudIds->method('getCloudId')->willReturnMap([['bob', null, $bob]]);
		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('decrypt')->willReturnMap([['enc', 'plain-secret']]);
		$ocm = $this->createMock(IOCMDiscoveryService::class);
		$ocm->expects($this->once())->method('requestRemoteOcmEndpoint')
			->with($this->anything(), 'https://alice.example', $this->stringEndsWith('/shares/share%2F1'))
			->willThrowException(new RuntimeException('TLS handshake failed for https://alice.example'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('pull_failed');

		(new FederatedSharePuller(partnerMapper: $partners, ocmDiscovery: $ocm, crypto: $crypto, cloudIdManager: $cloudIds))->pull(row: $row);
	}//end testARequestThatThrowsIsAFailedPull()
}//end class
