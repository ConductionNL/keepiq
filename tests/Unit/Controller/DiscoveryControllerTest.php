<?php

/**
 * Unit tests for DiscoveryController.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\DiscoveryController;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the public machine API discovery document.
 */
class DiscoveryControllerTest extends TestCase {

	private DiscoveryController $controller;

	/**
	 * Mocked logger, for the deprecated-path warning.
	 *
	 * @var \Psr\Log\LoggerInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * Wire the controller with a URL generator that echoes route names.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$request = $this->createMock(IRequest::class);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRoute')->willReturnCallback(
			static function (string $route): string {
				return match ($route) {
					'keepiq.applicationToken.exchange' => '/apps/keepiq/api/v1/token',
					'keepiq.applicationSecrets.index' => '/apps/keepiq/api/v1/app/secrets',
					default => '/apps/keepiq/' . $route,
				};
			}
		);
		$url->method('getAbsoluteURL')->willReturnCallback(
			static fn (string $p) => 'https://nc.test' . $p
		);

		$this->logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$this->controller = new DiscoveryController(
			request: $request,
			urlGenerator: $url,
			appConfig: null,
			logger: $this->logger,
		);
	}//end setUp()

	/**
	 * The document declares the API version, token endpoint, grant type,
	 * assertion requirements, secret endpoints, and envelope formats.
	 *
	 * @return void
	 */
	public function testDocumentShape(): void {
		$response = $this->controller->document();
		$this->assertSame(Http::STATUS_OK, $response->getStatus());

		$data = $response->getData();
		$this->assertSame(1, $data['apiVersion']);
		$this->assertSame('/apps/keepiq/api/v1/token', $data['tokenEndpoint']);
		$this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $data['grantType']);
		$this->assertSame('RS256', $data['assertion']['alg']);
		$this->assertSame(300, $data['assertion']['maxLifetime']);
		$this->assertArrayHasKey('byName', $data['secrets']);
		$this->assertContains('doriath-machine-secret-v1', $data['envelopeFormats']);
		$this->assertArrayHasKey('certificate', $data);
	}//end testDocumentShape()

	/**
	 * The secret routes and the audience URL are the consumer's addresses: each is built from the generated route,
	 * and the audience URL is the token endpoint as an absolute URL.
	 *
	 * @return void
	 */
	public function testDocumentPublishesTheSecretRoutesAndTheAudienceUrl(): void {
		$data = $this->controller->document()->getData();
		$index = '/apps/keepiq/api/v1/app/secrets';

		$this->assertSame(
			[
				'list' => $index,
				'byId' => $index . '/{id}',
				'byName' => $index . '/by-name/{name}',
				'create' => $index,
				'update' => $index . '/{id}',
			],
			$data['secrets']
		);
		$this->assertSame('https://nc.test/apps/keepiq/api/v1/token', $data['assertion']['audienceUrl']);
	}//end testDocumentPublishesTheSecretRoutesAndTheAudienceUrl()

	/**
	 * The document advertises conditional write-back and the expiry date in
	 * the envelope, so a consumer can rely on both.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/secret-store-api/spec.md
	 */
	public function testDocumentAdvertisesConditionalWriteAndExpiresAt(): void {
		$data = $this->controller->document()->getData();
		$this->assertTrue($data['conditionalWrite']);
		$this->assertTrue($data['expiresAt']);
	}//end testDocumentAdvertisesConditionalWriteAndExpiresAt()

	/**
	 * The document advertises the instance lease policy, from the app config
	 * or its defaults, without changing the envelope format or addressing.
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md
	 *
	 * @return void
	 */
	public function testDocumentAdvertisesTheLeasePolicy(): void {
		$this->assertSame(
			['supported' => true, 'defaultTtl' => 900, 'maxTtl' => 86400, 'renewable' => true],
			$this->controller->document()->getData()['lease']
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(
			static fn (string $app, string $key, int $default): int => match ($key) {
				'lease_default_ttl_seconds' => 600,
				'lease_max_ttl_seconds' => 3600,
				default => $default,
			}
		);
		$appConfig->method('getValueBool')->willReturnCallback(
			static fn (string $app, string $key, bool $default): bool => $key === 'lease_renewable' ? false : $default
		);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRoute')->willReturn('/apps/keepiq/route');
		$url->method('getAbsoluteURL')->willReturnArgument(0);
		$configured = new DiscoveryController(
			request: $this->createMock(IRequest::class),
			urlGenerator: $url,
			appConfig: $appConfig,
			logger: $this->logger,
		);

		$data = $configured->document()->getData();
		$this->assertSame(
			['supported' => true, 'defaultTtl' => 600, 'maxTtl' => 3600, 'renewable' => false],
			$data['lease']
		);
		$this->assertSame($this->controller->document()->getData()['envelopeFormats'], $data['envelopeFormats']);
	}//end testDocumentAdvertisesTheLeasePolicy()

	/**
	 * The document contains no instance-private data (no keys, certs,
	 * user ids, or secret values).
	 *
	 * @return void
	 */
	public function testNoInstancePrivateData(): void {
		$data = $this->controller->document()->getData();
		// `certificate` names the Bearer path where an application reads its
		// OWN certificate (app-own-certificate); the document carries the path,
		// never a certificate (no PEM, so no BEGIN).
		$certificatePath = $data['certificate'];
		unset($data['certificate']);
		$flat = json_encode($data);
		foreach (['privateKey', 'certificate', 'BEGIN', 'password', 'userId'] as $needle) {
			$this->assertStringNotContainsString($needle, $flat);
		}

		$this->assertSame('/apps/keepiq/keepiq.applicationCertificate.show', $certificatePath);
	}//end testNoInstancePrivateData()
	/**
	 * Both discovery paths return the identical document.
	 *
	 * The deprecated path is the one URL consumers hold by hand, so it must
	 * keep working byte-for-byte until it is removed before the first stable release.
	 *
	 * @return void
	 */
	public function testDeprecatedPathServesTheIdenticalDocument(): void {
		$canonical = $this->controller->document()->getData();
		$legacy = $this->controller->legacyDocument()->getData();

		$this->assertSame($canonical, $legacy);
	}//end testDeprecatedPathServesTheIdenticalDocument()

	/**
	 * The document names the canonical path and the deprecated one.
	 *
	 * @return void
	 */
	public function testDocumentAdvertisesDiscoveryPaths(): void {
		$data = $this->controller->document()->getData();

		$this->assertSame('/api/v1/app/.well-known/keepiq', $data['discoveryPath']);
		$this->assertSame(
			[['value' => '/api/v1/app/.well-known/doriath', 'removedInAppVersion' => '1.0.0']],
			$data['deprecatedDiscoveryPaths']
		);
	}//end testDocumentAdvertisesDiscoveryPaths()

	/**
	 * The document publishes the audience contract the spec requires.
	 *
	 * Token ACCEPTANCE is tested thoroughly in JwtAuthServiceTest, but what a
	 * consumer is TOLD to send is a separate surface: a swapped constant or a
	 * dropped field would break self-configuring clients while every
	 * acceptance test stayed green.
	 *
	 * @return void
	 */
	public function testDocumentPublishesTheAudienceContract(): void {
		$assertion = $this->controller->document()->getData()['assertion'];

		$this->assertSame('keepiq', $assertion['audience'], 'the value a consumer should send');
		$this->assertSame(
			['keepiq', 'doriath'],
			$assertion['acceptedAudiences'],
			'both values are honoured until the deprecated one is removed'
		);
		$this->assertSame(
			[['value' => 'doriath', 'removedInAppVersion' => '1.0.0']],
			$assertion['deprecatedAudiences'],
			'the deprecated value must be published with the version that retires it'
		);
	}//end testDocumentPublishesTheAudienceContract()

	/**
	 * The canonical audience is not also listed as deprecated.
	 *
	 * A copy-paste swapping the two would tell every consumer to migrate away
	 * from the value they should be adopting, and read as plausible.
	 *
	 * @return void
	 */
	public function testTheCanonicalAudienceIsNotAlsoDeprecated(): void {
		$assertion = $this->controller->document()->getData()['assertion'];
		$deprecated = array_column($assertion['deprecatedAudiences'], 'value');

		$this->assertContains($assertion['audience'], $assertion['acceptedAudiences']);
		$this->assertNotContains($assertion['audience'], $deprecated);
	}//end testTheCanonicalAudienceIsNotAlsoDeprecated()

	/**
	 * Fetching the deprecated path reports it, naming the retiring version.
	 *
	 * @return void
	 */
	public function testDeprecatedPathIsReported(): void {
		$context = [];
		$this->logger->method('warning')->willReturnCallback(
			static function (string $message, array $ctx = []) use (&$context): void {
				$context = $ctx;
			}
		);

		$this->controller->legacyDocument();

		$this->assertSame('/api/v1/app/.well-known/doriath', $context['deprecated'] ?? null);
		$this->assertSame('/api/v1/app/.well-known/keepiq', $context['canonical'] ?? null);
		$this->assertSame('1.0.0', $context['version'] ?? null);
	}//end testDeprecatedPathIsReported()

	/**
	 * The successor envelope format is announced but not yet emitted.
	 *
	 * `envelopeFormats` declares what actually goes on the wire; listing a
	 * format nothing writes would be a claim a consumer could act on.
	 *
	 * @return void
	 */
	public function testUpcomingEnvelopeFormatIsAnnouncedNotEmitted(): void {
		$data = $this->controller->document()->getData();

		$this->assertSame(['doriath-machine-secret-v1'], $data['envelopeFormats']);
		$this->assertSame(
			[[
				'value' => 'keepiq-machine-secret-v1',
				'replaces' => 'doriath-machine-secret-v1',
				'emittedFromAppVersion' => '1.0.0',
			]],
			$data['upcomingEnvelopeFormats']
		);
	}//end testUpcomingEnvelopeFormatIsAnnouncedNotEmitted()
}//end class
