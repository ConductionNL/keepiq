<?php

/**
 * Keepiq DepositFolders
 *
 * @category Service
 * @package  OCA\Keepiq\Service\Handover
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

namespace OCA\Keepiq\Service\Handover;

use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * The customer-service team folder per client organisation that environment
 * logins are deposited in ("Klanten / <client>"). Never a personal vault and
 * never the platform break-glass folder.
 *
 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
 */
class DepositFolders {
	public const KEY = 'handover_deposit_folders';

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
	 * The folder of a client, or null when none is set.
	 *
	 * @param string $clientOrganisationId The client uuid
	 *
	 * @return string|null The folder id
	 *
	 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
	 */
	public function folder(string $clientOrganisationId): ?string {
		$folder = ($this->all()[$clientOrganisationId] ?? null);
		if (is_string($folder) === false || $folder === '') {
			return null;
		}

		return $folder;
	}//end folder()

	/**
	 * Set or clear the folder of a client.
	 *
	 * @param string      $clientOrganisationId The client uuid
	 * @param string|null $folderId             The folder id, or null to clear
	 *
	 * @return void
	 *
	 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
	 */
	public function set(string $clientOrganisationId, ?string $folderId): void {
		$folders = $this->all();
		unset($folders[$clientOrganisationId]);
		if ($folderId !== null && trim($folderId) !== '') {
			$folders[$clientOrganisationId] = trim($folderId);
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::KEY, (string)json_encode((object)$folders));
	}//end set()

	/**
	 * Every client's folder, by client organisation id.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/client-admin-handover/specs/environment-login-handover/spec.md#requirement-deposits-land-in-the-clients-customer-service-folder-req-elh-004
	 */
	public function all(): array {
		$decoded = json_decode($this->appConfig->getValueString(AppIdentity::APP_ID, self::KEY, '{}'), true);
		if (is_array($decoded) === false) {
			return [];
		}

		return $decoded;
	}//end all()
}//end class
