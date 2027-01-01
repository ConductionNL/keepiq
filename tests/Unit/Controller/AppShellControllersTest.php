<?php

/**
 * Unit tests for Keepiq's own shell controllers and admin section (ADR-006):
 * health, metrics, preferences and the settings section.
 *
 * @category Test
 * @package  OCA\Keepiq\Tests\Unit\Controller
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

namespace OCA\Keepiq\Tests\Unit\Controller;

use OCA\Keepiq\Controller\HealthController;
use OCA\Keepiq\Controller\MetricsController;
use OCA\Keepiq\Controller\PreferencesController;
use OCA\Keepiq\Sections\SettingsSection;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IFunctionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for HealthController, MetricsController, PreferencesController and
 * SettingsSection.
 */
#[AllowMockObjectsWithoutExpectations]
final class AppShellControllersTest extends TestCase {
	/**
	 * A database whose query builder runs, or throws on executeQuery().
	 *
	 * @param \Throwable|null $failure Thrown by executeQuery() when set
	 * @param string          $count   What fetchOne() answers
	 * @param array           $params  Receives createNamedParameter() values
	 *
	 * @return IDBConnection
	 */
	private function db(?\Throwable $failure = null, string $count = '0', array &$params = []): IDBConnection {
		$qb = $this->createStub(IQueryBuilder::class);
		foreach (['select', 'from', 'where', 'setMaxResults'] as $fluent) {
			$qb->method($fluent)->willReturnSelf();
		}

		$qb->method('createNamedParameter')->willReturnCallback(function (mixed $value) use (&$params): string {
			$params[] = $value;
			return ':p';
		});
		$expr = $this->createStub(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq');
		$qb->method('expr')->willReturn($expr);
		$func = $this->createStub(IFunctionBuilder::class);
		$func->method('count')->willReturn($this->createStub(IQueryFunction::class));
		$qb->method('func')->willReturn($func);

		$result = $this->createStub(IResult::class);
		$result->method('fetchOne')->willReturn($count);
		if ($failure !== null) {
			$qb->method('executeQuery')->willThrowException($failure);
		} else {
			$qb->method('executeQuery')->willReturn($result);
		}

		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);
		return $db;
	}//end db()

	/**
	 * An app manager reporting Keepiq's version.
	 *
	 * @return IAppManager
	 */
	private function appManager(): IAppManager {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->willReturnMap([['keepiq', '0.3.7']]);
		return $appManager;
	}//end appManager()

	/**
	 * A health controller over the given database and temp directory.
	 *
	 * @param IDBConnection $db      The database
	 * @param string        $tempDir The temp base directory
	 *
	 * @return HealthController
	 */
	private function health(IDBConnection $db, string $tempDir): HealthController {
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTempBaseDir')->willReturn($tempDir);
		return new HealthController(
			$this->createStub(IRequest::class),
			$db,
			$this->appManager(),
			$temp,
			$this->createStub(LoggerInterface::class)
		);
	}//end health()

	/**
	 * Healthy: 200, status ok, and only the four keys.
	 *
	 * @spec openspec/specs/app-shell/spec.md#scenario-anonymous-health-check-succeeds
	 * @spec openspec/specs/app-shell/spec.md#scenario-health-response-carries-no-secret-material
	 *
	 * @return void
	 */
	public function testHealthIsOkWithOnlyTheFourKeys(): void {
		$response = $this->health(db: $this->db(), tempDir: sys_get_temp_dir())->index();

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(
			['status' => 'ok', 'app' => 'keepiq', 'version' => '0.3.7', 'checks' => ['database' => 'ok', 'filesystem' => 'ok']],
			$response->getData()
		);
	}//end testHealthIsOkWithOnlyTheFourKeys()

	/**
	 * A non-writable temp directory degrades, but stays 200.
	 *
	 * @spec openspec/specs/app-shell/spec.md#scenario-degraded-filesystem-does-not-mask-database-health
	 *
	 * @return void
	 */
	public function testHealthDegradesOnTheFilesystem(): void {
		$response = $this->health(db: $this->db(), tempDir: '/nonexistent-keepiq-health-dir')->index();
		$data = $response->getData();

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame('degraded', $data['status']);
		self::assertSame('ok', $data['checks']['database']);
		self::assertStringStartsWith('failed:', $data['checks']['filesystem']);
	}//end testHealthDegradesOnTheFilesystem()

	/**
	 * A failing database is 503 with the exception class only, never its message.
	 *
	 * @spec openspec/specs/app-shell/spec.md#scenario-unreachable-database-reports-an-error
	 *
	 * @return void
	 */
	public function testHealthErrorsOnTheDatabaseWithoutLeakingTheMessage(): void {
		$db = $this->db(failure: new \RuntimeException('SECRET-DSN password=CHANGE_ME'));
		$response = $this->health(db: $db, tempDir: sys_get_temp_dir())->index();
		$data = $response->getData();

		self::assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $response->getStatus());
		self::assertSame('error', $data['status']);
		self::assertSame('failed: RuntimeException', $data['checks']['database']);
		self::assertStringNotContainsString('SECRET', json_encode($data));
	}//end testHealthErrorsOnTheDatabaseWithoutLeakingTheMessage()

	/**
	 * A namespaced exception is named by its short class only.
	 *
	 * @return void
	 */
	public function testHealthNamesANamespacedFailureByItsShortClass(): void {
		$db = $this->db(failure: new \OCP\DB\Exception('SECRET-DSN'));
		$data = $this->health(db: $db, tempDir: sys_get_temp_dir())->index()->getData();

		self::assertSame('failed: Exception', $data['checks']['database']);
	}//end testHealthNamesANamespacedFailureByItsShortClass()

	/**
	 * Metrics: the three series, the active-only count and the content type.
	 *
	 * @spec openspec/specs/app-shell/spec.md#scenario-metrics-report-the-active-suite-count
	 *
	 * @return void
	 */
	public function testMetricsReportTheActiveSuiteCount(): void {
		$params = [];
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturnMap([['version', 'unknown', '35.0.0.1']]);
		$controller = new MetricsController(
			$this->createStub(IRequest::class),
			$this->db(count: '4', params: $params),
			$this->appManager(),
			$config,
			$this->createStub(LoggerInterface::class)
		);

		$response = $controller->index();
		$body = $response->render();

		// getHeaders() resolves server services; read the header as set.
		$headers = (new \ReflectionProperty(\OCP\AppFramework\Http\Response::class, 'headers'))->getValue($response);
		self::assertSame(MetricsController::CONTENT_TYPE, $headers['Content-Type']);
		self::assertStringContainsString('keepiq_info{version="0.3.7",php_version="' . PHP_VERSION . '",nextcloud_version="35.0.0.1"} 1' . "\n", $body);
		self::assertStringContainsString("# TYPE keepiq_up gauge\nkeepiq_up 1\n", $body);
		self::assertStringContainsString("# HELP keepiq_suites_total Total number of active encryption suites\n# TYPE keepiq_suites_total gauge\nkeepiq_suites_total 4\n", $body);
		self::assertSame(['active'], $params, 'the count filters on status = active');
	}//end testMetricsReportTheActiveSuiteCount()

	/**
	 * A failing count leaves only that series out; the scrape still succeeds.
	 *
	 * @return void
	 */
	public function testMetricsSurviveAFailingCount(): void {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('35.0.0.1');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('warning');
		$controller = new MetricsController(
			$this->createStub(IRequest::class),
			$this->db(failure: new \RuntimeException('database gone')),
			$this->appManager(),
			$config,
			$logger
		);

		$body = $controller->index()->render();

		self::assertStringContainsString("keepiq_up 1\n", $body);
		self::assertStringContainsString('keepiq_info{', $body);
		self::assertStringNotContainsString('keepiq_suites_total', $body);
		self::assertStringEndsWith("keepiq_up 1\n\n", $body, 'nothing follows the liveness series when the count fails');
	}//end testMetricsSurviveAFailingCount()

	/**
	 * A preferences controller over an in-memory user-value store.
	 *
	 * @param array<string,array<string,string>> $store  uid => key => value
	 * @param string|null                        $userId The logged-in user
	 *
	 * @return PreferencesController
	 */
	private function preferences(array &$store, ?string $userId): PreferencesController {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			function (string $uid, string $app, string $key, mixed $default = '') use (&$store) {
				self::assertSame('keepiq', $app);
				return $store[$uid][$key] ?? $default;
			}
		);
		$config->method('setUserValue')->willReturnCallback(
			function (string $uid, string $app, string $key, string $value) use (&$store): void {
				self::assertSame('keepiq', $app);
				$store[$uid][$key] = $value;
			}
		);
		$config->method('deleteUserValue')->willReturnCallback(
			function (string $uid, string $app, string $key) use (&$store): void {
				unset($store[$uid][$key]);
			}
		);

		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($userId !== null) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($userId);
		}

		$session->method('getUser')->willReturn($user);
		return new PreferencesController($this->createStub(IRequest::class), $config, $session);
	}//end preferences()

	/**
	 * The walkthrough preference round-trips under the AppHost storage key.
	 *
	 * @spec openspec/specs/app-shell/spec.md#scenario-the-walkthrough-preference-round-trips
	 *
	 * @return void
	 */
	public function testThePreferenceRoundTripsUnderTheLegacyKey(): void {
		$store = [];
		$alice = $this->preferences(store: $store, userId: 'alice');

		self::assertSame(['value' => '0.3.7'], $alice->setPreference(key: 'walkthrough_completed_version', value: '0.3.7')->getData());
		self::assertSame(['value' => '0.3.7'], $alice->getPreference(key: 'walkthrough_completed_version')->getData());
		self::assertSame(['alice' => ['pref_walkthroughcompletedversion' => '0.3.7']], $store);
	}//end testThePreferenceRoundTripsUnderTheLegacyKey()

	/**
	 * Preferences are per user.
	 *
	 * @spec openspec/specs/app-shell/spec.md#scenario-preferences-are-per-user
	 *
	 * @return void
	 */
	public function testPreferencesArePerUser(): void {
		$store = ['alice' => ['pref_walkthroughcompletedversion' => '0.3.7']];

		self::assertSame(['value' => null], $this->preferences(store: $store, userId: 'bob')->getPreference(key: 'walkthrough_completed_version')->getData());
	}//end testPreferencesArePerUser()

	/**
	 * An empty PUT deletes and answers null; an invalid key is 400 and touches nothing.
	 *
	 * @spec openspec/specs/app-shell/spec.md#scenario-an-invalid-key-is-refused
	 *
	 * @return void
	 */
	public function testEmptyPutDeletesAndAnInvalidKeyIsRefused(): void {
		$store = ['alice' => ['pref_tour' => 'done']];
		$alice = $this->preferences(store: $store, userId: 'alice');

		self::assertSame(['value' => null], $alice->setPreference(key: 'tour', value: '')->getData());
		self::assertSame(['alice' => []], $store);

		$refused = $alice->getPreference(key: ' !');
		self::assertSame(Http::STATUS_BAD_REQUEST, $refused->getStatus());
		self::assertSame(Http::STATUS_BAD_REQUEST, $alice->setPreference(key: '___', value: 'x')->getStatus());
		self::assertSame(['alice' => []], $store, 'an invalid key writes nothing');

		$tooLarge = $alice->setPreference(key: 'tour', value: str_repeat('x', 4097));
		self::assertSame(Http::STATUS_BAD_REQUEST, $tooLarge->getStatus());
		self::assertSame(['alice' => []], $store, 'an oversized value writes nothing');
		self::assertSame(['value' => str_repeat('x', 4096)], $alice->setPreference(key: 'tour', value: str_repeat('x', 4096))->getData());
	}//end testEmptyPutDeletesAndAnInvalidKeyIsRefused()

	/**
	 * Without a session the preferences answer 401.
	 *
	 * @return void
	 */
	public function testPreferencesNeedASession(): void {
		$store = [];

		self::assertSame(Http::STATUS_UNAUTHORIZED, $this->preferences(store: $store, userId: null)->getPreference(key: 'tour')->getStatus());
	}//end testPreferencesNeedASession()

	/**
	 * The section keeps the id, name, priority and icon of the AppHost section.
	 *
	 * @return void
	 */
	public function testTheSettingsSectionKeepsItsPlace(): void {
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('imagePath')->willReturnMap([['keepiq', 'app-dark.svg', '/apps/keepiq/img/app-dark.svg']]);
		$section = new SettingsSection($urls);

		self::assertSame('keepiq', $section->getID());
		self::assertSame('Keepiq', $section->getName());
		self::assertSame(75, $section->getPriority());
		self::assertSame('/apps/keepiq/img/app-dark.svg', $section->getIcon());
	}//end testTheSettingsSectionKeepsItsPlace()
}//end class
