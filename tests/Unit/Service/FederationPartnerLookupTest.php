<?php

/**
 * FederationPartnerService: which partner a signer or a remote belongs to.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */


declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\FederationPartnerService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Whether any partner exists, which partner a verified signer belongs to when it may call in,
 * and why a remote is refused when users here may not share to it.
 */
#[AllowMockObjectsWithoutExpectations]
class FederationPartnerLookupTest extends TestCase {

	/**
	 * The partner mapper.
	 *
	 * @var FederationPartnerMapper&MockObject
	 */
	private FederationPartnerMapper&MockObject $mapper;

	/**
	 * The service under test.
	 *
	 * @var FederationPartnerService
	 */
	private FederationPartnerService $service;

	/**
	 * Build the service over a mocked mapper.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->mapper = $this->createMock(FederationPartnerMapper::class);
		$this->service = new FederationPartnerService(
			partnerMapper: $this->mapper,
			clientService: $this->createMock(IClientService::class),
			config: $this->createMock(IConfig::class),
		);
	}//end setUp()

	/**
	 * A stored partner with the given directions.
	 *
	 * @param bool $inbound  Whether it may call in.
	 * @param bool $outbound Whether users here may share to it.
	 *
	 * @return FederationPartner
	 */
	private function partner(bool $inbound, bool $outbound): FederationPartner {
		$partner = new FederationPartner();
		$partner->setAllowInbound($inbound);
		$partner->setAllowOutbound($outbound);

		return $partner;
	}//end partner()

	/**
	 * hasAny() is true as soon as one partner is stored.
	 *
	 * @return void
	 */
	public function testHasAnyFollowsTheStoredPartners(): void {
		$this->mapper->method('findAllPartners')->willReturnOnConsecutiveCalls([], [$this->partner(inbound: true, outbound: true)]);

		$this->assertFalse($this->service->hasAny());
		$this->assertTrue($this->service->hasAny());
	}//end testHasAnyFollowsTheStoredPartners()

	/**
	 * An unsigned call and a signer that is no partner get no partner.
	 *
	 * @return void
	 */
	public function testAnUnsignedCallOrAStrangerIsNoInboundPartner(): void {
		$this->mapper->method('findByHost')->willThrowException(new DoesNotExistException('none'));

		$this->assertNull($this->service->inboundPartnerForSigner(null));
		$this->assertNull($this->service->inboundPartnerForSigner('https://stranger.example.org'));
		$this->assertNull($this->service->inboundPartnerForSigner(''));
	}//end testAnUnsignedCallOrAStrangerIsNoInboundPartner()

	/**
	 * A partner whose inbound direction is off is not let in; one with it on is, found by the signer's host and port.
	 *
	 * @return void
	 */
	public function testOnlyAnInboundPartnerIsLetIn(): void {
		$closed = $this->partner(inbound: false, outbound: true);
		$open = $this->partner(inbound: true, outbound: false);
		$this->mapper->method('findByHost')->willReturnMap(
			[
				['closed.example.org', $closed],
				['open.example.org:8443', $open],
			]
		);

		$this->assertNull($this->service->inboundPartnerForSigner('https://closed.example.org'));
		$this->assertSame($open, $this->service->inboundPartnerForSigner('HTTPS://Open.Example.org:8443/ocm'));
	}//end testOnlyAnInboundPartnerIsLetIn()

	/**
	 * A remote that is no partner is refused as not_a_partner, one with outbound off as outbound_disabled,
	 * and the quiet form answers null for both.
	 *
	 * @return void
	 */
	public function testAnOutboundRemoteIsRefusedForTheRightReason(): void {
		$off = $this->partner(inbound: true, outbound: false);
		$on = $this->partner(inbound: false, outbound: true);
		$this->mapper->method('findByHost')->willReturnCallback(
			static fn (string $host): FederationPartner => match ($host) {
				'off.example.org' => $off,
				'on.example.org' => $on,
				default => throw new DoesNotExistException('none'),
			}
		);

		$this->assertSame($on, $this->service->requireOutboundPartner('on.example.org'));
		$this->assertSame($on, $this->service->outboundPartnerForRemote('https://on.example.org/'));
		$this->assertNull($this->service->outboundPartnerForRemote('off.example.org'));
		$this->assertNull($this->service->outboundPartnerForRemote('nobody.example.org'));

		foreach ([['off.example.org', 'outbound_disabled'], ['nobody.example.org', 'not_a_partner'], ['', 'not_a_partner']] as [$remote, $reason]) {
			try {
				$this->service->requireOutboundPartner($remote);
				$this->fail('The remote "' . $remote . '" must be refused.');
			} catch (InvalidArgumentException $error) {
				$this->assertSame($reason, $error->getMessage(), $remote);
			}
		}
	}//end testAnOutboundRemoteIsRefusedForTheRightReason()
}//end class
