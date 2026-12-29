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
 * @spec openspec/changes/clients-mobile-apps/tasks.md#3.6
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use InvalidArgumentException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * Reads and validates the Apple Team ID.
 *
 * @spec openspec/changes/clients-mobile-apps/tasks.md#3.6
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
	 */
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * The stored Team ID, or an empty string when none is set.
	 *
	 * @return string
	 */
	public function teamId(): string {
		return $this->appConfig->getValueString(AppIdentity::APP_ID, self::TEAM_ID_KEY, '');
	}//end teamId()

	/**
	 * The setting as the admin payload carries it.
	 *
	 * @return array<string,string>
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
	 */
	public function update(array $data): void {
		if (array_key_exists(self::TEAM_ID_KEY, $data) === false) {
			return;
		}

		$value = $data[self::TEAM_ID_KEY];
		if ($value === null) {
			$value = '';
		}

		if (is_string($value) === false) {
			throw new InvalidArgumentException(self::TEAM_ID_KEY . ' must be text');
		}

		$teamId = strtoupper(trim($value));
		if ($teamId !== '' && preg_match('/^[A-Z0-9]{10}$/', $teamId) !== 1) {
			throw new InvalidArgumentException(self::TEAM_ID_KEY . ' must be the 10 letters and digits of an Apple Team ID');
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::TEAM_ID_KEY, $teamId);
	}//end update()
}//end class
