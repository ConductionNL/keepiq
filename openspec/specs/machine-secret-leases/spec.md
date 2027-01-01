# Short-lived Credential Leases Specification

**Status**: done

**OpenSpec changes:**
- [machine-secret-leases](../../changes/machine-secret-leases/)

## Purpose

Keepiq is one of the very few secret stores that spans both the human vault and a machine secret-store API (RFC 7523 JWT-bearer, `lib/Service/JwtAuthService.php`; the `doriath://` OpenConnector integration, `docs/integration-openconnector.md`) — a segment growing ~22% CAGR (Mordor NHI report) that machine-only tools (Vault, OpenBao, Infisical) own on one side and consumer vaults own on the other, bridged only by Bitwarden's paid bolt-on. What the machine side lacks is any bounded, revocable, audited **access grant**. This feature layers TTL-bounded, renewable, revocable, audited **leases** onto the existing machine API so Keepiq moves toward the just-in-time posture OWASP Secrets Management recommends. Honest scope: Keepiq stores static, zero-knowledge secrets (ADR-003) and **cannot** mint dynamic credentials like Vault; a lease bounds the **access-grant lifetime** and drives rotation/reminder triggers — it is not credential generation, and it cannot claw back a value the consumer already decrypted. Leases are additive: the `doriath-machine-secret-v1` envelope and the `doriath://` resolution algorithm are unchanged.

## Requirements

### Requirement: Lease granted on machine secret fetch
The system MUST, on an authenticated machine fetch, create or reuse a policy-bounded lease for that `(application, secret)` and return the lease id and expiry as response headers WITHOUT modifying the `doriath-machine-secret-v1` envelope body. A repeat poll MUST reuse a live lease without silently extending it, and a requested TTL over the maximum MUST be capped at the policy maximum.

#### Scenario: Fetch returns a lease in headers
@e2e exclude Server-side response; covered by MachineSecretResponseServiceTest::testFetchServesEnvelopeWithLeaseHeadersAndAudits (lease id and expiry headers, envelope body as the envelope service built it) and MachineSecretResponseServiceTest::testWithoutLeaseServiceThereAreNoLeaseHeaders (phpunit).
- GIVEN an authenticated application fetching a secret by name or id
- WHEN the response is produced
- THEN it MUST carry a lease id and expiry as headers and the envelope body MUST be byte-compatible with `doriath-machine-secret-v1`

#### Scenario: Poll reuses without extending
@e2e exclude Machine API with no UI surface; covered by LeaseServiceTest::testPollReusesLiveLeaseWithoutExtending (phpunit).
- GIVEN a live lease for a secret
- WHEN the application re-fetches that secret
- THEN the existing lease MUST be reused and its expiry MUST NOT be extended

### Requirement: Fetching again is the one renewal path
An application MUST renew access by fetching the secret again; there is no separate renew operation (keepiq#753, decided 2 October 2026). The former `POST /api/v1/app/leases/{id}/renew` route is removed. A fetch while a lease is live reuses that lease without extending it. A fetch after the lease has expired grants a new lease with a fresh TTL and returns the current value, so a long-running consumer also picks up a value that a rotation replaced. A renewal that kept the lease alive without re-reading would leave the consumer holding a value that may already be stale.

The `renewable` policy flag and the lease's `renewed_count` are still stored and advertised, but no operation reads them any more.

#### Scenario: A fetch after expiry grants a fresh lease
@e2e exclude Machine API with a bearer token; covered by PHPUnit LeaseServiceTest::testFetchingAgainAfterExpiryGrantsAFreshLease and the Newman machine API collection.
- GIVEN an application whose lease for a secret has expired
- WHEN the application fetches that secret again
- THEN a new lease MUST be granted with the policy's default TTL
- AND the response MUST carry the current value

#### Scenario: There is no renew route
@e2e exclude Route table; covered by PHPUnit LeaseServiceTest::testThereIsNoRenewOperation.
- WHEN an application calls `POST /api/v1/app/leases/{id}/renew`
- THEN no route MUST answer it

### Requirement: Lease revocation by admin, owner, or application
The system MUST let an administrator or the secret owner revoke an active lease, and an application revoke its own, recording the withdrawal and emitting an audit event plus a rotation trigger. Revocation MUST NOT be represented as recovering an already-served value. When the block-on-revoke policy is enabled, a subsequent fetch of the scoped secret by that application MUST be refused until re-granted; by default (policy off) re-fetch MUST succeed with a new lease.

#### Scenario: Admin revokes an active lease
- GIVEN an active lease
- WHEN an administrator revokes it
- THEN the lease status MUST become `revoked` with the revoker recorded, and a `lease.revoked` audit event and rotation trigger MUST be emitted
- @e2e exclude covered by tests/Unit/Service/LeaseServiceAuditTest.php::testAnAdminRevokeIsAuditedAndRaisesARotationFlag (status revoked, revokedBy admin, lease.revoked audited, rotation flag lease_revoked raised) (phpunit, run green locally; mutation-checked)

#### Scenario: Block-on-revoke refuses re-fetch when enabled
@e2e exclude Machine API with no UI surface; covered by LeaseServiceTest::testFetchBlockedOnlyWhenPolicyOn and LeaseServiceOwnershipTest::testOnlyARevokedLatestLeaseBlocks (phpunit).
- GIVEN block-on-revoke enabled and a revoked lease for a secret
- WHEN the application fetches that secret again
- THEN the fetch MUST be refused until an administrator re-grants access

### Requirement: Admin lease-TTL policy
The system MUST provide an instance-wide default TTL, maximum TTL, and renewable flag, optionally overridden per application, and MUST advertise the effective policy additively in the machine discovery document without an envelope or addressing change.

#### Scenario: Discovery advertises lease policy
@e2e exclude Server-side document; covered by DiscoveryControllerTest::testDocumentAdvertisesTheLeasePolicy (default TTL, maximum TTL and renewable flag, envelope formats unchanged) and DiscoveryControllerTest::testDocumentShape (phpunit).
- WHEN a consumer fetches the discovery document
- THEN it MUST include the lease default TTL, maximum TTL, and renewable flag, and the envelope format and addressing MUST be unchanged from the current API version

#### Scenario: Per-application override wins
@e2e exclude Server-side policy; covered by LeaseServiceTest::testGrantCapsTtlToPolicyMax and LeasePolicyServiceTest::testAnOverrideReplacesWhatItSets (phpunit).
- GIVEN an application with a stricter per-application lease policy
- WHEN it is granted a lease
- THEN the per-application maximum TTL MUST bound the lease

### Requirement: Lease-aware audit trail
The system MUST record `lease.granted`, `lease.renewed`, `lease.revoked`, and `lease.expired` audit events capturing who fetched what, when, and the grant lifetime, using the existing string-typed audit whitelist and carrying no secret value, login, or ciphertext.

#### Scenario: Grant and expiry audited without secret material
- WHEN a lease is granted and later expires
- THEN `lease.granted` and `lease.expired` events MUST be recorded with the lease id, application, secret id, and lifetime, and neither MUST contain a key, login, value, or ciphertext field
- @e2e exclude covered by tests/Unit/Service/LeaseServiceAuditTest.php::testGrantAndExpiryAreAuditedWithoutSecretMaterial (lease.granted and lease.expired carry leaseId, secretId, expiresAt and ttl with the application as actor; no key, login, value or ciphertext) (phpunit, run green locally)

### Requirement: Lease expiry background job
The system MUST run a background job that transitions active leases past their expiry to `expired`, emits `lease.expired`, and fires the rotation/reminder trigger, leaving unexpired leases untouched.

#### Scenario: Expired leases aged out
@e2e exclude Background job with no UI surface; covered by LeaseServiceTest::testExpireDueTransitionsOnlyOverdue (phpunit).
- GIVEN a lease past its expiry and another still within its window
- WHEN the lease-expiry job runs
- THEN the past-expiry lease MUST become `expired` and emit `lease.expired`, and the unexpired lease MUST be left untouched

## User Stories

- As a connector operator, I want each application's access to a credential to be a bounded, renewable grant so access is just-in-time rather than perpetual
- As an admin, I want to revoke an application's active lease and have that drive a rotation of the underlying secret
- As an admin, I want a per-application maximum lease TTL so a misconfigured connector cannot hold a grant indefinitely
- As an auditor, I want a trail of who leased what, when, and for how long, distinct from the raw retrieval event
- As a consumer author, I want to discover the lease policy from the discovery document without any breaking change to the envelope I already parse

## Acceptance Criteria

- [ ] A machine fetch returns a policy-bounded lease id + expiry in headers with an unchanged `doriath-machine-secret-v1` envelope body
- [ ] Requested TTL is capped at the maximum; a repeat poll reuses the lease without extending it
- [ ] Renewal advances expiry up to `granted_at + max TTL`, increments the count, and is refused past max or when non-renewable
- [ ] Cross-application renew/revoke is indistinguishable from a nonexistent lease (404)
- [ ] Admin/owner/self revocation marks the lease revoked, emits `lease.revoked` + rotation trigger; block-on-revoke refuses re-fetch only when enabled
- [ ] Discovery advertises the lease policy additively without an envelope or addressing change
- [ ] `lease.granted|renewed|revoked|expired` events record grant lifetime and carry no secret material
- [ ] The lease-expiry job ages out only past-expiry leases; the shared Newman collection covers grant/renew/revoke/expiry/discovery
- [ ] Scope is access-grant lifetime governance for static secrets — no dynamic credential minting, no K8s operator

## Notes

- Honest boundary vs. Vault/Keeper: static zero-knowledge secrets cannot be dynamically minted per lease; revocation is a governance/rotation signal (optionally blocking future re-fetch), not a clawback of an already-decrypted value.
- Additive design: lease data rides in `Doriath-Lease-*` response headers + a new discovery field, so a lease-unaware consumer keeps working and no `apiVersion` bump is needed.
- Reuses: the RFC 7523 token exchange and `#[PublicPage]`+`AnonRateLimit` pattern from `secret-store-api`; the `TimedJob` pattern from `ApproveElapsedEmergencyRequests`; the string-typed audit whitelist from `secret-audit-trail`.
- Related: `rotation-expiry-policies` consumes the lease-expiry rotation trigger when present; the two are independently deployable.
- Related ADRs: ADR-001 (own tables — imperative, no OpenRegister), ADR-003 (zero-knowledge, ciphertext-only machine endpoints).
