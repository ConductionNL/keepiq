<?php

/**
 * Unit tests for the first-time setup wizard endpoints.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\SetupController;
use OCA\Keepiq\Kernel\Contracts\ExampleSetLoaderInterface;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Status, pick and the two actions of the setup contract.
 */
#[CoversClass(SetupController::class)]
#[AllowMockObjectsWithoutExpectations]
class SetupControllerTest extends TestCase {
	/** @var array<string,string> */
	private array $config = [];

	/** @var ExampleSetLoaderInterface&MockObject */
	private ExampleSetLoaderInterface $loader;

	/** @var ILockingProvider&MockObject */
	private ILockingProvider $locks;

	/**
	 * Fresh doubles over an in-memory app config.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->config = [];
		$this->loader = $this->createMock(ExampleSetLoaderInterface::class);
		$this->loader->method('listChoices')->willReturn([['id' => 'zuiddrecht', 'label' => 'Zuiddrecht', 'description' => '']]);
		$this->locks = $this->createMock(ILockingProvider::class);
	}//end setUp()

	/**
	 * The controller over the given request params.
	 *
	 * @param array<string,mixed> $params The request params
	 *
	 * @return SetupController
	 */
	private function controller(array $params = []): SetupController {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => ($this->config[$key] ?? $default));
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value): bool {
			$this->config[$key] = $value;
			return true;
		});

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(fn (string $key, $default = null) => ($params[$key] ?? $default));

		return new SetupController($request, $appConfig, $this->loader, $this->createStub(LoggerInterface::class), $this->locks);
	}//end controller()

	/**
	 * A fresh install reports the step open, offers None first and never gates the app.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#scenario-fresh-install
	 *
	 * @return void
	 */
	public function testStatusOnFreshInstallLeavesTheStepOpen(): void {
		$data = $this->controller()->status()->getData();

		self::assertTrue($data['completed']);
		self::assertFalse($data['steps']['example-set']['done']);
		self::assertSame('none', $data['datasets'][0]['id']);
		self::assertSame('zuiddrecht', $data['datasets'][1]['id']);
	}//end testStatusOnFreshInstallLeavesTheStepOpen()

	/**
	 * Declining answers the step and loads nothing.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#scenario-declining
	 *
	 * @return void
	 */
	public function testSkipRecordsTheAnswerWithoutLoading(): void {
		$this->loader->expects(self::never())->method('load');

		$response = $this->controller()->runAction('skip-example-set');

		self::assertTrue($response->getData()['success']);
		self::assertSame('none', $this->config['example_set']);
		self::assertSame('skipped', $this->config['example_set_decided']);
	}//end testSkipRecordsTheAnswerWithoutLoading()

	/**
	 * Loading with no pick is refused and loads nothing.
	 *
	 * @return void
	 */
	public function testLoadWithoutAPickIsRefused(): void {
		$this->loader->expects(self::never())->method('load');

		$response = $this->controller()->runAction('load-example-set');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}//end testLoadWithoutAPickIsRefused()

	/**
	 * A posted set loads under the lock, is recorded and returns the passwords once.
	 *
	 * @return void
	 */
	public function testLoadInstallsRecordsAndReturnsPasswords(): void {
		$this->loader->expects(self::once())->method('load')->with('zuiddrecht')
			->willReturn(['ok' => true, 'message' => 'Installed.', 'passwords' => ['pieter' => 'x1']]);
		$this->locks->expects(self::once())->method('acquireLock');
		$this->locks->expects(self::once())->method('releaseLock');

		$response = $this->controller(['dataset' => 'zuiddrecht'])->runAction('load-example-set');

		self::assertTrue($response->getData()['success']);
		self::assertSame(['pieter' => 'x1'], $response->getData()['passwords']);
		self::assertSame('installed', $this->config['example_set_decided']);
		self::assertArrayNotHasKey('passwords', $this->config);
	}//end testLoadInstallsRecordsAndReturnsPasswords()

	/**
	 * A failed load answers 500 and leaves the step open.
	 *
	 * @return void
	 */
	public function testFailedLoadLeavesTheStepOpen(): void {
		$this->loader->method('load')->willThrowException(new \RuntimeException('Enable OpenRegister.'));

		$response = $this->controller(['dataset' => 'zuiddrecht'])->runAction('load-example-set');

		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		self::assertArrayNotHasKey('example_set_decided', $this->config);
	}//end testFailedLoadLeavesTheStepOpen()

	/**
	 * A second load while one runs answers 409.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md#scenario-concurrent-load
	 *
	 * @return void
	 */
	public function testConcurrentLoadAnswersConflict(): void {
		$this->locks->method('acquireLock')->willThrowException(new LockedException('x'));
		$this->loader->expects(self::never())->method('load');

		$response = $this->controller(['dataset' => 'zuiddrecht'])->runAction('load-example-set');

		self::assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}//end testConcurrentLoadAnswersConflict()

	/**
	 * An unknown set is refused when picked and an unknown action is a 404.
	 *
	 * @return void
	 */
	public function testUnknownSetAndActionAreRefused(): void {
		self::assertSame(Http::STATUS_BAD_REQUEST, $this->controller(['example_set' => 'nope'])->saveConfig()->getStatus());
		self::assertSame(Http::STATUS_NOT_FOUND, $this->controller()->runAction('nope')->getStatus());
		self::assertSame([], $this->config);
	}//end testUnknownSetAndActionAreRefused()

	/**
	 * A known pick is stored under the one named key.
	 *
	 * @return void
	 */
	public function testSaveConfigStoresAKnownPick(): void {
		$response = $this->controller(['example_set' => ['zuiddrecht']])->saveConfig();

		self::assertSame(['example_set' => 'zuiddrecht'], $response->getData()['config']);
		self::assertSame('zuiddrecht', $this->config['example_set']);
	}//end testSaveConfigStoresAKnownPick()

	/**
	 * Saving without a pick answers success and stores nothing.
	 *
	 * @return void
	 */
	public function testSaveConfigWithoutAPickStoresNothing(): void {
		$response = $this->controller()->saveConfig();

		self::assertSame(['success' => true, 'config' => []], $response->getData());
		self::assertSame([], $this->config);
	}//end testSaveConfigWithoutAPickStoresNothing()

	/**
	 * Loading a set the app does not ship is refused before anything is installed.
	 *
	 * @return void
	 */
	public function testLoadingAnUnknownSetIsRefused(): void {
		$this->loader->expects($this->never())->method('load');
		$response = $this->controller(['dataset' => 'nope'])->runAction('load-example-set');

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame('Unknown example set.', $response->getData()['message']);
		self::assertSame([], $this->config);
	}//end testLoadingAnUnknownSetIsRefused()
}//end class
