<?php

/**
 * Unit tests for ApplicationSecretRequestService::listPendingForApplicationVault.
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

use DateTime;
use InvalidArgumentException;
use OCA\Keepiq\Db\SecretRequest;
use OCA\Keepiq\Db\SecretRequestMapper;
use OCA\Keepiq\Service\ApplicationSecretRequestService;
use OCA\Keepiq\Service\SecretRequestOutbox;
use OCA\Keepiq\Service\SecretRequestPolicy;
use OCA\Keepiq\Service\WriteLockService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * An application's pending requests are listed newest first; an empty
 * application id is refused.
 */
#[CoversClass(ApplicationSecretRequestService::class)]
#[UsesClass(SecretRequest::class)]
final class ApplicationSecretRequestPendingListTest extends TestCase {
	/**
	 * The service over the given mapper.
	 *
	 * @param SecretRequestMapper&MockObject $mapper The mapper
	 *
	 * @return ApplicationSecretRequestService
	 */
	private function service(SecretRequestMapper&MockObject $mapper): ApplicationSecretRequestService {
		return new ApplicationSecretRequestService(
			mapper: $mapper,
			policy: $this->createMock(SecretRequestPolicy::class),
			outbox: $this->createMock(SecretRequestOutbox::class),
			writeLockService: $this->createMock(WriteLockService::class),
			logger: $this->createMock(LoggerInterface::class),
			container: $this->createMock(ContainerInterface::class),
		);
	}//end service()

	/**
	 * A request with that status and creation time.
	 *
	 * @param string $status The status
	 * @param DateTime|null $createdAt The creation time
	 *
	 * @return SecretRequest
	 */
	private static function request(string $status, ?DateTime $createdAt): SecretRequest {
		$request = new SecretRequest();
		$request->setStatus($status);
		$request->setCreatedAt($createdAt);
		return $request;
	}//end request()

	/**
	 * An empty application id is refused with code 400, without a lookup.
	 *
	 * @return void
	 */
	public function testAnEmptyApplicationIdIsRefused(): void {
		$mapper = $this->createMock(SecretRequestMapper::class);
		$mapper->expects($this->never())->method('findByApplication');

		try {
			$this->service(mapper: $mapper)->listPendingForApplicationVault(applicationId: '');
			$this->fail('Expected a refusal');
		} catch (InvalidArgumentException $e) {
			$this->assertSame(expected: 'applicationId is required', actual: $e->getMessage());
			$this->assertSame(expected: 400, actual: $e->getCode());
		}
	}//end testAnEmptyApplicationIdIsRefused()

	/**
	 * Only pending requests are listed, newest first, an undated one last.
	 *
	 * @return void
	 */
	public function testPendingRequestsAreListedNewestFirst(): void {
		$old = self::request(status: SecretRequest::STATUS_PENDING, createdAt: new DateTime('@1000'));
		$new = self::request(status: SecretRequest::STATUS_PENDING, createdAt: new DateTime('@3000'));
		$undated = self::request(status: SecretRequest::STATUS_PENDING, createdAt: null);
		$done = self::request(status: SecretRequest::STATUS_FULFILLED, createdAt: new DateTime('@5000'));

		$mapper = $this->createMock(SecretRequestMapper::class);
		$mapper->expects($this->once())->method('findByApplication')->with('app-1')->willReturn([$old, $undated, $done, $new]);

		$this->assertSame(
			expected: [$new, $old, $undated],
			actual: $this->service(mapper: $mapper)->listPendingForApplicationVault(applicationId: 'app-1')
		);
	}//end testPendingRequestsAreListedNewestFirst()
}//end class
