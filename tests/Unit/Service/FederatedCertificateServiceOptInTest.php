<?php

/**
 * FederatedCertificateService opt-in: a partner's certificate lookup treats a
 * user who has not opted in to receiving as unknown, and answers once they have.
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

use OCA\Keepiq\Db\FederationPartner;
use OCA\Keepiq\Db\FederationPartnerMapper;
use OCA\Keepiq\Service\FederatedCertificateService;
use OCA\Keepiq\Service\FederationPartnerService;
use OCA\Keepiq\Service\FederationRootService;
use OCA\Keepiq\Service\ShareService;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\OCM\IOCMDiscoveryService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @covers \OCA\Keepiq\Service\FederatedCertificateService
 * @uses   \OCA\Keepiq\Db\FederationPartner
 * @uses   \OCA\Keepiq\Service\FederationPartnerAuditTrail
 */
class FederatedCertificateServiceOptInTest extends TestCase {
	/**
	 * Build the service for a local user whose receive preference is the given value.
	 *
	 * @param string $preference The stored "federation_receive" value
	 *
	 * @return FederatedCertificateService
	 */
	private function serviceFor(string $preference): FederatedCertificateService {
		$partners = $this->createMock(originalClassName: FederationPartnerService::class);
		$partners->method('inboundPartnerForSigner')->willReturn(new FederationPartner());
		$partners->method('hostOf')->willReturn('cloud.partner.example');

		$cloud = $this->createMock(originalClassName: ICloudId::class);
		$cloud->method('getUser')->willReturn('carol');
		$cloud->method('getRemote')->willReturn('https://cloud.partner.example');
		$cloudIds = $this->createMock(originalClassName: ICloudIdManager::class);
		$cloudIds->method('isValidCloudId')->willReturn(true);
		$cloudIds->method('resolveCloudId')->willReturn($cloud);
		$cloudIds->method('getCloudId')->willReturn($cloud);

		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('userExists')->willReturn(true);

		$config = $this->createMock(originalClassName: IConfig::class);
		$config->method('getUserValue')->with('carol', 'keepiq', FederatedCertificateService::RECEIVE_PREFERENCE, '0')->willReturn($preference);

		$shares = $this->createMock(originalClassName: ShareService::class);
		$shares->method('recipientCertificates')->willReturn(['carol' => 'CERT-PEM']);

		$root = $this->createMock(originalClassName: FederationRootService::class);
		$root->method('localChain')->willReturn(['ROOT-PEM']);
		$root->method('localRootRenewal')->willReturn(null);

		return new FederatedCertificateService(
			partners: $partners,
			root: $root,
			shareService: $shares,
			cloudIdManager: $cloudIds,
			userManager: $users,
			config: $config,
			ocmDiscovery: $this->createMock(originalClassName: IOCMDiscoveryService::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			partnerMapper: $this->createMock(originalClassName: FederationPartnerMapper::class),
		);
	}//end serviceFor()

	/**
	 * Run the partner's lookup of carol with the given receive preference.
	 *
	 * @param string $preference The stored "federation_receive" value
	 *
	 * @return array<array-key,mixed>|null
	 */
	private function lookup(string $preference): ?array {
		return $this->serviceFor(preference: $preference)->answer(
			signer: 'https://cloud.partner.example',
			payload: ['cloudId' => 'carol@cloud.partner.example'],
		);
	}//end lookup()

	/**
	 * A user who has not opted in is answered as unknown, whatever certificate they hold.
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-users-opt-in-to-receiving
	 *
	 * @return void
	 */
	public function testAUserWhoHasNotOptedInIsUnknown(): void {
		foreach (['0', ''] as $preference) {
			$answer = $this->lookup(preference: $preference);
			$this->assertNull(actual: $answer, message: 'preference "' . $preference . '" must read as not opted in');
		}
	}//end testAUserWhoHasNotOptedInIsUnknown()

	/**
	 * The same lookup answers with the certificate and chain once the user has opted in.
	 *
	 * @spec openspec/specs/federated-sharing/spec.md#requirement-users-opt-in-to-receiving
	 *
	 * @return void
	 */
	public function testAUserWhoHasOptedInIsAnswered(): void {
		$answer = $this->lookup(preference: '1');

		$this->assertIsArray(actual: $answer);
		$this->assertSame(expected: 'carol@cloud.partner.example', actual: $answer['cloudId']);
		$this->assertSame(expected: 'CERT-PEM', actual: $answer['certificate']);
		$this->assertSame(expected: ['ROOT-PEM'], actual: $answer['chain']);
	}//end testAUserWhoHasOptedInIsAnswered()
}//end class
