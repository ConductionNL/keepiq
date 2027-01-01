<?php

/**
 * Keepiq machine lease settings
 *
 * The administrator policy for machine secret leases: the default and maximum
 * lifetime, whether a lease can be renewed, and whether revoking a lease
 * blocks a refetch.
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
 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-admin-lease-ttl-policy
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use InvalidArgumentException;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\IAppConfig;

/**
 * Reads and persists the machine lease settings (machine-secret-leases §2.4).
 *
 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-admin-lease-ttl-policy
 */
class MachineLeaseSettings {

	/**
	 * Constructor.
	 *
	 * @param IAppConfig $appConfig The app config
	 */
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * The machine lease settings.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-admin-lease-ttl-policy
	 */
	public function read(): array {
		$appId = AppIdentity::APP_ID;
		return [
			'lease_default_ttl_seconds' => $this->appConfig->getValueInt($appId, 'lease_default_ttl_seconds', 900),
			'lease_max_ttl_seconds' => $this->appConfig->getValueInt($appId, 'lease_max_ttl_seconds', 86400),
			'lease_renewable' => $this->appConfig->getValueBool($appId, 'lease_renewable', true),
			'lease_revocation_blocks_refetch' => $this->appConfig->getValueBool($appId, 'lease_revocation_blocks_refetch', false),
		];
	}//end read()

	/**
	 * Persist the lease settings present in the input: a 60-second floor on
	 * each TTL keeps a lease meaningful, and the two flags are stored as booleans.
	 *
	 * @param array<string,mixed> $data The admin-settings input
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When a TTL is below 60 seconds.
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-admin-lease-ttl-policy
	 */
	public function update(array $data): void {
		foreach (['lease_default_ttl_seconds', 'lease_max_ttl_seconds'] as $leaseKey) {
			if (isset($data[$leaseKey]) === true) {
				$this->appConfig->setValueInt(AppIdentity::APP_ID, $leaseKey, $this->ttl(leaseKey: $leaseKey, value: $data[$leaseKey]));
			}
		}

		foreach (['lease_renewable', 'lease_revocation_blocks_refetch'] as $flagKey) {
			if (isset($data[$flagKey]) === true) {
				$this->appConfig->setValueBool(AppIdentity::APP_ID, $flagKey, (bool)$data[$flagKey]);
			}
		}
	}//end update()

	/**
	 * A lease TTL from the input, refused below the 60-second floor.
	 *
	 * @param string $leaseKey The setting the TTL is for
	 * @param mixed  $value    The input value
	 *
	 * @return int
	 *
	 * @throws InvalidArgumentException When the TTL is below 60 seconds.
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-admin-lease-ttl-policy
	 */
	private function ttl(string $leaseKey, mixed $value): int {
		$ttl = (int)$value;
		if ($ttl < 60) {
			throw new InvalidArgumentException($leaseKey . ' must be at least 60 seconds');
		}

		return $ttl;
	}//end ttl()
}//end class
