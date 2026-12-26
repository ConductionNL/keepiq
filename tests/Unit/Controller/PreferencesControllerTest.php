<?php

/**
 * Unit tests for PreferencesController behaviour with a logged-in user.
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

use OCA\Keepiq\Controller\PreferencesController;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * The per-user preference endpoint: key normalisation, storage key, size limit and per-user scope.
 *
 * @covers \OCA\Keepiq\Controller\PreferencesController
 */
final class PreferencesControllerTest extends TestCase {
	/** @var array<string, array<string, string>> user => stored key => value */
	private array $store = [];

	/**
	 * An in-memory IConfig user store keyed by user and `app/key`.
	 *
	 * @return IConfig
	 */
	private function config(): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			fn (string $user, string $app, string $key, string $default = ''): string => $this->store[$user][$app.'/'.$key] ?? $default
		);
		$config->method('setUserValue')->willReturnCallback(
			function (string $user, string $app, string $key, string $value): void {
				$this->store[$user][$app.'/'.$key] = $value;
			}
		);
		$config->method('deleteUserValue')->willReturnCallback(
			function (string $user, string $app, string $key): void {
				unset($this->store[$user][$app.'/'.$key]);
			}
		);

		return $config;
	}//end config()

	/**
	 * A controller whose session user is the given uid.
	 *
	 * @param string $uid The logged-in user.
	 *
	 * @return PreferencesController
	 */
	private function controllerFor(string $uid): PreferencesController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new PreferencesController(request: $this->createMock(IRequest::class), config: $this->config(), userSession: $session);
	}//end controllerFor()

	/**
	 * @spec openspec/specs/app-shell/spec.md#scenario-the-walkthrough-preference-round-trips
	 *
	 * @return void
	 */
	public function testThePreferenceRoundTripsUnderTheNormalisedStorageKey(): void {
		$controller = $this->controllerFor(uid: 'alice');

		$put = $controller->setPreference(key: 'walkthrough_completed_version', value: '0.3.7');
		$get = $controller->getPreference(key: 'walkthrough_completed_version');

		$this->assertSame(expected: ['value' => '0.3.7'], actual: $put->getData());
		$this->assertSame(expected: ['value' => '0.3.7'], actual: $get->getData());
		$this->assertSame(expected: ['keepiq/pref_walkthroughcompletedversion' => '0.3.7'], actual: $this->store['alice']);
	}//end testThePreferenceRoundTripsUnderTheNormalisedStorageKey()

	/**
	 * @spec openspec/specs/app-shell/spec.md#scenario-preferences-are-per-user
	 *
	 * @return void
	 */
	public function testAnotherUserReadsNullForAPreferenceTheFirstUserStored(): void {
		$this->controllerFor(uid: 'alice')->setPreference(key: 'walkthrough_completed_version', value: '0.3.7');

		$response = $this->controllerFor(uid: 'bob')->getPreference(key: 'walkthrough_completed_version');

		$this->assertSame(expected: Http::STATUS_OK, actual: $response->getStatus());
		$this->assertSame(expected: ['value' => null], actual: $response->getData());
	}//end testAnotherUserReadsNullForAPreferenceTheFirstUserStored()

	/**
	 * @spec openspec/specs/app-shell/spec.md#scenario-an-invalid-key-is-refused
	 *
	 * @return void
	 */
	public function testAKeyWithNoAllowedCharacterIsRefusedAndNothingIsReadOrWritten(): void {
		$config = $this->createMock(IConfig::class);
		$config->expects($this->never())->method($this->anything());
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$controller = new PreferencesController(request: $this->createMock(IRequest::class), config: $config, userSession: $session);

		$get = $controller->getPreference(key: ' !');
		$put = $controller->setPreference(key: ' !', value: 'x');

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $get->getStatus());
		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $put->getStatus());
	}//end testAKeyWithNoAllowedCharacterIsRefusedAndNothingIsReadOrWritten()

	/**
	 * @return void
	 */
	public function testAnEmptyValueDeletesThePreferenceAndAnswersNull(): void {
		$controller = $this->controllerFor(uid: 'alice');
		$controller->setPreference(key: 'theme', value: 'dark');

		$response = $controller->setPreference(key: 'theme', value: '');

		$this->assertSame(expected: ['value' => null], actual: $response->getData());
		$this->assertSame(expected: [], actual: $this->store['alice']);
		$this->assertSame(expected: ['value' => null], actual: $controller->getPreference(key: 'theme')->getData());
	}//end testAnEmptyValueDeletesThePreferenceAndAnswersNull()

	/**
	 * @return void
	 */
	public function testAValueOverFourKilobytesIsRefusedAndNothingIsStored(): void {
		$controller = $this->controllerFor(uid: 'alice');

		$tooLarge = $controller->setPreference(key: 'theme', value: str_repeat('a', PreferencesController::MAX_VALUE_BYTES + 1));
		$atLimit  = $controller->setPreference(key: 'other', value: str_repeat('a', PreferencesController::MAX_VALUE_BYTES));

		$this->assertSame(expected: Http::STATUS_BAD_REQUEST, actual: $tooLarge->getStatus());
		$this->assertSame(expected: Http::STATUS_OK, actual: $atLimit->getStatus());
		$this->assertSame(expected: ['keepiq/pref_other'], actual: array_keys($this->store['alice']));
	}//end testAValueOverFourKilobytesIsRefusedAndNothingIsStored()
}//end class
