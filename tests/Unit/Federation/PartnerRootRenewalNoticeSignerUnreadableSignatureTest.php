<?php

/**
 * Unit tests for PartnerRootRenewalNoticeSigner when the signature cannot be read.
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

use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\FederationPartnerService;
use OCA\Keepiq\Service\PartnerRootRenewalNoticeSigner;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\IIncomingSignedRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A notice whose signature check throws names no signed partner.
 */
#[CoversClass(PartnerRootRenewalNoticeSigner::class)]
#[UsesClass(FederationPartner::class)]
final class PartnerRootRenewalNoticeSignerUnreadableSignatureTest extends TestCase {
	/**
	 * Skip on a Nextcloud without signed OCM requests.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (interface_exists(IIncomingSignedRequest::class) === false) {
			$this->markTestSkipped(message: 'Signed OCM requests need Nextcloud 33 or later.');
		}
	}//end setUp()

	/**
	 * A throwing signature check yields null, and the host is never compared.
	 *
	 * @return void
	 */
	public function testAThrowingSignatureCheckNamesNoPartner(): void {
		$partner = new FederationPartner();
		$partner->setHost('partner.example');

		$cloudId = $this->createStub(ICloudId::class);
		$cloudId->method('getRemote')->willReturn('https://partner.example');
		$cloudIds = $this->createStub(ICloudIdManager::class);
		$cloudIds->method('isValidCloudId')->willReturnMap([['keepiq@partner.example', true]]);
		$cloudIds->method('resolveCloudId')->willReturnMap([['keepiq@partner.example', $cloudId]]);

		$partners = $this->createMock(FederationPartnerService::class);
		$partners->expects($this->once())->method('hostOf')->with(url: 'https://partner.example')->willReturn('partner.example');
		$mapper = $this->createStub(FederationPartnerMapper::class);
		$mapper->method('findByHost')->willReturnMap([['partner.example', $partner]]);

		$ocm = $this->createMock(IOCMDiscoveryService::class);
		$ocm->expects($this->once())->method('getIncomingSignedRequest')->with('keepiq@partner.example')
			->willThrowException(new RuntimeException('no signature'));

		$signer = new PartnerRootRenewalNoticeSigner(partners: $partners, partnerMapper: $mapper, ocmDiscovery: $ocm, cloudIdManager: $cloudIds);

		$this->assertNull($signer->signedPartner(payload: ['sender' => 'keepiq@partner.example']));
	}//end testAThrowingSignatureCheckNamesNoPartner()
}//end class
