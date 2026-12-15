<?php

/**
 * Keepiq LinkShareSenderSettings: the defaults of the share-via-link dialog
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
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * The share-via-link dialog's defaults from app config (keepiq-share-sender
 * design D4): the expiry choice, the passphrase word list and the hours
 * before a reminder. A value that is missing or malformed falls back to the
 * default; no customer or company data lives in code.
 *
 * @spec openspec/changes/archive/2026-12-15-keepiq-share-sender/design.md
 */
class LinkShareSenderSettings {

	/**
	 * The expiry choices, as config value => hours.
	 */
	public const EXPIRY_HOURS = ['24h' => 24, '7d' => 168, '30d' => 720];

	/**
	 * The expiry when config names none or an unknown one.
	 */
	public const DEFAULT_EXPIRY = '7d';

	/**
	 * The hours before a reminder when config names none.
	 */
	public const DEFAULT_REMINDER_HOURS = 48;

	/**
	 * The small built-in word list, used when config holds fewer than
	 * MIN_WORDS usable words.
	 */
	public const BUILT_IN_WORDS = [
		'appel', 'beek', 'berg', 'boom', 'brug', 'duin', 'eik', 'fiets', 'gras', 'haven',
		'hek', 'kade', 'kast', 'klok', 'lamp', 'maan', 'meer', 'molen', 'mos', 'pad',
		'peer', 'plein', 'regen', 'riet', 'roos', 'sloot', 'steen', 'storm', 'tafel', 'toren',
		'tuin', 'vlag', 'vogel', 'wolk', 'zand', 'zee', 'zon', 'zwaan',
	];

	/**
	 * A configured list needs at least this many words to be used.
	 */
	private const MIN_WORDS = 32;

	/**
	 * At most this many words are kept from config.
	 */
	private const MAX_WORDS = 10000;

	/**
	 * A reminder waits at least one hour and at most thirty days.
	 */
	private const MAX_REMINDER_HOURS = 720;

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig The app config.
	 */
	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * The expiry the dialog selects first: `24h`, `7d` or `30d`.
	 *
	 * @return string The choice.
	 *
	 * @spec openspec/changes/archive/2026-12-15-keepiq-share-sender/design.md
	 */
	public function defaultExpiry(): string {
		$value = $this->appConfig->getValueString(AppIdentity::APP_ID, 'share_default_expiry', self::DEFAULT_EXPIRY);
		if (array_key_exists($value, self::EXPIRY_HOURS) === false) {
			return self::DEFAULT_EXPIRY;
		}

		return $value;
	}//end defaultExpiry()

	/**
	 * The hours a reminder waits after a share is sent and not yet confirmed.
	 *
	 * @return int The hours, 1 to 720.
	 *
	 * @spec openspec/changes/archive/2026-12-15-keepiq-share-sender/design.md
	 */
	public function reminderHours(): int {
		$hours = $this->appConfig->getValueInt(AppIdentity::APP_ID, 'share_reminder_hours', self::DEFAULT_REMINDER_HOURS);
		if ($hours < 1 || $hours > self::MAX_REMINDER_HOURS) {
			return self::DEFAULT_REMINDER_HOURS;
		}

		return $hours;
	}//end reminderHours()

	/**
	 * The words a passphrase is made of: lower-case letters only, each once,
	 * from config (one per line or comma separated), else the built-in list.
	 *
	 * @return list<string> The words.
	 *
	 * @spec openspec/changes/archive/2026-12-15-keepiq-share-sender/design.md
	 */
	public function passphraseWords(): array {
		$raw   = $this->appConfig->getValueString(AppIdentity::APP_ID, 'share_passphrase_words', '');
		$words = [];
		$parts = preg_split('/[\s,]+/u', mb_strtolower($raw));
		if ($parts === false) {
			$parts = [];
		}

		foreach ($parts as $word) {
			if (preg_match('/^\p{Ll}{3,12}$/u', $word) === 1) {
				$words[$word] = true;
			}
		}

		if (count($words) < self::MIN_WORDS) {
			return self::BUILT_IN_WORDS;
		}

		return array_slice(array_keys($words), 0, self::MAX_WORDS);
	}//end passphraseWords()

	/**
	 * The defaults as the dialog reads them.
	 *
	 * @return array{defaultExpiry: string, expiryChoices: list<string>, reminderHours: int, passphraseWords: list<string>} The defaults.
	 *
	 * @spec openspec/changes/archive/2026-12-15-keepiq-share-sender/design.md
	 */
	public function forDialog(): array {
		return [
			'defaultExpiry'   => $this->defaultExpiry(),
			'expiryChoices'   => array_keys(self::EXPIRY_HOURS),
			'reminderHours'   => $this->reminderHours(),
			'passphraseWords' => $this->passphraseWords(),
		];
	}//end forDialog()
}//end class
