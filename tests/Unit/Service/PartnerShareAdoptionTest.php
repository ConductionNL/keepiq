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

use InvalidArgumentException;
use OCA\Keepiq\Db\FederatedInbound;
use OCA\Keepiq\Db\FederatedInboundMapper;
use OCA\Keepiq\Db\FederatedShare;
use OCA\Keepiq\Db\FederatedShareMapper;
use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\CloudIdHost;
use OCA\Keepiq\Service\FederationPartnerChanges;
use OCA\Keepiq\Service\FederationPartnerService;
use OCA\Keepiq\Service\PartnerShareAdoption;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * A partner removed and added again takes back the shares that still name its removed record.
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-re-added-partner-takes-its-shares-back
 */
#[AllowMockObjectsWithoutExpectations]
class PartnerShareAdoptionTest extends TestCase {
	/**
	 * The remote Nextcloud 35's CloudIdManager resolves each cloud id to; other ids are invalid.
	 */
	private const REMOTES = [
		'bob@http://nc2.example:8081' => 'http://nc2.example:8081',
		'carol@elsewhere.example' => 'https://elsewhere.example',
		'alice@nc2.example:8081' => 'https://nc2.example:8081',
		'alice@nc2.example' => 'https://nc2.example',
		'alice@example.com@nc2.example' => 'https://nc2.example',
		'bob@NC2.example/a@other.example' => 'https://NC2.example/a@other.example',
		'carol@other.example/a@nc2.example' => 'https://other.example/a@nc2.example',
		'dave@nc2.example\\x@other.example' => 'https://nc2.example/x@other.example',
		'erin@other.example\\x@nc2.example' => 'https://other.example/x@nc2.example',
	];

	private FederationPartnerMapper&Stub $partnerMapper;
	private FederatedShareMapper&MockObject $shareMapper;
	private FederatedInboundMapper&MockObject $inboundMapper;
	private PartnerShareAdoption $adoption;

	protected function setUp(): void {
		$this->partnerMapper = $this->createStub(FederationPartnerMapper::class);
		$this->shareMapper = $this->createMock(FederatedShareMapper::class);
		$this->inboundMapper = $this->createMock(FederatedInboundMapper::class);
		$partners = new FederationPartnerService(
			partnerMapper: $this->partnerMapper,
			clientService: $this->createStub(IClientService::class),
			config: $this->createStub(IConfig::class),
		);
		$cloudIdManager = $this->createStub(ICloudIdManager::class);
		$cloudIdManager->method('resolveCloudId')->willReturnCallback(function (string $id): ICloudId {
			if (isset(self::REMOTES[$id]) === false) {
				throw new InvalidArgumentException('Invalid cloud id');
			}

			$cloudId = $this->createMock(ICloudId::class);
			$cloudId->method('getRemote')->willReturn(self::REMOTES[$id]);

			return $cloudId;
		});
		$this->adoption = new PartnerShareAdoption(
			partnerMapper: $this->partnerMapper,
			shareMapper: $this->shareMapper,
			inboundMapper: $this->inboundMapper,
			cloudIdHost: new CloudIdHost(cloudIdManager: $cloudIdManager, partners: $partners),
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

	/**
	 * Matches the row with this id that still names this partner.
	 */
	private function row(string $id, string $partnerId): Callback {
		return $this->callback(static fn (FederatedShare|FederatedInbound $row): bool => $row->getId() === $id && $row->getPartnerId() === $partnerId);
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
			->with($this->row('s1', 'old-id'), 'new-id')->willReturn(1);

		$this->inboundMapper->expects($this->once())->method('findWithoutPartner')
			->willReturn([
				$this->inbound('i1', 'old-id', 'alice@nc2.example:8081'),
				$this->inbound('i2', 'old-id', 'alice@nc2.example'),
			]);
		$this->inboundMapper->expects($this->once())->method('repointPartner')
			->with($this->row('i1', 'old-id'), 'new-id')->willReturn(1);

		$this->assertSame(2, $this->adoption->adopt(partner: $added));
	}

	public function testTheHostComesFromTheRemoteNextcloudSplitsOff(): void {
		$added = $this->partner('new-id', 'nc2.example');
		$this->partnerMapper->method('findAllPartners')->willReturn([$added]);

		$this->shareMapper->expects($this->once())->method('findWithoutPartner')
			->willReturn([
				$this->share('s1', 'old-id', 'alice@example.com@nc2.example'),
				$this->share('s2', 'old-id', 'bob@NC2.example/a@other.example'),
				$this->share('s3', 'old-id', 'carol@other.example/a@nc2.example'),
			]);
		$this->shareMapper->expects($this->exactly(2))->method('repointPartner')
			->willReturnCallback(function (FederatedShare $row, string $to): int {
				$this->assertContains($row->getId(), ['s1', 's2']);
				$this->assertSame(['old-id', 'new-id'], [$row->getPartnerId(), $to]);

				return 1;
			});

		$this->inboundMapper->expects($this->once())->method('findWithoutPartner')
			->willReturn([
				$this->inbound('i1', 'old-id', 'dave@nc2.example\\x@other.example'),
				$this->inbound('i2', 'old-id', 'erin@other.example\\x@nc2.example'),
				$this->inbound('i3', 'old-id', 'nobody'),
			]);
		$this->inboundMapper->expects($this->once())->method('repointPartner')
			->with($this->row('i1', 'old-id'), 'new-id')->willReturn(1);

		$this->assertSame(3, $this->adoption->adopt(partner: $added));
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
				$this->createStub(\OCA\Keepiq\Kernel\Contracts\FederationPartnerServiceInterface::class),
				$this->createStub(\OCA\Keepiq\Kernel\Contracts\FederatedShareServiceInterface::class),
				$this->createStub(\OCA\Keepiq\Service\PartnerRootRenewalService::class),
				$this->createStub(\OCA\Keepiq\Service\PartnerRootRenewalNotifier::class),
				$adoption,
			])
			->onlyMethods([])
			->getMock();
		$this->assertSame(3, $changes->added(partner: $added));

		$without = $this->getMockBuilder(FederationPartnerChanges::class)
			->setConstructorArgs([
				$this->createStub(\OCA\Keepiq\Kernel\Contracts\FederationPartnerServiceInterface::class),
				$this->createStub(\OCA\Keepiq\Kernel\Contracts\FederatedShareServiceInterface::class),
				$this->createStub(\OCA\Keepiq\Service\PartnerRootRenewalService::class),
				$this->createStub(\OCA\Keepiq\Service\PartnerRootRenewalNotifier::class),
			])
			->onlyMethods([])
			->getMock();
		$this->assertSame(0, $without->added(partner: $added));
	}
}
