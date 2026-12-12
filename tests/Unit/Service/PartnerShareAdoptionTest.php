<?php

/**
 * Keepiq Partner Share Adoption Test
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

use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederatedInboundMapper;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\FederationPartnerChanges;
use OCA\Keepiq\Service\FederationPartnerService;
use OCA\Keepiq\Service\PartnerShareAdoption;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A partner removed and added again takes back the shares that still name its removed record.
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-re-added-partner-takes-its-shares-back
 */
class PartnerShareAdoptionTest extends TestCase {
	private FederationPartnerMapper&MockObject $partnerMapper;
	private FederatedShareMapper&MockObject $shareMapper;
	private FederatedInboundMapper&MockObject $inboundMapper;
	private PartnerShareAdoption $adoption;

	protected function setUp(): void {
		$this->partnerMapper = $this->createMock(FederationPartnerMapper::class);
		$this->shareMapper = $this->createMock(FederatedShareMapper::class);
		$this->inboundMapper = $this->createMock(FederatedInboundMapper::class);
		$partners = new FederationPartnerService(
			partnerMapper: $this->partnerMapper,
			clientService: $this->createMock(IClientService::class),
			config: $this->createMock(IConfig::class),
		);
		$this->adoption = new PartnerShareAdoption(
			partnerMapper: $this->partnerMapper,
			shareMapper: $this->shareMapper,
			inboundMapper: $this->inboundMapper,
			partners: $partners,
		);
	}

	private function partner(string $id, string $host): FederationPartner {
		$partner = new FederationPartner();
		$partner->setId($id);
		$partner->setHost($host);

		return $partner;
	}

	private function share(string $id, string $partnerId, string $recipient): FederatedShare {
		$row = new FederatedShare();
		$row->setId($id);
		$row->setPartnerId($partnerId);
		$row->setRecipientCloudId($recipient);

		return $row;
	}

	private function inbound(string $id, string $partnerId, string $sender): FederatedInbound {
		$row = new FederatedInbound();
		$row->setId($id);
		$row->setPartnerId($partnerId);
		$row->setSenderCloudId($sender);

		return $row;
	}

	public function testSharesOfTheRemovedRecordOnTheSameHostNameTheNewPartner(): void {
		$added = $this->partner('new-id', 'nc2.example:8081');
		$other = $this->partner('other-id', 'third.example');
		$this->partnerMapper->method('findAllPartners')->willReturn([$added, $other]);

		$this->shareMapper->expects($this->once())->method('findWithoutPartner')
			->with(['new-id', 'other-id'])
			->willReturn([
				$this->share('s1', 'old-id', 'bob@http://nc2.example:8081'),
				$this->share('s2', 'gone-id', 'carol@elsewhere.example'),
			]);
		$this->shareMapper->expects($this->once())->method('repointPartner')
			->with('s1', 'old-id', 'new-id')->willReturn(1);

		$this->inboundMapper->expects($this->once())->method('findWithoutPartner')
			->willReturn([
				$this->inbound('i1', 'old-id', 'alice@nc2.example:8081'),
				$this->inbound('i2', 'old-id', 'alice@nc2.example'),
			]);
		$this->inboundMapper->expects($this->once())->method('repointPartner')
			->with('i1', 'old-id', 'new-id')->willReturn(1);

		$this->assertSame(2, $this->adoption->adopt(partner: $added));
	}

	public function testAPartnerWithoutHostTakesNothing(): void {
		$this->shareMapper->expects($this->never())->method('findWithoutPartner');
		$this->inboundMapper->expects($this->never())->method('findWithoutPartner');

		$this->assertSame(0, $this->adoption->adopt(partner: $this->partner('new-id', '')));
	}

	public function testTheChangesAdoptOnAddAndDoNothingWithoutAdoption(): void {
		$added = $this->partner('new-id', 'nc2.example');
		$adoption = $this->createMock(PartnerShareAdoption::class);
		$adoption->expects($this->once())->method('adopt')->with($added)->willReturn(3);

		$changes = $this->getMockBuilder(FederationPartnerChanges::class)
			->setConstructorArgs([
				$this->createMock(\OCA\Keepiq\Kernel\Contracts\FederationPartnerServiceInterface::class),
				$this->createMock(\OCA\Keepiq\Kernel\Contracts\FederatedShareServiceInterface::class),
				$this->createMock(\OCA\Keepiq\Service\PartnerRootRenewalService::class),
				$this->createMock(\OCA\Keepiq\Service\PartnerRootRenewalNotifier::class),
				$adoption,
			])
			->onlyMethods([])
			->getMock();
		$this->assertSame(3, $changes->added(partner: $added));

		$without = $this->getMockBuilder(FederationPartnerChanges::class)
			->setConstructorArgs([
				$this->createMock(\OCA\Keepiq\Kernel\Contracts\FederationPartnerServiceInterface::class),
				$this->createMock(\OCA\Keepiq\Kernel\Contracts\FederatedShareServiceInterface::class),
				$this->createMock(\OCA\Keepiq\Service\PartnerRootRenewalService::class),
				$this->createMock(\OCA\Keepiq\Service\PartnerRootRenewalNotifier::class),
			])
			->onlyMethods([])
			->getMock();
		$this->assertSame(0, $without->added(partner: $added));
	}
}
