<?php

/**
 * Keepiq Passwork Sync Settings
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Passwork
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

namespace OCA\Keepiq\Service\Passwork;

use DateTimeInterface;
use OCA\Keepiq\Db\PassworkVaultMapMapper;
use OCA\Keepiq\Exception\PassworkSyncException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IUserManager;

/**
 * The Passwork sync's admin settings (passwork-sync 3.4): which users are
 * sync owners, and the one-way stop at cutover. Stopping keeps every synced
 * secret and the mapping as a record of origin; it only disables the vault
 * maps, and the proxy (3.3) answers 409 `stopped` from then on.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
 */
class PassworkSyncSettings {
	public const KEY_OWNERS     = 'passwork_sync_owners';
	public const KEY_STOPPED_AT = 'passwork_sync_stopped_at';
	public const KEY_STOPPED_BY = 'passwork_sync_stopped_by';

	/**
	 * Constructor.
	 *
	 * @param IAppConfig             $appConfig The app config
	 * @param IUserManager           $users     The user manager
	 * @param PassworkVaultMapMapper $vaultMaps The vault maps
	 * @param ITimeFactory           $time      The clock
	 */
	public function __construct(
		private IAppConfig $appConfig,
		private IUserManager $users,
		private PassworkVaultMapMapper $vaultMaps,
		private ITimeFactory $time,
	) {
	}//end __construct()

	/**
	 * The sync owners' user ids.
	 *
	 * @return string[]
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	public function syncOwners(): array {
		$decoded = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::KEY_OWNERS, '[]'), true);
		if (is_array($decoded) === false) {
			return [];
		}

		return array_values(array_filter($decoded, static fn (mixed $uid): bool => is_string($uid) === true && $uid !== ''));
	}//end syncOwners()

	/**
	 * Whether a user is a sync owner. An empty list means nobody.
	 *
	 * @param string $uid The user id
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	public function isSyncOwner(string $uid): bool {
		return $uid !== '' && in_array($uid, $this->syncOwners(), true) === true;
	}//end isSyncOwner()

	/**
	 * Whether an administrator stopped the sync.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	public function isStopped(): bool {
		return $this->appConfig->getValueString(AppIdentity::APP_ID, self::KEY_STOPPED_AT, '') !== '';
	}//end isStopped()

	/**
	 * Replace the sync owners. Every entry must be an existing user; a refused
	 * list writes nothing. Refused once the sync is stopped.
	 *
	 * @param array<mixed> $owners The user ids
	 *
	 * @return void
	 *
	 * @throws PassworkSyncException 400 for an unknown user or a non-string, 409 when stopped
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-only-sync-owners-reach-passwork-and-only-on-read-paths-req-pws-002
	 */
	public function updateOwners(array $owners): void {
		if ($this->isStopped() === true) {
			throw new PassworkSyncException(message: 'The Passwork sync is stopped', status: 409, check: 'stopped');
		}

		$clean = [];
		foreach ($owners as $owner) {
			$clean[] = $this->existingUserId(owner: $owner);
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::KEY_OWNERS, (string) json_encode(array_values(array_unique($clean))));
	}//end updateOwners()

	/**
	 * The trimmed user id of a sync owner, which must be a string naming an existing user.
	 *
	 * @param mixed $owner The requested owner
	 *
	 * @return string
	 *
	 * @throws PassworkSyncException 400 for a non-string, a blank id or an unknown user
	 */
	private function existingUserId(mixed $owner): string {
		if (is_string($owner) === false || trim($owner) === '') {
			throw new PassworkSyncException(message: 'A sync owner is a user id', check: 'owners');
		}

		if ($this->users->userExists(trim($owner)) === false) {
			throw new PassworkSyncException(message: 'Unknown user: '.trim($owner), check: 'owners');
		}

		return trim($owner);
	}//end existingUserId()

	/**
	 * Stop the sync at cutover: record who and when, and disable every vault
	 * map. Synced secrets and the mapping stay. A second stop keeps the first
	 * record.
	 *
	 * @param string $uid The administrator
	 *
	 * @return void
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	public function stop(string $uid): void {
		if ($this->isStopped() === false) {
			$this->appConfig->setValueString(AppIdentity::APP_ID, self::KEY_STOPPED_BY, $uid);
			$this->appConfig->setValueString(
				AppIdentity::APP_ID,
				self::KEY_STOPPED_AT,
				$this->time->getDateTime()->format(DateTimeInterface::ATOM)
			);
		}

		$this->vaultMaps->disableAll();
	}//end stop()

	/**
	 * The settings as the admin section shows them.
	 *
	 * @return array{owners: string[], stopped: bool, stoppedAt: string|null, stoppedBy: string|null}
	 *
	 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
	 */
	public function state(): array {
		$state = [
			'owners' => $this->syncOwners(),
			'stopped' => false,
			'stoppedAt' => null,
			'stoppedBy' => null,
		];
		if ($this->isStopped() === true) {
			$state['stopped']   = true;
			$state['stoppedAt'] = $this->appConfig->getValueString(AppIdentity::APP_ID, self::KEY_STOPPED_AT, '');
			$state['stoppedBy'] = $this->appConfig->getValueString(AppIdentity::APP_ID, self::KEY_STOPPED_BY, '');
		}

		return $state;
	}//end state()
}//end class
