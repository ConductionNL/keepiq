<?php

/**
 * Keepiq Lease Policy Service
 *
 * Lease POLICY resolution and administration, split out of LeaseService
 * (machine-secret-leases §2). Knows the instance defaults held in the app
 * config, the per-application override row, and the precedence between
 * them. It never touches a lease row — the lifetime governance of an
 * individual lease lives in LeaseService.
 *
 * @category Service
 * @package  OCA\Keepiq\Service
 *
 * @author    Conduction Development Team <dev@conductio.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Keepiq\Service;

use InvalidArgumentException;
use OCA\Keepiq\Db\ApplicationLeasePolicyMapper;
use OCA\Keepiq\Kernel\AppIdentity;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;

/**
 * Resolves and stores the effective machine-lease policy of an application.
 */
class LeasePolicyService {
	/**
	 * Constructor for LeasePolicyService.
	 *
	 * @param ApplicationLeasePolicyMapper $policyMapper The per-app policy mapper
	 * @param IAppConfig $appConfig The app config (instance defaults)
	 *
	 * @return void
	 *
	 * @spec exclude Constructor wiring only.
	 */
	public function __construct(
		private ApplicationLeasePolicyMapper $policyMapper,
		private IAppConfig $appConfig,
	) {
	}//end __construct()

	/**
	 * The effective lease policy of an application: per-app override
	 * fields fall through to the instance defaults.
	 *
	 * @param string $applicationId The application id
	 *
	 * @return array{defaultTtl:int, maxTtl:int, renewable:bool, blockOnRevoke:bool}
	 *
	 * @spec openspec/changes/machine-secret-leases/specs/machine-secret-leases/spec.md
	 */
	public function effectivePolicy(string $applicationId): array {
		$appId = AppIdentity::APP_ID;
		$defaultTtl = $this->appConfig->getValueInt($appId, 'lease_default_ttl_seconds', 900);
		$maxTtl = $this->appConfig->getValueInt($appId, 'lease_max_ttl_seconds', 86400);
		$renewable = $this->appConfig->getValueBool($appId, 'lease_renewable', true);

		try {
			$override = $this->policyMapper->findByApplication(applicationId: $applicationId);
			if ($override->getDefaultTtlSeconds() !== null) {
				$defaultTtl = $override->getDefaultTtlSeconds();
			}

			if ($override->getMaxTtlSeconds() !== null) {
				$maxTtl = $override->getMaxTtlSeconds();
			}

			if ($override->getRenewable() !== null) {
				$renewable = $override->getRenewable();
			}
		} catch (DoesNotExistException) {
			// No override — instance defaults apply.
		}

		$maxTtl = max(60, $maxTtl);

		// The maximum bounds every grant, the default one included: a stricter
		// per-application maximum must not be outlived by the inherited default.
		return [
			'defaultTtl' => min(max(60, $defaultTtl), $maxTtl),
			'maxTtl' => $maxTtl,
			'renewable' => $renewable,
			'blockOnRevoke' => $this->appConfig->getValueBool($appId, 'lease_revocation_blocks_refetch', false),
		];
	}//end effectivePolicy()

	/**
	 * The instance-wide lease policy, before any per-application override.
	 *
	 * @return array{defaultTtl:int, maxTtl:int, renewable:bool}
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-admin-lease-ttl-policy
	 */
	public function instancePolicy(): array {
		$appId = AppIdentity::APP_ID;

		return [
			'defaultTtl' => max(60, $this->appConfig->getValueInt($appId, 'lease_default_ttl_seconds', 900)),
			'maxTtl' => max(60, $this->appConfig->getValueInt($appId, 'lease_max_ttl_seconds', 86400)),
			'renewable' => $this->appConfig->getValueBool($appId, 'lease_renewable', true),
		];
	}//end instancePolicy()

	/**
	 * The stored per-application override, field by field. A null field
	 * inherits the instance value; no override row reads as all null.
	 *
	 * @param string $applicationId The application id
	 *
	 * @return array{defaultTtl:int|null, maxTtl:int|null, renewable:bool|null}
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-admin-lease-ttl-policy
	 */
	public function overrideFor(string $applicationId): array {
		try {
			$override = $this->policyMapper->findByApplication(applicationId: $applicationId);
		} catch (DoesNotExistException) {
			return ['defaultTtl' => null, 'maxTtl' => null, 'renewable' => null];
		}

		return [
			'defaultTtl' => $override->getDefaultTtlSeconds(),
			'maxTtl' => $override->getMaxTtlSeconds(),
			'renewable' => $override->getRenewable(),
		];
	}//end overrideFor()

	/**
	 * Store a per-application policy override (admin surface).
	 *
	 * @param string $applicationId The application id
	 * @param int|null $defaultTtl Default TTL seconds (null = inherit)
	 * @param int|null $maxTtl Max TTL seconds (null = inherit)
	 * @param bool|null $renewable Renewability (null = inherit)
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException On TTLs under 60 seconds, or a default above the maximum
	 *
	 * @spec openspec/changes/machine-secret-leases/specs/machine-secret-leases/spec.md
	 */
	public function setPolicyOverride(string $applicationId, ?int $defaultTtl, ?int $maxTtl, ?bool $renewable): void {
		$this->assertValidTtls(defaultTtl: $defaultTtl, maxTtl: $maxTtl);

		$this->policyMapper->upsert(
			applicationId: $applicationId,
			defaultTtlSeconds: $defaultTtl,
			maxTtlSeconds: $maxTtl,
			renewable: $renewable,
		);
	}//end setPolicyOverride()

	/**
	 * Refuse TTLs under 60 seconds and a default above the maximum.
	 *
	 * @param int|null $defaultTtl Default TTL seconds
	 * @param int|null $maxTtl Max TTL seconds
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException On an invalid TTL pair
	 */
	private function assertValidTtls(?int $defaultTtl, ?int $maxTtl): void {
		if ($this->belowMinimum(ttl: $defaultTtl) === true || $this->belowMinimum(ttl: $maxTtl) === true) {
			throw new InvalidArgumentException('Lease TTLs must be at least 60 seconds');
		}

		if ($defaultTtl !== null && $maxTtl !== null && $defaultTtl > $maxTtl) {
			throw new InvalidArgumentException('The default lease TTL cannot exceed the maximum TTL');
		}
	}//end assertValidTtls()

	/**
	 * Whether a TTL is set and under the 60 second minimum.
	 *
	 * @param int|null $ttl The TTL seconds
	 *
	 * @return bool
	 */
	private function belowMinimum(?int $ttl): bool {
		return $ttl !== null && $ttl < 60;
	}//end belowMinimum()
}//end class
