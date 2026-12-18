<?php

/**
 * Keepiq SetupController.
 *
 * The ADR-042 first-time setup contract:
 *
 *   GET  /api/setup/status            per-step state
 *   POST /api/setup/action/{actionId} load-example-set | skip-example-set
 *   POST /api/setup/config            records the picked set
 *
 * A fresh install loads nothing. The wizard only asks whether to load the
 * example set the app ships; it asks nothing the app does not act on.
 *
 * @category Controller
 * @package  OCA\Keepiq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Keepiq\Controller;

use OCA\Keepiq\Kernel\AppIdentity;
use OCA\Keepiq\Kernel\Contracts\ExampleSetLoaderInterface;
use OCA\Keepiq\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * First-time setup wizard endpoints.
 *
 * @spec exclude ADR-042 setup contract; its spec lands with openspec/changes/setup-example-set-wizard.
 */
class SetupController extends Controller {
	/**
	 * Setup contract version; matches manifest.setup.version.
	 */
	private const SETUP_VERSION = 1;

	/**
	 * App config key: the example-set step was answered (a set loaded or declined).
	 */
	public const DECIDED_KEY = 'example_set_decided';

	/**
	 * App config key: the set the administrator picked ('none' for no set).
	 */
	public const SET_KEY = 'example_set';

	/**
	 * The pick that means no example data.
	 */
	public const NONE = 'none';

	/**
	 * Constructor.
	 *
	 * @param IRequest                  $request         The request
	 * @param IAppConfig                $appConfig       Records the answer
	 * @param ExampleSetLoaderInterface $loader          Installs a set
	 * @param LoggerInterface           $logger          Records a failed load
	 * @param ILockingProvider|null     $lockingProvider Serialises loads
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly IAppConfig $appConfig,
		private readonly ExampleSetLoaderInterface $loader,
		private readonly LoggerInterface $logger,
		private readonly ?ILockingProvider $lockingProvider = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Report per-step setup status. No step is required, so completed is true.
	 *
	 * @return JSONResponse The status document
	 *
	 * @spec exclude ADR-042 setup contract; see the setup-example-set-wizard change.
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function status(): JSONResponse {
		$answered = ($this->appConfig->getValueString(AppIdentity::APP_ID, self::DECIDED_KEY, '') !== ''
			|| $this->appConfig->getValueString(AppIdentity::APP_ID, self::SET_KEY, '') !== '');

		$datasets = $this->loader->listChoices();
		array_unshift(
			$datasets,
			['id' => self::NONE, 'label' => 'None', 'description' => 'Start empty. Pick this on a production install.']
		);

		return new JSONResponse(
			data: [
				'version'   => self::SETUP_VERSION,
				'completed' => true,
				'datasets'  => $datasets,
				'available' => $this->loader->isAvailable(),
				'steps'     => [
					'welcome'     => ['done' => true],
					'example-set' => ['done' => $answered],
					'done'        => ['done' => true],
				],
			]
		);
	}//end status()

	/**
	 * Persist the picked set. Only one named key is ever written.
	 *
	 * @return JSONResponse `{ success, config }`
	 *
	 * @spec exclude ADR-042 setup contract; see the setup-example-set-wizard change.
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function saveConfig(): JSONResponse {
		$value = $this->request->getParam(self::SET_KEY);
		if ($value === null) {
			return new JSONResponse(data: ['success' => true, 'config' => []]);
		}

		$set = $value;
		if (is_array($value) === true) {
			$set = ($value[0] ?? null);
		}
		if (is_string($set) === false || $this->isKnown(set: $set) === false) {
			return new JSONResponse(
				data: ['success' => false, 'message' => 'Unknown example set.'],
				statusCode: Http::STATUS_BAD_REQUEST,
			);
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::SET_KEY, $set);

		return new JSONResponse(data: ['success' => true, 'config' => [self::SET_KEY => $set]]);
	}//end saveConfig()

	/**
	 * Run a setup action.
	 *
	 * @param string $actionId `load-example-set` or `skip-example-set`
	 *
	 * @return JSONResponse `{ success, message }`
	 *
	 * @openapi-status 400 409 500
	 *
	 * @spec exclude ADR-042 setup contract; see the setup-example-set-wizard change.
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function runAction(string $actionId): JSONResponse {
		if ($actionId === 'skip-example-set') {
			return $this->skip();
		}

		if ($actionId === 'load-example-set') {
			return $this->load();
		}

		return new JSONResponse(
			data: ['success' => false, 'message' => 'Unknown setup action: '.$actionId],
			statusCode: Http::STATUS_NOT_FOUND,
		);
	}//end runAction()

	/**
	 * Whether a set id is 'none' or one the app ships.
	 *
	 * @param string $set The set id
	 *
	 * @return bool
	 */
	private function isKnown(string $set): bool {
		if ($set === self::NONE) {
			return true;
		}

		foreach ($this->loader->listChoices() as $choice) {
			if ($choice['id'] === $set) {
				return true;
			}
		}

		return false;
	}//end isKnown()

	/**
	 * Record that no example data is wanted. Declining is an answer.
	 *
	 * @return JSONResponse
	 */
	private function skip(): JSONResponse {
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::SET_KEY, self::NONE);
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::DECIDED_KEY, 'skipped');

		return new JSONResponse(data: ['success' => true, 'message' => 'No example data was loaded.']);
	}//end skip()

	/**
	 * Load the posted or stored set. Nothing is loaded unless one was picked.
	 *
	 * @return JSONResponse
	 */
	private function load(): JSONResponse {
		$posted = $this->request->getParam('dataset');
		$set    = $posted;
		if (is_string($posted) === false) {
			$set = $this->appConfig->getValueString(AppIdentity::APP_ID, self::SET_KEY, '');
		}

		if ($set === '') {
			return new JSONResponse(
				data: ['success' => false, 'message' => 'Pick an example set first.'],
				statusCode: Http::STATUS_BAD_REQUEST,
			);
		}

		if ($this->isKnown(set: $set) === false) {
			return new JSONResponse(
				data: ['success' => false, 'message' => 'Unknown example set.'],
				statusCode: Http::STATUS_BAD_REQUEST,
			);
		}

		if ($set === self::NONE) {
			return $this->skip();
		}

		return $this->install(set: $set);
	}//end load()

	/**
	 * Install a set under a lock; a failure is logged and leaves the step open.
	 *
	 * @param string $set The set id
	 *
	 * @return JSONResponse
	 */
	private function install(string $set): JSONResponse {
		$lock = 'keepiq/setup/example-set';
		try {
			$this->lockingProvider?->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE, 'Keepiq example data');
		} catch (LockedException) {
			return new JSONResponse(
				data: ['success' => false, 'message' => 'An example data load is already running.'],
				statusCode: Http::STATUS_CONFLICT,
			);
		}

		try {
			$report = $this->loader->load(set: $set);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Setup load-example-set failed: '.$e->getMessage(),
				['app' => AppIdentity::APP_ID, 'exception' => $e]
			);

			return new JSONResponse(
				data: ['success' => false, 'message' => 'Could not load the example set: '.$e->getMessage()],
				statusCode: Http::STATUS_INTERNAL_SERVER_ERROR,
			);
		} finally {
			$this->lockingProvider?->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::SET_KEY, $set);
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::DECIDED_KEY, 'installed');

		// Generated passwords are shown once, here, and never stored.
		return new JSONResponse(
			data: [
				'success'   => true,
				'message'   => $report['message'],
				'passwords' => $report['passwords'],
			]
		);
	}//end install()
}//end class
