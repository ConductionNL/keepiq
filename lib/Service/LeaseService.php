<?php

/**
 * Keepiq Lease Service
 *
 * Access-grant lifetime governance for the machine secret-store API
 * (machine-secret-leases §2): grant-or-reuse on fetch, policy-capped
 * TTLs, renewal bounded by `granted_at + max`, revocation with a
 * rotation trigger, and hourly expiry. Scope is grant LIFETIME only —
 * no dynamic credential minting; the ciphertext envelope is untouched.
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

use DateInterval;
use DateTime;
use OCA\Keepiq\Db\MachineLease;
use OCA\Keepiq\Db\MachineLeaseMapper;
use OCA\Keepiq\Event\Audit\AuditEventFactory;
use OCA\Keepiq\Event\Audit\AuditEventTypes;
use OCA\Keepiq\Kernel\Contracts\LeaseServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use Ramsey\Uuid\Uuid;

/**
 * Business logic for the machine-lease lifecycle.
 */
class LeaseService implements LeaseServiceInterface {
	/**
	 * Constructor for LeaseService.
	 *
	 * @param MachineLeaseMapper $leaseMapper The lease mapper
	 * @param LeasePolicyService $policyService The lease-policy resolver
	 * @param IEventDispatcher|null $eventDispatcher The audit dispatcher
	 * @param RotationPolicyService|null $rotationService The rotation service (revoke/expire trigger)
	 * @param AuditEventFactory $auditEvents The audit-event factory
	 *
	 * @return void
	 */
	public function __construct(
		private MachineLeaseMapper $leaseMapper,
		private LeasePolicyService $policyService,
		private ?IEventDispatcher $eventDispatcher = null,
		private ?RotationPolicyService $rotationService = null,
		private AuditEventFactory $auditEvents = new AuditEventFactory(),
	) {
	}//end __construct()

	/**
	 * The effective lease policy of an application — resolved by
	 * LeasePolicyService, exposed here because the lease API surface is
	 * the caller of record for policy reads.
	 *
	 * @param string $applicationId The application id
	 *
	 * @return array{defaultTtl:int, maxTtl:int, renewable:bool, blockOnRevoke:bool}
	 *
	 * @spec openspec/changes/machine-secret-leases/specs/machine-secret-leases/spec.md
	 */
	public function effectivePolicy(string $applicationId): array {
		return $this->policyService->effectivePolicy(applicationId: $applicationId);
	}//end effectivePolicy()

	/**
	 * The lease policy of one application as an admin form needs it: what is
	 * in force, the stored override (null fields inherit), and the instance
	 * values those nulls fall back to.
	 *
	 * @param string $applicationId The application id
	 *
	 * @return array{effective: array<string,int|bool>, override: array<string,int|bool|null>, instance: array<string,int|bool>}
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-admin-lease-ttl-policy
	 */
	public function policyView(string $applicationId): array {
		return [
			'effective' => $this->policyService->effectivePolicy(applicationId: $applicationId),
			'override' => $this->policyService->overrideFor(applicationId: $applicationId),
			'instance' => $this->policyService->instancePolicy(),
		];
	}//end policyView()

	/**
	 * Grant a lease on fetch, or reuse the live one WITHOUT extending it
	 * (a repeat poll must not creep the expiry; machine-secret-leases
	 * §2.1).
	 *
	 * @param string $applicationId The calling application
	 * @param string $secretId The fetched secret
	 * @param int|null $requestedTtl Requested TTL in seconds (null = policy default)
	 *
	 * @return MachineLease
	 *
	 * @spec openspec/changes/machine-secret-leases/specs/machine-secret-leases/spec.md
	 */
	public function grantOrReuse(string $applicationId, string $secretId, ?int $requestedTtl = null): MachineLease {
		$now = new DateTime();
		$live = $this->leaseMapper->findLive(applicationId: $applicationId, secretId: $secretId, now: $now);
		if ($live !== null) {
			return $live;
		}

		$policy = $this->effectivePolicy(applicationId: $applicationId);
		$ttl = $policy['defaultTtl'];
		if ($requestedTtl !== null && $requestedTtl > 0) {
			$ttl = min($requestedTtl, $policy['maxTtl']);
		}

		$lease = new MachineLease();
		$lease->setId(Uuid::uuid4()->toString());
		$lease->setApplicationId($applicationId);
		$lease->setSecretId($secretId);
		$lease->setScope('read');
		$lease->setGrantedAt($now);
		$lease->setExpiresAt((clone $now)->add(new DateInterval('PT' . $ttl . 'S')));
		$lease->setStatus('active');
		$lease = $this->leaseMapper->insert($lease);

		$this->dispatchAudit(eventType: AuditEventTypes::LEASE_GRANTED, lease: $lease);

		return $lease;
	}//end grantOrReuse()

	/**
	 * Revoke a lease (admin / owner / holding application) and raise a
	 * rotation flag on the leased secret — a revocation implies the
	 * holder should no longer be trusted with the current value.
	 *
	 * @param MachineLease $lease The lease row (caller pre-authorized)
	 * @param string $actor The revoking actor (user id or 'self')
	 *
	 * @return MachineLease
	 *
	 * @spec openspec/changes/machine-secret-leases/specs/machine-secret-leases/spec.md#requirement-lease-revocation
	 */
	public function revoke(MachineLease $lease, string $actor): MachineLease {
		if ($lease->getStatus() === 'revoked') {
			return $lease;
		}

		$lease->setStatus('revoked');
		$lease->setRevokedAt(new DateTime());
		$lease->setRevokedBy($actor);
		$lease = $this->leaseMapper->update($lease);

		$this->dispatchAudit(eventType: AuditEventTypes::LEASE_REVOKED, lease: $lease);

		// Rotation trigger (idempotent one-open-flag-per-secret).
		$this->rotationService?->flag(secretId: $lease->getSecretId(), reason: 'lease_revoked');

		return $lease;
	}//end revoke()

	/**
	 * Load a lease owned by an application; a foreign lease throws the
	 * SAME exception as a missing one (no existence oracle).
	 *
	 * @param string $leaseId The lease UUID
	 * @param string $applicationId The claiming application
	 *
	 * @return MachineLease
	 *
	 * @throws DoesNotExistException When missing or foreign
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-lease-revocation-by-admin-owner-or-application
	 */
	public function loadOwned(string $leaseId, string $applicationId): MachineLease {
		$lease = $this->leaseMapper->findById($leaseId);
		if ($lease->getApplicationId() !== $applicationId) {
			throw new DoesNotExistException('Lease not found');
		}

		return $lease;
	}//end loadOwned()

	/**
	 * Whether a fetch must be refused because the application's latest
	 * lease on the secret is revoked and block-on-revoke is enabled
	 * (machine-secret-leases §3.2; default off keeps connectors
	 * available via a fresh grant).
	 *
	 * @param string $applicationId The calling application
	 * @param string $secretId The fetched secret
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md#scenario-block-on-revoke-refuses-re-fetch-when-enabled
	 */
	public function fetchBlocked(string $applicationId, string $secretId): bool {
		$policy = $this->effectivePolicy(applicationId: $applicationId);
		if ($policy['blockOnRevoke'] === false) {
			return false;
		}

		$latest = $this->leaseMapper->findLatest(applicationId: $applicationId, secretId: $secretId);

		return $latest !== null && $latest->getStatus() === 'revoked';
	}//end fetchBlocked()

	/**
	 * Transition past-expiry active leases to `expired` (hourly job) and
	 * raise a rotation flag per affected secret.
	 *
	 * @return int Leases expired
	 *
	 * @spec openspec/changes/machine-secret-leases/specs/machine-secret-leases/spec.md#requirement-lease-expiry
	 */
	public function expireDue(): int {
		$count = 0;
		foreach ($this->leaseMapper->findExpiredActive(now: new DateTime()) as $lease) {
			$lease->setStatus('expired');
			$this->leaseMapper->update($lease);

			$this->dispatchAudit(eventType: AuditEventTypes::LEASE_EXPIRED, lease: $lease);
			$this->rotationService?->flag(secretId: $lease->getSecretId(), reason: 'lease_expired');
			++$count;
		}

		return $count;
	}//end expireDue()

	/**
	 * All leases of an application, newest first.
	 *
	 * @param string $applicationId The application id
	 *
	 * @return MachineLease[]
	 *
	 * @spec openspec/specs/machine-secret-leases/spec.md#requirement-lease-revocation-by-admin-owner-or-application
	 */
	public function listForApplication(string $applicationId): array {
		return $this->leaseMapper->findByApplication(applicationId: $applicationId);
	}//end listForApplication()

	/**
	 * Store a per-application policy override (admin surface) — validated
	 * and persisted by LeasePolicyService.
	 *
	 * @param string $applicationId The application id
	 * @param int|null $defaultTtl Default TTL seconds (null = inherit)
	 * @param int|null $maxTtl Max TTL seconds (null = inherit)
	 * @param bool|null $renewable Renewability (null = inherit)
	 *
	 * @return void
	 *
	 * @spec openspec/changes/machine-secret-leases/specs/machine-secret-leases/spec.md
	 */
	public function setPolicyOverride(string $applicationId, ?int $defaultTtl, ?int $maxTtl, ?bool $renewable): void {
		$this->policyService->setPolicyOverride(
			applicationId: $applicationId,
			defaultTtl: $defaultTtl,
			maxTtl: $maxTtl,
			renewable: $renewable,
		);
	}//end setPolicyOverride()

	/**
	 * Dispatch a lease audit event (identifiers + lifetimes only; the
	 * whitelist strips anything else).
	 *
	 * A grant is attributed to the holding application and carries its TTL, a
	 * revocation to the revoking actor, an expiry to 'system'; all three are
	 * read from the lease row itself.
	 *
	 * @param string $eventType The lease event type
	 * @param MachineLease $lease The lease row
	 *
	 * @return void
	 */
	private function dispatchAudit(string $eventType, MachineLease $lease): void {
		$this->eventDispatcher?->dispatchTyped(
			$this->auditEvents->forApplication(
				actorId: $this->auditActor(eventType: $eventType, lease: $lease),
				eventType: $eventType,
				objectType: 'lease',
				objectId: $lease->getId(),
				objectName: '',
				metadata: $this->auditMetadata(eventType: $eventType, lease: $lease),
			)
		);
	}//end dispatchAudit()

	/**
	 * The whitelisted metadata of a lease event; a grant also carries its TTL.
	 *
	 * @param string $eventType The lease event type
	 * @param MachineLease $lease The lease row
	 *
	 * @return array<string,mixed>
	 */
	private function auditMetadata(string $eventType, MachineLease $lease): array {
		$metadata = [
			'leaseId' => $lease->getId(),
			'secretId' => $lease->getSecretId(),
			'expiresAt' => $lease->getExpiresAt()?->format('c'),
		];
		if ($eventType === AuditEventTypes::LEASE_GRANTED) {
			$metadata['ttl'] = (int)$lease->getExpiresAt()?->getTimestamp() - (int)$lease->getGrantedAt()?->getTimestamp();
		}

		return $metadata;
	}//end auditMetadata()

	/**
	 * Who a lease event is attributed to: the holding application for a grant,
	 * the revoking actor for a revocation, 'system' for an expiry.
	 *
	 * @param string $eventType The lease event type
	 * @param MachineLease $lease The lease row
	 *
	 * @return string
	 */
	private function auditActor(string $eventType, MachineLease $lease): string {
		return match ($eventType) {
			AuditEventTypes::LEASE_GRANTED => (string)$lease->getApplicationId(),
			AuditEventTypes::LEASE_REVOKED => (string)$lease->getRevokedBy(),
			default => 'system',
		};
	}//end auditActor()
}//end class
