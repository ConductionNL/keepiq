<?php

/**
 * Keepiq app link settings
 *
 * The Apple Team ID (`ios_team_id`) that lets an iPhone open a Keepiq Send link in
 * the Keepiq app. Empty by default, and an empty Team ID means the server publishes
 * no association file, so iOS keeps opening Send links in the browser.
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
 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use InvalidArgumentException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * Reads and validates the Apple Team ID.
 *
 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
 */
class AppLinkSettings {

	/**
	 * The app config key that holds the Apple Team ID.
	 *
	 * @var string
	 */
	public const TEAM_ID_KEY = 'ios_team_id';

	/**
	 * The bundle identifier of the iOS app.
	 *
	 * @var string
	 */
	public const BUNDLE_ID = 'nl.conduction.keepiq';

	/**
	 * The path the web app's Send links use; the app opens every link below it.
	 *
	 * @var string
	 */
	public const SEND_LINK_PATH = '/apps/keepiq/public/send/*';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig The app config
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * The stored Team ID, or an empty string when none is set.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
	 */
	public function teamId(): string {
		return $this->appConfig->getValueString(AppIdentity::APP_ID, self::TEAM_ID_KEY, '');
	}//end teamId()

	/**
	 * The setting as the admin payload carries it.
	 *
	 * @return array<string,string>
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
	 */
	public function read(): array {
		return [self::TEAM_ID_KEY => $this->teamId()];
	}//end read()

	/**
	 * Store the Team ID when the input names it; an empty value clears it.
	 *
	 * @param array<string,mixed> $data The admin-settings input
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the Team ID is not ten letters and digits.
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
	 */
	public function update(array $data): void {
		if (array_key_exists(self::TEAM_ID_KEY, $data) === true) {
			$this->appConfig->setValueString(AppIdentity::APP_ID, self::TEAM_ID_KEY, self::checked(value: $data[self::TEAM_ID_KEY]));
		}
	}//end update()

	/**
	 * The Team ID to store: trimmed, in capitals, or empty.
	 *
	 * @param mixed $value The input value
	 *
	 * @return string
	 *
	 * @throws InvalidArgumentException When the value is not text or not ten letters and digits.
	 *
	 * @spec openspec/specs/admin-settings/spec.md#requirement-the-apple-team-id-lets-an-iphone-open-send-links-in-the-app
	 */
	private static function checked(mixed $value): string {
		if (($value ?? '') !== '' && is_string($value) === false) {
			throw new InvalidArgumentException(self::TEAM_ID_KEY . ' must be text');
		}

		$teamId = strtoupper(trim((string)($value ?? '')));
		if ($teamId !== '' && preg_match('/^[A-Z0-9]{10}$/', $teamId) !== 1) {
			throw new InvalidArgumentException(self::TEAM_ID_KEY . ' must be the 10 letters and digits of an Apple Team ID');
		}

		return $teamId;
	}//end checked()
}//end class
