<?php

/**
 * Keepiq extension settings
 *
 * The administrator settings of the browser extension: the idle lock maximum and the passkey origins.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/browser-extension-autofill/spec.md#requirement-user-chosen-idle-lock-period-with-an-administrator-maximum
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use InvalidArgumentException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * Reads and validates the extension settings.
 *
 * @spec openspec/specs/browser-extension-autofill/spec.md#requirement-user-chosen-idle-lock-period-with-an-administrator-maximum
 */
class ExtensionSettings {

	/**
	 * The idle lock delays the browser extension offers, in minutes
	 * (browser-extension-autofill, user-chosen idle lock period). The
	 * administrator maximum is one of these.
	 *
	 * @var int[]
	 */
	public const IDLE_CHOICES = [1, 5, 15, 30, 60, 240];

	/**
	 * The extension idle maximum when the administrator set none.
	 *
	 * @var int
	 */
	public const MAX_IDLE_DEFAULT = 240;

	/**
	 * Constructor.
	 *
	 * @param IAppConfig              $appConfig The app config
	 * @param TrustedExtensionOrigins $origins   The trusted extension origins
	 */
	public function __construct(
		private IAppConfig $appConfig,
		private TrustedExtensionOrigins $origins,
	) {
	}//end __construct()

	/**
	 * The administrator maximum for the extension idle lock delay, in
	 * minutes. A stored value outside the offered delays falls back to the
	 * default, so a hand-edited config never switches the idle lock off.
	 *
	 * @return int
	 *
	 * @spec openspec/specs/browser-extension-autofill/spec.md#requirement-user-chosen-idle-lock-period-with-an-administrator-maximum
	 */
	public function maxIdleMinutes(): int {
		$minutes = $this->appConfig->getValueInt(
			AppIdentity::APP_ID,
			'extension_max_idle_minutes',
			self::MAX_IDLE_DEFAULT
		);
		if (in_array($minutes, self::IDLE_CHOICES, true) === false) {
			return self::MAX_IDLE_DEFAULT;
		}

		return $minutes;
	}//end maxIdleMinutes()

	/**
	 * Persist the extension idle maximum: one of the offered delays.
	 *
	 * @param array<string,mixed> $data The input data
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the value is not an offered delay.
	 *
	 * @spec openspec/specs/browser-extension-autofill/spec.md#requirement-user-chosen-idle-lock-period-with-an-administrator-maximum
	 */
	public function update(array $data): void {
		$this->updatePasskeys(data: $data);
		if (isset($data['extension_max_idle_minutes']) === false) {
			return;
		}

		$minutes = (int)$data['extension_max_idle_minutes'];
		if (in_array($minutes, self::IDLE_CHOICES, true) === false) {
			throw new InvalidArgumentException('extension_max_idle_minutes must be one of 1, 5, 15, 30, 60 or 240');
		}

		$this->appConfig->setValueInt(AppIdentity::APP_ID, 'extension_max_idle_minutes', $minutes);
	}//end update()

	/**
	 * Persist the extension passkey switch and the admin-added origins. Each
	 * origin must be one exact extension origin; an invalid entry refuses
	 * the whole list, naming the entry.
	 *
	 * @param array<string,mixed> $data The input data
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException On an invalid switch or origin entry.
	 *
	 * @spec openspec/changes/extension-passkey-enrolment/specs/extension-passkey-trust/spec.md#requirement-extension-ceremonies-pass-only-for-trusted-extension-origins
	 */
	private function updatePasskeys(array $data): void {
		if (array_key_exists('extension_passkey_origins', $data) === true) {
			$this->storeOrigins(entries: $data['extension_passkey_origins']);
		}

		if (array_key_exists('extension_passkeys_enabled', $data) === true) {
			$this->storePasskeysEnabled(enabled: $data['extension_passkeys_enabled']);
		}
	}//end updatePasskeys()

	/**
	 * Validate and persist the trusted extension origins.
	 *
	 * @param mixed $entries The submitted origin entries
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException On an invalid origin entry.
	 */
	private function storeOrigins(mixed $entries): void {
		$origins = $this->origins->validate(entries: $entries);
		$this->appConfig->setValueString(
			AppIdentity::APP_ID,
			TrustedExtensionOrigins::ORIGINS_KEY,
			(string)json_encode($origins)
		);
	}//end storeOrigins()

	/**
	 * Persist the extension passkeys switch.
	 *
	 * @param mixed $enabled The submitted switch
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the switch is not a boolean.
	 */
	private function storePasskeysEnabled(mixed $enabled): void {
		if (is_bool($enabled) === false) {
			throw new InvalidArgumentException('extension_passkeys_enabled must be true or false');
		}

		$this->appConfig->setValueBool(AppIdentity::APP_ID, TrustedExtensionOrigins::ENABLED_KEY, $enabled);
	}//end storePasskeysEnabled()
}//end class
