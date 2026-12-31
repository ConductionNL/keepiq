<?php

/**
 * Tests for PassworkCallProxy and PassworkReadPaths: the passwork-sync call proxy (design D2).
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Service\Passwork
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Service\Passwork;

use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Service\Passwork\PassworkCallProxy;
use OCA\Keepiq\Service\Passwork\PassworkReadPaths;
use OCA\Keepiq\Service\Passwork\PassworkSyncSettings;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A stand-in for integriq's ConnectionCallRequestedEvent with the same constructor and answer API.
 */
class FakeConnectionCallEvent extends Event {

	/** @var array<int, mixed> */
	public array $args;

	public bool $handled = false;

	public ?array $result = null;

	public ?array $refusal = null;

	public function __construct(mixed ...$args) {
		parent::__construct();
		$this->args = $args;
	}

	public function isHandled(): bool {
		return $this->handled;
	}

	public function getResult(): ?array {
		return $this->result;
	}

	public function getRefusal(): ?array {
		return $this->refusal;
	}
}

#[AllowMockObjectsWithoutExpectations]
class PassworkCallProxyTest extends TestCase {

	private PassworkSyncSettings&MockObject $settings;

	private IEventDispatcher&MockObject $dispatcher;

	private LoggerInterface&MockObject $logger;

	/** @var array<int, array<string, mixed>> */
	private array $logged = [];

	protected function setUp(): void {
		$this->settings = $this->createMock(PassworkSyncSettings::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->method('info')->willReturnCallback(function (string $message, array $context = []): void {
			$this->logged[] = ['message' => $message] + $context;
		});
	}

	private function proxy(string $eventClass = FakeConnectionCallEvent::class): PassworkCallProxy {
		return new PassworkCallProxy(
			settings: $this->settings,
			readPaths: new PassworkReadPaths(),
			dispatcher: $this->dispatcher,
			logger: $this->logger,
			eventClass: $eventClass,
		);
	}

	private function owner(bool $owner = true, bool $stopped = false): void {
		$this->settings->method('isSyncOwner')->willReturn($owner);
		$this->settings->method('isStopped')->willReturn($stopped);
	}

	private function refusalOf(callable $call): PassworkSyncException {
		try {
			$call();
		} catch (PassworkSyncException $exception) {
			return $exception;
		}

		self::fail('Expected a refusal');
	}

	public function testANonOwnerIsRefusedWith403AndNoEventIsSent(): void {
		$this->owner(owner: false);
		$this->dispatcher->expects(self::never())->method('dispatchTyped');

		$refusal = $this->refusalOf(fn () => $this->proxy()->call(uid: 'eve', request: ['method' => 'GET', 'path' => '/api/v1/vaults']));

		self::assertSame(403, $refusal->getStatus());
		self::assertSame('forbidden', $refusal->getCheck());
	}

	public function testTheOwnerCheckComesBeforeThePathCheck(): void {
		$this->owner(owner: false);

		$refusal = $this->refusalOf(fn () => $this->proxy()->call(uid: 'eve', request: ['method' => 'DELETE', 'path' => '/api/v1/items/abc']));

		self::assertSame(403, $refusal->getStatus());
	}

	public function testAStoppedSyncAnswers409(): void {
		$this->owner(stopped: true);
		$this->dispatcher->expects(self::never())->method('dispatchTyped');

		$refusal = $this->refusalOf(fn () => $this->proxy()->call(uid: 'ruben', request: ['method' => 'GET', 'path' => '/api/v1/vaults']));

		self::assertSame(409, $refusal->getStatus());
		self::assertSame('stopped', $refusal->getCheck());
	}

	public function testAWritePathIsRefusedWith400NamingThePath(): void {
		$this->owner();
		$this->dispatcher->expects(self::never())->method('dispatchTyped');

		$refusal = $this->refusalOf(fn () => $this->proxy()->call(uid: 'ruben', request: ['method' => 'PATCH', 'path' => '/api/v1/items/abc']));

		self::assertSame(400, $refusal->getStatus());
		self::assertSame('refused-path', $refusal->getCheck());
		self::assertStringContainsString('PATCH /api/v1/items/abc', $refusal->getMessage());
	}

	public function testABatchHoldingOneDeleteIsRefused(): void {
		$this->owner();
		$this->dispatcher->expects(self::never())->method('dispatchTyped');
		$body = ['requests' => [
			['method' => 'GET', 'relativeUrl' => '/api/v1/items/a1'],
			['method' => 'DELETE', 'relativeUrl' => '/api/v1/items/a2'],
		]];

		$refusal = $this->refusalOf(fn () => $this->proxy()->call(uid: 'ruben', request: ['method' => 'POST', 'path' => '/api/v1/batch', 'body' => $body]));

		self::assertSame(400, $refusal->getStatus());
		self::assertStringContainsString('DELETE /api/v1/items/a2', $refusal->getMessage());
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refusedReads(): array {
		return [
			'unknown path' => ['GET', '/api/v1/users'],
			'dot segment' => ['GET', '/api/v1/items/../users/keys'],
			'item sub-resource' => ['GET', '/api/v1/items/a1/history'],
			'POST on a read path' => ['POST', '/api/v1/vaults'],
			'query in the path' => ['GET', '/api/v1/vaults?x=1'],
		];
	}

	#[DataProvider('refusedReads')]
	public function testOnlyTheDesignedReadPathsPass(string $method, string $path): void {
		$this->expectException(PassworkSyncException::class);
		(new PassworkReadPaths())->templateFor(method: $method, path: $path);
	}

	public function testABatchWithoutRequestsIsRefused(): void {
		$this->expectException(PassworkSyncException::class);
		(new PassworkReadPaths())->templateFor(method: 'POST', path: '/api/v1/batch', body: ['requests' => []]);
	}

	public function testWithoutIntegriqTheAnswerIsNotAvailableAndNoEventIsSent(): void {
		$this->owner();
		$this->dispatcher->expects(self::never())->method('dispatchTyped');

		$refusal = $this->refusalOf(fn () => $this->proxy(eventClass: 'OCA\\Integriq\\Event\\Absent')->call(uid: 'ruben', request: ['method' => 'GET', 'path' => '/api/v1/vaults']));

		self::assertSame(503, $refusal->getStatus());
		self::assertSame('not-available', $refusal->getCheck());
	}

	public function testAnOwnersReadReachesIntegriqWithTheHashAsAHeader(): void {
		$this->owner();
		$sent = null;
		$this->dispatcher->expects(self::once())->method('dispatchTyped')->willReturnCallback(function (object $event) use (&$sent): void {
			$sent = $event;
			$event->handled = true;
			$event->result = ['status' => 200, 'body' => ['data' => [['name' => 'pw-canary-7f3a']]], 'sourceSlug' => 'passwork'];
		});

		$answer = $this->proxy()->call(uid: 'ruben', request: [
			'method' => 'GET', 'path' => '/api/v1/vaults/v123', 'query' => ['x' => '1'], 'masterKeyHash' => 'hash-abc',
		]);

		self::assertSame(['status' => 200, 'body' => ['data' => [['name' => 'pw-canary-7f3a']]]], $answer);
		self::assertSame(['keepiq', 'passwork', 'GET', '/api/v1/vaults/v123', ['x' => '1'], null, '', ['X-Master-Key-Hash' => 'hash-abc']], $sent->args);
	}

	public function testABatchOfReadsPassesWithItsBody(): void {
		$this->owner();
		$sent = null;
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(function (object $event) use (&$sent): void {
			$sent = $event;
			$event->handled = true;
			$event->result = ['status' => 200, 'body' => [], 'sourceSlug' => 'passwork'];
		});
		$body = ['requests' => [['method' => 'GET', 'relativeUrl' => '/api/v1/items/a1'], ['method' => 'get', 'relativeUrl' => '/api/v1/items/a2/attachment/b9']]];

		$this->proxy()->call(uid: 'ruben', request: ['method' => 'POST', 'path' => '/api/v1/batch', 'body' => $body]);

		self::assertSame($body, $sent->args[5]);
	}

	public function testIntegriqsRefusalIsPassedOn(): void {
		$this->owner();
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			$event->handled = true;
			$event->refusal = ['code' => 'not-linked', 'reason' => 'No source is linked to passwork'];
		});

		$answer = $this->proxy()->call(uid: 'ruben', request: ['method' => 'GET', 'path' => '/api/v1/folders']);

		self::assertSame(['code' => 'not-linked', 'reason' => 'No source is linked to passwork'], $answer);
	}

	public function testAnUnansweredEventIsNotAvailable(): void {
		$this->owner();
		$this->dispatcher->method('dispatchTyped');

		$refusal = $this->refusalOf(fn () => $this->proxy()->call(uid: 'ruben', request: ['method' => 'GET', 'path' => '/api/v1/folders']));

		self::assertSame(503, $refusal->getStatus());
	}

	public function testTheLogHoldsOnlyTheTemplateAndTheStatus(): void {
		$this->owner();
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			$event->handled = true;
			$event->result = ['status' => 200, 'body' => ['name' => 'pw-canary-7f3a', 'login' => 'canary@example.org'], 'sourceSlug' => 'passwork'];
		});

		$this->proxy()->call(uid: 'ruben', request: [
			'method' => 'GET', 'path' => '/api/v1/items/i42/attachment/att7', 'masterKeyHash' => 'secret-hash',
		]);

		self::assertSame([['message' => 'Keepiq Passwork sync call', 'method' => 'GET', 'path' => '/api/v1/items/{id}/attachment/{attachmentId}', 'outcome' => '200']], $this->logged);
		$text = json_encode($this->logged);
		foreach (['pw-canary-7f3a', 'canary@example.org', 'secret-hash', 'i42', 'att7'] as $leak) {
			self::assertStringNotContainsString($leak, (string)$text);
		}
	}
}
