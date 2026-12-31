<?php

/**
 * Unit tests for PartnerRootRenewalNoticeSigner: a renewal notice is trusted only when the listed partner
 * its sender names also signed the request.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/partner-root-renewal-announcement/specs/federated-sharing/spec.md#requirement-an-announced-renewal-is-offered-to-administrators-after-its-signature-checks-out
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\FederationPartnerService;
use OCA\Keepiq\Service\PartnerRootRenewalNoticeSigner;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\OCM\IOCMDiscoveryService;
use OCP\Security\Signature\IIncomingSignedRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \OCA\Keepiq\Service\PartnerRootRenewalNoticeSigner
 * @uses   \OCA\Keepiq\Db\FederationPartner
 * @uses   \OCA\Keepiq\Db\StringPrimaryKey
 */
class PartnerRootRenewalNoticeSignerTest extends TestCase {

	/** @var FederationPartnerService&MockObject */
	private FederationPartnerService $partners;

	/** @var FederationPartnerMapper&MockObject */
	private FederationPartnerMapper $mapper;

	/** @var IOCMDiscoveryService&MockObject */
	private IOCMDiscoveryService $discovery;

	/** @var ICloudIdManager&MockObject */
	private ICloudIdManager $cloudIds;

	/**
	 * Fresh doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->partners = $this->createMock(FederationPartnerService::class);
		$this->mapper = $this->createMock(FederationPartnerMapper::class);
		$this->discovery = $this->createMock(IOCMDiscoveryService::class);
		$this->cloudIds = $this->createMock(ICloudIdManager::class);
		$this->partners->method('hostOf')->willReturnCallback(
			static fn (string $url): ?string => (parse_url($url, PHP_URL_HOST) ?: ($url !== '' ? $url : null))
		);
	}//end setUp()

	/**
	 * The signer under test.
	 *
	 * @return PartnerRootRenewalNoticeSigner
	 */
	private function signer(): PartnerRootRenewalNoticeSigner {
		return new PartnerRootRenewalNoticeSigner(
			partners: $this->partners,
			partnerMapper: $this->mapper,
			ocmDiscovery: $this->discovery,
			cloudIdManager: $this->cloudIds
		);
	}//end signer()

	/**
	 * A listed partner on a host.
	 *
	 * @param string $host The host
	 *
	 * @return FederationPartner
	 */
	private function partner(string $host): FederationPartner {
		$partner = new FederationPartner();
		$partner->setHost($host);

		return $partner;
	}//end partner()

	/**
	 * The notice's sender resolves to a cloud id on a remote, and that host is a listed partner.
	 *
	 * @param string $remote The remote the sender names
	 * @param string $listed The host of the listed partner found for it
	 *
	 * @return FederationPartner The listed partner
	 */
	private function senderIsListed(string $remote, string $listed): FederationPartner {
		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getRemote')->willReturn($remote);
		$this->cloudIds->method('isValidCloudId')->willReturn(true);
		$this->cloudIds->method('resolveCloudId')->willReturn($cloudId);
		$partner = $this->partner(host: $listed);
		$this->mapper->method('findByHost')->willReturn($partner);

		return $partner;
	}//end senderIsListed()

	/**
	 * Skip on a Nextcloud without signed OCM requests.
	 *
	 * @return void
	 */
	private function skipWithoutSignedRequests(): void {
		if (interface_exists(IIncomingSignedRequest::class) === false) {
			$this->markTestSkipped(message: 'Signed OCM requests need Nextcloud 33 or later.');
		}
	}//end skipWithoutSignedRequests()

	/**
	 * The incoming request is signed by the given origin.
	 *
	 * @param string $origin The origin of the signature
	 *
	 * @return void
	 */
	private function signedBy(string $origin): void {
		$request = $this->createMock(IIncomingSignedRequest::class);
		$request->method('getOrigin')->willReturn($origin);
		$this->discovery->method('getIncomingSignedRequest')->willReturn($request);
	}//end signedBy()

	/**
	 * The identity is the app signing as the listed partner's host.
	 *
	 * @return void
	 */
	public function testTheIdentityIsTheAppAtTheListedPartnersHost(): void {
		$this->senderIsListed(remote: 'https://cloud.example', listed: 'cloud.example');

		$this->assertSame('keepiq@cloud.example', $this->signer()->identity(payload: ['sender' => 'a@cloud.example']));
	}//end testTheIdentityIsTheAppAtTheListedPartnersHost()

	/**
	 * A sender that is not a valid cloud id names no one.
	 *
	 * @return void
	 */
	public function testASenderThatIsNotACloudIdHasNoIdentity(): void {
		$this->cloudIds->method('isValidCloudId')->willReturn(false);
		$this->mapper->expects($this->never())->method('findByHost');

		$this->assertSame('', $this->signer()->identity(payload: ['sender' => 'not a cloud id']));
		$this->assertSame('', $this->signer()->identity(payload: ['sender' => 42]));
		$this->assertSame('', $this->signer()->identity(payload: []));
	}//end testASenderThatIsNotACloudIdHasNoIdentity()

	/**
	 * A sender whose host is no listed partner has no identity and no signed partner.
	 *
	 * @return void
	 */
	public function testASenderThatIsNoListedPartnerIsNotTrusted(): void {
		$this->skipWithoutSignedRequests();
		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getRemote')->willReturn('https://stranger.example');
		$this->cloudIds->method('isValidCloudId')->willReturn(true);
		$this->cloudIds->method('resolveCloudId')->willReturn($cloudId);
		$this->mapper->method('findByHost')->willThrowException(new DoesNotExistException('unlisted'));
		$this->discovery->expects($this->never())->method('getIncomingSignedRequest');

		$this->assertSame('', $this->signer()->identity(payload: ['sender' => 'a@stranger.example']));
		$this->assertNull($this->signer()->signedPartner(payload: ['sender' => 'a@stranger.example']));
	}//end testASenderThatIsNoListedPartnerIsNotTrusted()

	/**
	 * A cloud id whose remote cannot be named as a host is not trusted either.
	 *
	 * @return void
	 */
	public function testARemoteWithoutAHostIsNotTrusted(): void {
		$cloudId = $this->createMock(ICloudId::class);
		$cloudId->method('getRemote')->willReturn('');
		$this->cloudIds->method('isValidCloudId')->willReturn(true);
		$this->cloudIds->method('resolveCloudId')->willReturn($cloudId);
		$this->mapper->method('findByHost')->willThrowException(new InvalidArgumentException('no host'));

		$this->assertNull($this->signer()->signedPartner(payload: ['sender' => 'a@']));
	}//end testARemoteWithoutAHostIsNotTrusted()

	/**
	 * The partner is returned when the request is signed by that partner's own host.
	 *
	 * @return void
	 */
	public function testARequestSignedByTheListedPartnerYieldsThePartner(): void {
		$this->skipWithoutSignedRequests();
		$partner = $this->senderIsListed(remote: 'https://cloud.example', listed: 'cloud.example');
		$this->signedBy(origin: 'https://cloud.example');

		$this->assertSame($partner, $this->signer()->signedPartner(payload: ['sender' => 'a@cloud.example']));
	}//end testARequestSignedByTheListedPartnerYieldsThePartner()

	/**
	 * A notice that names one partner but is signed by another host is refused.
	 *
	 * @return void
	 */
	public function testARequestSignedByAnotherHostIsRefused(): void {
		$this->skipWithoutSignedRequests();
		$this->senderIsListed(remote: 'https://cloud.example', listed: 'cloud.example');
		$this->signedBy(origin: 'https://evil.example');

		$this->assertNull($this->signer()->signedPartner(payload: ['sender' => 'a@cloud.example']));
	}//end testARequestSignedByAnotherHostIsRefused()

	/**
	 * An unsigned request, or a signature check that throws, is refused rather than trusted.
	 *
	 * @return void
	 */
	public function testAnUnsignedRequestOrAFailingCheckIsRefused(): void {
		$this->skipWithoutSignedRequests();
		$this->senderIsListed(remote: 'https://cloud.example', listed: 'cloud.example');
		$this->discovery->method('getIncomingSignedRequest')->willReturnOnConsecutiveCalls(
			$this->throwException(new RuntimeException('bad signature')),
			null
		);

		$this->assertNull($this->signer()->signedPartner(payload: ['sender' => 'a@cloud.example']));
		$this->assertNull($this->signer()->signedPartner(payload: ['sender' => 'a@cloud.example']));
	}//end testAnUnsignedRequestOrAFailingCheckIsRefused()
}//end class
