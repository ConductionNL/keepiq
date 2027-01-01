<?php

/**
 * Unit tests for the early refusals of JwtAuthService.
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

use OCA\Keepiq\Db\Application;
use OCA\Keepiq\Db\ApplicationMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Service\ApplicationJwkResolver;
use OCA\Keepiq\Service\AudiencePolicy;
use OCA\Keepiq\Service\JwtAssertionVerifier;
use OCA\Keepiq\Service\JwtAuthService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * An empty assertion is refused before verification; an access token bound
 * to an application that is gone or not active resolves to nothing.
 */
#[CoversClass(JwtAuthService::class)]
#[UsesClass(Application::class)]
#[UsesClass(AudiencePolicy::class)]
#[UsesClass(AuditEventFactory::class)]
#[AllowMockObjectsWithoutExpectations]
final class JwtAuthServiceRefusalsTest extends TestCase {
	/**
	 * Application mapper mock.
	 *
	 * @var ApplicationMapper&MockObject
	 */
	private ApplicationMapper&MockObject $applications;

	/**
	 * Assertion verifier mock.
	 *
	 * @var JwtAssertionVerifier&MockObject
	 */
	private JwtAssertionVerifier&MockObject $verifier;

	/**
	 * Build the service; the token cache maps "tok" to "app-1".
	 *
	 * @return JwtAuthService
	 */
	private function service(): JwtAuthService {
		$this->applications = $this->createMock(ApplicationMapper::class);
		$this->verifier = $this->createMock(JwtAssertionVerifier::class);

		$cache = $this->createStub(ICache::class);
		$cache->method('get')->willReturnMap([['tok', 'app-1']]);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturn($cache);

		return new JwtAuthService(
			applicationMapper: $this->applications,
			cacheFactory: $factory,
			verifier: $this->verifier,
			keyResolver: $this->createStub(ApplicationJwkResolver::class),
		);
	}//end service()

	/**
	 * An empty assertion is refused without reading claims.
	 *
	 * @return void
	 */
	public function testAnEmptyAssertionIsRefused(): void {
		$service = $this->service();
		$this->verifier->expects($this->never())->method('readAcceptableClaims');

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Assertion is empty');
		$service->verifyAssertion(assertion: '');
	}//end testAnEmptyAssertionIsRefused()

	/**
	 * A token whose application row is gone resolves to null.
	 *
	 * @return void
	 */
	public function testATokenOfAMissingApplicationResolvesToNull(): void {
		$service = $this->service();
		$this->applications->expects($this->once())->method('findById')->with('app-1')->willThrowException(new DoesNotExistException('gone'));

		$this->assertNull($service->validateAccessToken(accessToken: 'tok'));
	}//end testATokenOfAMissingApplicationResolvesToNull()

	/**
	 * A token of an application that is not active resolves to null; an
	 * active one resolves to the application.
	 *
	 * @return void
	 */
	public function testATokenOfAnInactiveApplicationResolvesToNull(): void {
		$service = $this->service();
		$application = new Application();
		$application->setStatus(Application::STATUS_PENDING);
		$this->applications->method('findById')->willReturnMap([['app-1', $application]]);

		$this->assertNull($service->validateAccessToken(accessToken: 'tok'));

		$application->setStatus(Application::STATUS_ACTIVE);
		$this->assertSame(expected: $application, actual: $service->validateAccessToken(accessToken: 'tok'));
	}//end testATokenOfAnInactiveApplicationResolvesToNull()
}//end class
