<?php

/**
 * SiemSinkService: an update of the general settings, the HMAC secret and the
 * category filter, and listing the sinks.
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

use OCA\Keepiq\Db\SiemQueueItemMapper;
use OCA\Keepiq\Db\SiemSink;
use OCA\Keepiq\Db\SiemSinkMapper;
use OCA\Keepiq\Service\Siem\SinkConnectorSettings;
use OCA\Keepiq\Service\SiemAuditTrail;
use OCA\Keepiq\Service\SiemSinkService;
use OCA\Keepiq\Service\SiemTransport;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Updating a SIEM sink.
 *
 * @spec openspec/specs/siem-vendor-connectors/spec.md
 */
#[CoversClass(SiemSinkService::class)]
#[UsesClass(SiemSink::class)]
#[UsesClass(SinkConnectorSettings::class)]
#[AllowMockObjectsWithoutExpectations]
class SiemSinkServiceUpdateTest extends TestCase {

	/**
	 * The sink mapper double.
	 *
	 * @var SiemSinkMapper&MockObject
	 */
	private SiemSinkMapper&MockObject $sinks;

	/**
	 * The stored sink.
	 *
	 * @var SiemSink
	 */
	private SiemSink $sink;

	/**
	 * The service under test.
	 *
	 * @var SiemSinkService
	 */
	private SiemSinkService $service;

	/**
	 * Set up one enabled webhook sink with a filter.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->sink = new SiemSink();
		$this->sink->setId('sink-1');
		$this->sink->setName('Splunk');
		$this->sink->setType('webhook');
		$this->sink->setEnabled(true);
		$this->sink->setTls(true);
		$this->sink->setQueueCap(1000);
		$this->sink->setEndpoint('https://siem.example/hook');
		$this->sink->setCategoryFilter('["auth"]');
		$this->sink->setHmacSecretEnc('ENC(old)');

		$this->sinks = $this->createMock(SiemSinkMapper::class);
		$this->sinks->method('findById')->willReturnMap([['sink-1', $this->sink]]);
		$this->sinks->method('update')->willReturnArgument(0);
		$crypto = $this->createStub(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $value): string => 'ENC(' . $value . ')');

		$this->service = new SiemSinkService(
			sinkMapper: $this->sinks,
			queueMapper: $this->createStub(SiemQueueItemMapper::class),
			crypto: $crypto,
			transport: $this->createStub(SiemTransport::class),
			auditTrail: $this->createStub(SiemAuditTrail::class),
		);
	}//end setUp()

	/**
	 * Name, enabled, TLS and queue cap change; a queue cap below 10 is raised to 10.
	 *
	 * @return void
	 */
	public function testTheGeneralSettingsChange(): void {
		$updated = $this->service->updateSink(
			adminUid: 'admin',
			sinkId: 'sink-1',
			params: ['name' => 'Sentinel', 'enabled' => false, 'tls' => false, 'queueCap' => 3],
		);

		$this->assertSame('Sentinel', $updated->getName());
		$this->assertFalse($updated->getEnabled());
		$this->assertFalse($updated->getTls());
		$this->assertSame(10, $updated->getQueueCap());
		$this->assertNotNull($updated->getUpdatedAt());
	}//end testTheGeneralSettingsChange()

	/**
	 * An update that names nothing leaves every setting, the secret and the filter as they were.
	 *
	 * @return void
	 */
	public function testAnEmptyUpdateChangesNothing(): void {
		$updated = $this->service->updateSink(adminUid: 'admin', sinkId: 'sink-1', params: []);

		$this->assertSame(
			['Splunk', true, true, 1000, 'ENC(old)', '["auth"]'],
			[$updated->getName(), $updated->getEnabled(), $updated->getTls(), $updated->getQueueCap(), $updated->getHmacSecretEnc(), $updated->getCategoryFilter()]
		);
	}//end testAnEmptyUpdateChangesNothing()

	/**
	 * A new HMAC secret is stored encrypted; a blank one keeps the stored secret.
	 *
	 * @return void
	 */
	public function testANewHmacSecretIsEncryptedAndABlankOneKeepsTheOld(): void {
		$this->service->updateSink(adminUid: 'admin', sinkId: 'sink-1', params: ['hmacSecret' => '']);
		$this->assertSame('ENC(old)', $this->sink->getHmacSecretEnc());

		$this->service->updateSink(adminUid: 'admin', sinkId: 'sink-1', params: ['hmacSecret' => 's3cret']);
		$this->assertSame('ENC(s3cret)', $this->sink->getHmacSecretEnc());
	}//end testANewHmacSecretIsEncryptedAndABlankOneKeepsTheOld()

	/**
	 * A category filter is stored as a JSON list of strings; an empty or non-list filter clears it.
	 *
	 * @return void
	 */
	public function testTheCategoryFilterIsReplacedOrCleared(): void {
		$this->service->updateSink(adminUid: 'admin', sinkId: 'sink-1', params: ['categoryFilter' => ['secret', 7]]);
		$this->assertSame('["secret","7"]', $this->sink->getCategoryFilter());

		$this->service->updateSink(adminUid: 'admin', sinkId: 'sink-1', params: ['categoryFilter' => []]);
		$this->assertNull($this->sink->getCategoryFilter());

		$this->sink->setCategoryFilter('["auth"]');
		$this->service->updateSink(adminUid: 'admin', sinkId: 'sink-1', params: ['categoryFilter' => 'auth']);
		$this->assertNull($this->sink->getCategoryFilter());
	}//end testTheCategoryFilterIsReplacedOrCleared()

	/**
	 * Listing returns every sink from the mapper.
	 *
	 * @return void
	 */
	public function testListingReturnsEverySink(): void {
		$this->sinks->expects($this->once())->method('findAll')->willReturn([$this->sink]);

		$this->assertSame([$this->sink], $this->service->listSinks());
	}//end testListingReturnsEverySink()
}//end class
