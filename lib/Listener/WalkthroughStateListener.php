<?php

/**
 * Keepiq Walkthrough State Listener.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Hands the keepiq SPA page the two walkthrough preferences the shell
 * reads on every page, so that page's boot burst loses two requests.
 *
 * @category Listener
 * @package  OCA\Keepiq\Listener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/getting-started-walkthrough/spec.md
 */

declare(strict_types=1);

namespace OCA\Keepiq\Listener;

use OCA\Keepiq\Kernel\AppIdentity;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IConfig;
use OCP\IUserSession;

/**
 * Provides `walkthrough_preferences` when the keepiq SPA page renders for a signed-in user.
 *
 * The CnAppRoot of nextcloud-vue reads `walkthrough_preferences` (`{seen,
 * progress}`, each the stored value or null) before it asks `GET
 * /api/preferences/{key}` for them; carried here, those two requests leave
 * every page's boot burst (filinq#2644, learniq#3047). That endpoint,
 * PreferencesController, keeps a preference as the user value `pref_` plus
 * the key in lower case with only a-z, 0-9 and `-` kept, and this listener
 * reads that same value. Not in DashboardController: that class sits on the
 * coupling ceiling.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/specs/getting-started-walkthrough/spec.md
 */
class WalkthroughStateListener implements IEventListener {

	/**
	 * The walkthrough's `completionConfigKey` in `src/manifest.json`; its progress is this key plus `-progress`.
	 *
	 * @var string
	 */
	public const WALKTHROUGH_KEY = 'walkthrough_completed_version';

	/**
	 * Constructor.
	 *
	 * @param IInitialState $initialState The initial state of the page.
	 * @param IConfig       $config       Holds the per-user preferences.
	 * @param IUserSession  $userSession  Names the caller.
	 */
	public function __construct(
		private readonly IInitialState $initialState,
		private readonly IConfig $config,
		private readonly IUserSession $userSession,
	) {
	}//end __construct()

	/**
	 * Provide the preferences, lazily, on the keepiq SPA page of a signed-in user only.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/getting-started-walkthrough/spec.md
	 */
	public function handle(Event $event): void {
		if ((new KeepiqPage())->isRendered(event: $event) === false) {
			return;
		}

		$this->initialState->provideLazyInitialState('walkthrough_preferences', fn (): array => $this->preferences());
		$this->initialState->provideLazyInitialState('user_preferences', fn (): ?array => $this->userPreferences());
	}//end handle()

	/**
	 * Every preference the signed-in user stored, in the shape nextcloud-vue reads from the page, or null.
	 *
	 * `{values: {<stored key>: <value>}}`, each key as `GET /api/preferences/{key}`
	 * stores it (`pref_` stripped); a key never set is absent, which reads as
	 * `{value: null}`. `values` is always a JSON object, an empty one too, since
	 * the library answers only from a carried object (saved views, list columns).
	 *
	 * @return array{values: object}|null The carried preferences, or null with no user.
	 *
	 * @spec openspec/specs/getting-started-walkthrough/spec.md
	 */
	public function userPreferences(): ?array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		return ['values' => (object) $this->storedPreferences(userId: $user->getUID())];
	}//end userPreferences()

	/**
	 * The stored `pref_` values of one user, keyed by the preference key.
	 *
	 * @param string $userId The user whose preferences are read.
	 *
	 * @return array<string, string> The non-empty values by preference key.
	 *
	 * @spec openspec/specs/getting-started-walkthrough/spec.md
	 */
	private function storedPreferences(string $userId): array {
		$values = [];
		foreach ($this->config->getUserKeys(userId: $userId, appName: AppIdentity::APP_ID) as $stored) {
			$key = $this->preferenceKey(stored: $stored);
			if ($key === '') {
				continue;
			}

			$value = $this->config->getUserValue(userId: $userId, appName: AppIdentity::APP_ID, key: $stored, default: '');
			if ($value !== '') {
				$values[$key] = $value;
			}
		}

		return $values;
	}//end storedPreferences()

	/**
	 * The preference key inside a stored `pref_` key, or an empty string for any other key.
	 *
	 * @param string $stored The stored user key.
	 *
	 * @return string The preference key, or ''.
	 *
	 * @spec openspec/specs/getting-started-walkthrough/spec.md
	 */
	private function preferenceKey(string $stored): string {
		if (str_starts_with($stored, 'pref_') === false) {
			return '';
		}

		return substr($stored, offset: 5);
	}//end preferenceKey()

	/**
	 * The two stored walkthrough preferences, `{seen, progress}`, or an empty list with no user.
	 *
	 * An empty list is not an object, so the shell asks the endpoint as before.
	 *
	 * @return array{seen?: string|null, progress?: string|null} The preferences, or an empty list.
	 *
	 * @spec openspec/specs/getting-started-walkthrough/spec.md
	 */
	public function preferences(): array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return [];
		}

		$read = function (string $key) use ($user): ?string {
			$stored = substr((string) preg_replace(pattern: '/[^a-z0-9-]/', replacement: '', subject: strtolower($key)), offset: 0, length: 59);
			$value  = $this->config->getUserValue(
				userId: $user->getUID(),
				appName: AppIdentity::APP_ID,
				key: 'pref_'.$stored,
				default: ''
			);
			if ($value === '') {
				return null;
			}

			return $value;
		};

		return [
			'seen'     => $read(self::WALKTHROUGH_KEY),
			'progress' => $read(self::WALKTHROUGH_KEY.'-progress'),
		];
	}//end preferences()
}//end class
