<?php

/**
 * Unit tests for the certificate answer a partner's lookup gets.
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
use OCA\Keepiq\Service\FederatedValueFields;
use OCA\Keepiq\Service\FederatedCertificateService;
use OCA\Keepiq\Service\FederationPartnerService;
use OCA\Keepiq\Service\FederationRootService;
use OCA\Keepiq\Service\ShareService;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\OCM\IOCMDiscoveryService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An opted-in local user with a certificate is answered with the chain, and a root renewal rides along only when there is one.
 */
class FederatedCertificateAnswerTest extends TestCase {

	/**
	 * The root service of the instance.
	 *
	 * @var FederationRootService&MockObject
	 */
	private FederationRootService&MockObject $root;

	/**
	 * The service under test, for a partner that may ask, a valid local cloud id and an opted-in user.
	 *
	 * @param array<string,string> $certificates The recipient certificates by user id.
	 *
	 * @return FederatedCertificateService
	 */
	private function service(array $certificates): FederatedCertificateService {
		$partners = $this->createMock(originalClassName: FederationPartnerService::class);
		$partners->method('inboundPartnerForSigner')->willReturn($this->createMock(originalClassName: FederationPartner::class));
		$partners->method('hostOf')->willReturn('cloud.example');

		$cloudId = $this->createMock(originalClassName: ICloudId::class);
		$cloudId->method('getUser')->willReturn('alice');
		$cloudId->method('getRemote')->willReturn('https://cloud.example');
		$cloudIds = $this->createMock(originalClassName: ICloudIdManager::class);
		$cloudIds->method('isValidCloudId')->willReturn(true);
		$cloudIds->method('resolveCloudId')->willReturn($cloudId);
		$cloudIds->method('getCloudId')->willReturn($cloudId);

		$users = $this->createMock(originalClassName: IUserManager::class);
		$users->method('userExists')->willReturn(true);
		$config = $this->createMock(originalClassName: IConfig::class);
		$config->method('getUserValue')->willReturn('1');
		$shares = $this->createMock(originalClassName: ShareService::class);
		$shares->method('recipientCertificates')->willReturn($certificates);

		$this->root = $this->createMock(originalClassName: FederationRootService::class);

		return new FederatedCertificateService(
			partners: $partners,
			root: $this->root,
			shareService: $shares,
			cloudIdManager: $cloudIds,
			userManager: $users,
			config: $config,
			ocmDiscovery: $this->createMock(originalClassName: IOCMDiscoveryService::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			partnerMapper: $this->createMock(originalClassName: FederationPartnerMapper::class),
		);
	}//end service()

	/**
	 * Without a renewal the answer holds the certificate, the chain and the value fields, and no renewal.
	 *
	 * @return void
	 */
	public function testTheAnswerHoldsTheChainWithoutARenewal(): void {
		$service = $this->service(certificates: ['alice' => 'CERT']);
		$this->root->method('localChain')->willReturn(['ROOT']);
		$this->root->method('localRootRenewal')->willReturn(null);

		$this->assertSame(
			['cloudId' => 'alice@cloud.example', 'certificate' => 'CERT', 'chain' => ['ROOT'], 'valueFields' => FederatedValueFields::VALUE_FIELDS],
			$service->answer(signer: 'partner.example', payload: ['cloudId' => 'alice@cloud.example'])
		);
	}//end testTheAnswerHoldsTheChainWithoutARenewal()

	/**
	 * After a root renewal the announcement is added last, next to the chain.
	 *
	 * @return void
	 */
	public function testARenewalIsAnnouncedNextToTheChain(): void {
		$service = $this->service(certificates: ['alice' => 'CERT']);
		$this->root->method('localChain')->willReturn(['NEW-ROOT']);
		$this->root->method('localRootRenewal')->willReturn(['newRoot' => 'NEW-ROOT']);

		$answer = $service->answer(signer: 'partner.example', payload: ['cloudId' => 'alice@cloud.example']);

		$this->assertSame(['newRoot' => 'NEW-ROOT'], $answer['rootRenewal']);
		$this->assertSame('rootRenewal', array_key_last($answer));
	}//end testARenewalIsAnnouncedNextToTheChain()

	/**
	 * A user without a certificate, or an instance without a chain, gets the unknown answer.
	 *
	 * @return void
	 */
	public function testNoCertificateOrNoChainIsTheUnknownAnswer(): void {
		$withoutCertificate = $this->service(certificates: []);
		$this->root->method('localChain')->willReturn(['ROOT']);
		$this->assertNull($withoutCertificate->answer(signer: 'partner.example', payload: ['cloudId' => 'alice@cloud.example']));

		$withoutChain = $this->service(certificates: ['alice' => 'CERT']);
		$this->root->method('localChain')->willReturn([]);
		$this->assertNull($withoutChain->answer(signer: 'partner.example', payload: ['cloudId' => 'alice@cloud.example']));
	}//end testNoCertificateOrNoChainIsTheUnknownAnswer()
}//end class
