<?php

/**
 * Keepiq Cloud Id Host Test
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
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\CloudIdHost;
use OCA\Keepiq\Service\FederationPartnerService;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The partner host a cloud id names, as Nextcloud splits it.
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-re-added-partner-takes-its-shares-back
 */
#[AllowMockObjectsWithoutExpectations]
class CloudIdHostTest extends TestCase {
	private function host(string $cloudId, ?string $remote): ?string {
		$cloudIdManager = $this->createMock(ICloudIdManager::class);
		$cloudIdManager->method('resolveCloudId')->willReturnCallback(function () use ($remote): ICloudId {
			if ($remote === null) {
				throw new InvalidArgumentException(message: 'Invalid cloud id');
			}

			$resolved = $this->createMock(ICloudId::class);
			$resolved->method('getRemote')->willReturn($remote);

			return $resolved;
		});
		$partners = new FederationPartnerService(
			partnerMapper: $this->createStub(FederationPartnerMapper::class),
			clientService: $this->createStub(IClientService::class),
			config: $this->createStub(IConfig::class),
		);

		return (new CloudIdHost(cloudIdManager: $cloudIdManager, partners: $partners))->hostOf(cloudId: $cloudId);
	}

	public function testTheHostIsTheResolvedRemotesAsPartnersStoreIt(): void {
		$this->assertSame(expected: 'nc2.example:8081', actual: $this->host(cloudId: 'alice@example.com@http://NC2.example:8081', remote: 'http://NC2.example:8081'));
	}

	public function testAnInvalidCloudIdHasNoHost(): void {
		$this->assertNull(actual: $this->host(cloudId: 'nobody', remote: null));
	}
}
