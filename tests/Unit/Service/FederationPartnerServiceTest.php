<?php

/**
 * FederationPartnerService: host normalisation and changing a partner's directions.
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

use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\FederationPartnerService;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A URL without a host normalises to null; a host keeps its port; update()
 * writes both directions onto the stored partner.
 */
#[AllowMockObjectsWithoutExpectations]
class FederationPartnerServiceTest extends TestCase {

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
			clientService: $this->createStub(IClientService::class),
			config: $this->createStub(IConfig::class),
		);
	}//end setUp()

	/**
	 * Host normalisation: blank and hostless URLs are null, scheme is
	 * optional, case is folded and a port is kept.
	 *
	 * @return void
	 */
	public function testHostOf(): void {
		$this->assertNull($this->service->hostOf('  '));
		$this->assertNull($this->service->hostOf('http:///no-host'));
		$this->assertSame('cloud.example.org', $this->service->hostOf('Cloud.Example.org/index.php'));
		$this->assertSame('cloud.example.org:8443', $this->service->hostOf('https://cloud.example.org:8443/x'));
		$this->assertSame('cloud.example.org:8443', $this->service->hostOf('Cloud.Example.org:8443'));
		$this->assertSame('cloud.example.org', $this->service->hostOf('HTTP://Cloud.Example.org'));
	}//end testHostOf()

	/**
	 * update() sets both directions on the stored partner and saves it.
	 *
	 * @return void
	 */
	public function testUpdateWritesBothDirections(): void {
		$partner = new FederationPartner();
		$partner->setId('p-1');
		$partner->setAllowOutbound(false);
		$partner->setAllowInbound(true);
		$this->mapper->method('findById')->willReturnMap([['p-1', $partner]]);
		$this->mapper->expects($this->once())->method('update')->with($partner)->willReturnArgument(0);

		$updated = $this->service->update(id: 'p-1', allowOutbound: true, allowInbound: false);

		$this->assertSame($partner, $updated);
		$this->assertTrue($updated->getAllowOutbound());
		$this->assertFalse($updated->getAllowInbound());
	}//end testUpdateWritesBothDirections()
}//end class
