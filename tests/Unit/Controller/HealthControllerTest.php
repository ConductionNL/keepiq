<?php

/**
 * Unit tests for the HealthController answers: healthy, degraded and database failure.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\HealthController;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The health answer: status, http code and the only keys it may carry.
 */
#[CoversClass(HealthController::class)]
final class HealthControllerTest extends TestCase {
	/**
	 * A database whose query either succeeds or throws.
	 *
	 * @param RuntimeException|null $failure The exception the query throws, or null for a healthy database.
	 *
	 * @return IDBConnection
	 */
	private function db(?RuntimeException $failure = null): IDBConnection {
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'setMaxResults'] as $fluent) {
			$qb->method($fluent)->willReturnSelf();
		}

		if ($failure === null) {
			$qb->method('executeQuery')->willReturn($this->createStub(IResult::class));
		} else {
			$qb->method('executeQuery')->willThrowException($failure);
		}

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		return $db;
	}//end db()

	/**
	 * A controller over the given database and temp directory.
	 *
	 * @param IDBConnection $db      The database double.
	 * @param string        $tempDir The temp base directory the manager reports.
	 *
	 * @return HealthController
	 */
	private function controller(IDBConnection $db, string $tempDir): HealthController {
		$temp = $this->createStub(ITempManager::class);
		$temp->method('getTempBaseDir')->willReturn($tempDir);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('1.2.3');

		return new HealthController(
			request: $this->createStub(IRequest::class),
			db: $db,
			appManager: $apps,
			tempManager: $temp,
			logger: $this->createStub(LoggerInterface::class),
		);
	}//end controller()

	/**
	 * @spec openspec/specs/app-shell/spec.md#scenario-anonymous-health-check-succeeds
	 * @spec openspec/specs/app-shell/spec.md#scenario-health-response-carries-no-secret-material
	 *
	 * @return void
	 */
	public function testAHealthyInstanceAnswersOkWithOnlyTheFourKeys(): void {
		$response = $this->controller(db: $this->db(), tempDir: sys_get_temp_dir())->index();

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(
			expected: [
				'status'  => 'ok',
				'app'     => 'keepiq',
				'version' => '1.2.3',
				'checks'  => ['database' => 'ok', 'filesystem' => 'ok'],
			],
			actual: $response->getData()
		);
	}//end testAHealthyInstanceAnswersOkWithOnlyTheFourKeys()

	/**
	 * @spec openspec/specs/app-shell/spec.md#scenario-degraded-filesystem-does-not-mask-database-health
	 *
	 * @return void
	 */
	public function testAnUnwritableTempDirectoryDegradesWhileTheDatabaseStaysOk(): void {
		$response = $this->controller(db: $this->db(), tempDir: sys_get_temp_dir().'/keepiq-no-such-dir-'.uniqid())->index();

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(expected: 'degraded', actual: $response->getData()['status']);
		$this->assertSame(expected: 'ok', actual: $response->getData()['checks']['database']);
		$this->assertStringStartsWith(prefix: 'failed:', string: $response->getData()['checks']['filesystem']);
	}//end testAnUnwritableTempDirectoryDegradesWhileTheDatabaseStaysOk()

	/**
	 * @spec openspec/specs/app-shell/spec.md#scenario-unreachable-database-reports-an-error
	 *
	 * @return void
	 */
	public function testAThrowingQueryAnswers503WithTheClassNameAndNeverTheMessage(): void {
		$db = $this->db(failure: new RuntimeException('password=hunter2 host=db.internal'));

		$response = $this->controller(db: $db, tempDir: sys_get_temp_dir())->index();

		$this->assertSame(expected: Http::STATUS_SERVICE_UNAVAILABLE, actual: $response->getStatus());
		$this->assertSame(expected: 'error', actual: $response->getData()['status']);
		$this->assertSame(expected: 'failed: RuntimeException', actual: $response->getData()['checks']['database']);
		$this->assertStringNotContainsString(needle: 'hunter2', haystack: json_encode($response->getData()));
	}//end testAThrowingQueryAnswers503WithTheClassNameAndNeverTheMessage()
}//end class
