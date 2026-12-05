# ADR-007: Local tables for the vault, an exception to the OpenRegister data rule

**Status**: proposed

**Date**: 2026-12-01

- **References:** hydra ADR-128 (data layer: OpenRegister owns the data and the capabilities), Decision 2. Hydra ADR-132 (local encrypted credential table, in review). Local ADR-001, ADR-004 and ADR-006.
- **Gate:** hydra gate-23, row "`lib/Db/` without an exception ADR".
- **Gate 23 rules:** or-capability:local-tables
- **Sunset:** 2027-12-31

## Context

Hydra ADR-128 says all domain data lives in OpenRegister. An app that keeps its own tables in `lib/Db/` needs an app-local exception ADR. That ADR names the tables, the hard requirement OpenRegister cannot meet, the OpenRegister capabilities the app builds itself, and how drift is bounded. ADR-128 lists keepiq's vault as a recognised exception class: end-to-end encryption, where the server must not read the values.

Keepiq already records this choice in ADR-001 and ADR-004. Those ADRs predate ADR-128 and do not name every table. This ADR does, so gate-23 can match each `lib/Db/` class to a decision.

The hard requirement: keepiq is a secrets vault. Clients encrypt secret values before upload (ADR-002, ADR-003). Only ciphertext and wrapped keys reach the server. OpenRegister objects are server-readable JSON. They flow into OpenRegister's audit trail, search index and exports. Vault structure in those places (who holds which secret, through which share or key) is the exposure the vault exists to prevent.

Keepiq also runs without OpenRegister installed (ADR-006). It declares no register and no schema.

## Decision

Keepiq keeps all its data in its own tables, created by its own migrations in `lib/Migration/`. Nothing is stored in OpenRegister. This is a whole-app exception under ADR-128 Decision 2.

### The tables

All tables carry the prefix `keepiq_`. The entity and mapper classes live in `lib/Db/`.

**Vault content**

| Table | Entity | Holds |
|---|---|---|
| `keepiq_secrets` | `Secret` | A secret. Key, login, extra fields, TOTP and passkeys are ciphertext. Name, URL and folder are plaintext for search. |
| `keepiq_secret_versions` | `SecretVersion` | Earlier versions of a secret, as ciphertext. |
| `keepiq_secret_types` | `SecretType` | Secret types (login, API key and more), system or custom per scope. |
| `keepiq_secret_tags` | `SecretTag` | Tags on a holder's secret. |
| `keepiq_secret_urls` | `SecretUrl` | Extra website addresses of a login, in plaintext like the main address. |
| `keepiq_folders` | `Folder` | Folders that hold secrets. |
| `keepiq_attachments` | `Attachment` | Encrypted file attachments, with encrypted metadata. |
| `keepiq_attachment_grants` | `AttachmentGrant` | A file key wrapped for one recipient. |
| `keepiq_ephemeral_sends` | `EphemeralSend` | One-time sends, as an encrypted payload. |
| `keepiq_certificate_metadata` | `CertificateMetadata` | Parsed subject, issuer and validity of a stored certificate. |

**Keys, recovery and devices**

| Table | Entity | Holds |
|---|---|---|
| `keepiq_enc_suites` | `EncryptionSuite` | A user's or group's key pair, with the private key wrapped. |
| `keepiq_suite_migr` | `SuiteMigration` | Re-encryption from an old suite to a new one. |
| `keepiq_migration_failures` | `MigrationFailure` | Records that failed to re-encrypt. |
| `keepiq_ca_certs` | `CACertificate` | Keepiq's certificate authority. |
| `keepiq_recovery_keys` | `RecoveryKey` | Organisation recovery keys. |
| `keepiq_recovery_kits` | `RecoveryKit` | A user's wrapped recovery kit. |
| `keepiq_recovery_officers` | `RecoveryOfficer` | Officers who hold a share of a recovery key. |
| `keepiq_recovery_enrolments` | `RecoveryEnrolment` | A suite enrolled in recovery. |
| `keepiq_recovery_requests` | `RecoveryRequest` | A request to recover a suite. |
| `keepiq_recovery_approvals` | `RecoveryApproval` | An officer's decision on a request. |
| `keepiq_passkey_credentials` | `PasskeyCredential` | Passkeys that unlock the vault, with a wrapped unlock key. |
| `keepiq_webauthn_challenges` | `WebAuthnChallengeMapper` (no entity) | Open WebAuthn challenges. |
| `keepiq_device_approvals` | `DeviceApproval` | A new device waiting for approval. |
| `keepiq_used_proofs` | `UsedProofNonce` | Spent proof nonces, against replay. |

**Sharing and access**

| Table | Entity | Holds |
|---|---|---|
| `keepiq_share_targets` | `ShareTarget` | A recipient's copy of a shared secret. |
| `keepiq_group_shares` | `GroupShare` | A secret shared with a group. |
| `keepiq_link_shares` | `LinkShare` | A link share, with an encrypted snapshot. |
| `keepiq_share_save_stages` | `ShareSaveStage` | Ciphertext chunks of a share save, held until the final call commits them. |
| `keepiq_secret_delegations` | `SecretDelegation` | A secret handed to another owner. |
| `keepiq_secret_requests` | `SecretRequest` | A request to someone to fill in a secret. |
| `keepiq_team_folders` | `TeamFolder` | Folders shared with a team. |
| `keepiq_team_folder_members` | `TeamFolderMember` | Members of a team folder. |
| `keepiq_emergency_contacts` | `EmergencyContact` | Emergency access, with a recovery envelope. |
| `keepiq_access_requests` | `AccessRequest` | A recipient's request for a time window on a privileged login. |
| `keepiq_privileged_logins` | `PrivilegedLogin` | Logins whose recipients need an approved access window. |
| `keepiq_federation_partners` | `FederationPartner` | Trusted remote keepiq instances. |
| `keepiq_federated_shares` | `FederatedShare` | Outbound shares to a partner. |
| `keepiq_federated_inbound` | `FederatedInbound` | Inbound shares from a partner. |

**Machine access**

| Table | Entity | Holds |
|---|---|---|
| `keepiq_applications` | `Application` | Registered machine clients. |
| `keepiq_app_lease_policies` | `ApplicationLeasePolicy` | Lease limits per application. |
| `keepiq_machine_leases` | `MachineLease` | A time-bound lease of a secret to an application. |
| `keepiq_broker_mints` | `BrokerMint` | For a secret the credential broker minted: the organisation and the consuming app. |

**Monitoring and policy**

| Table | Entity | Holds |
|---|---|---|
| `keepiq_audit_log` | `AuditEntry` | Vault events, by identifier only. |
| `keepiq_siem_sinks` | `SiemSink` | SIEM destinations, with an encrypted HMAC secret. |
| `keepiq_siem_queue` | `SiemQueueItem` | Events waiting for delivery to a sink. |
| `keepiq_honey_flags` | `HoneyFlag` | Secrets marked as honeypots. |
| `keepiq_honey_alerts` | `HoneyAlert` | Access to a honeypot secret. |
| `keepiq_rotation_flags` | `RotationFlag` | Secrets that must be rotated. |
| `keepiq_expiry_policies` | `ExpiryPolicy` | Maximum age and reminders per scope. |
| `keepiq_compliance_reports` | `ComplianceReport` | Generated compliance reports. |
| `keepiq_dashboard_settings` | `DashboardSetting` | A user's dashboard preferences. |

These 51 tables are the full list. A table that is not in this list needs this ADR amended first.

Classes in `lib/Db/` without a table of their own (query helpers over the tables above): `BulkGrantShareTargetMapper`, `ExpiringGrantQueries`, `QuarantinedShareTargetMapper`, `SecretListOrganisation`, `SecretStateFilter`, `SecretTrashMapper`, `SecretTypeMatch`, `SecretVersionLock`.

### Capabilities keepiq builds itself

ADR-004 names the services. In short:

| Capability | Where | Why not OpenRegister's |
|---|---|---|
| Audit | `AuditService`, `keepiq_audit_log`, the SIEM queue | OpenRegister's audit stores object payloads. Vault audit logs identifiers only. |
| Access control | the share, delegation and team folder services | A grant is a key wrapped for a recipient, not a row filter. |
| Settings | `SettingsService`, `IAppConfig`, `keepiq_dashboard_settings` | Keepiq runs without OpenRegister. |
| Search | `lib/Search/SecretSearchProvider.php` | Searches plaintext metadata only. |
| Export | `GdprService`, `ComplianceReportService`, `ImportService` | Exports carry ciphertext and key envelopes. |

### Direct SQL

Keepiq is not OpenRegister-backed, so ADR-128's rule on `IDBConnection` in OpenRegister-backed apps does not bind it. Services that use `IDBConnection` for transactions and bulk updates on the tables above stay. Two repair steps reach outside keepiq's tables, see "Drift".

### What still goes through OpenRegister

No data. Only optional integrations, and only when OpenRegister is enabled (ADR-006):

- the MCP tools in `lib/Mcp/`, registered with OpenRegister's scanner;
- the Flows pages, on OpenRegister's flow engine.

### Credential material

ADR-128 hands the local encrypted credential table to ADR-132. Keepiq's secrets are client-side encrypted, which is stricter than server-side encryption. If ADR-132 sets rules for credential tables, keepiq follows them.

### Drift

- New data that is not vault material defaults to OpenRegister. This ADR does not cover new tables outside the vault.
- `lib/Repair/RemoveLegacyRegisterRows.php` and `lib/Repair/LegacyRegisterPlanner.php` delete keepiq's old register scaffold from OpenRegister's tables through `IDBConnection`. They are a one-time clean-up and go once no instance carries the scaffold.

## When to review

- By the sunset date at the latest. The vault is a permanent exception by design, so the date is a review date, not a planned migration.
- When a table is added to or removed from `lib/Migration/`.
- When OpenRegister can store a field that the server cannot read. Then the plaintext metadata (names, URLs, tags, folders) is weighed again.
- When ADR-132 is decided.

## Consequences

- Gate-23 can match every `lib/Db/` class to this ADR.
- Keepiq keeps its own migrations, audit, access control, search and export. The cost is known and bounded to the tables above.

## Related

Hydra ADR-128, ADR-132 (in review). Local ADR-001 (own database tables), ADR-002 and ADR-003 (encryption), ADR-004 (the ADR-070 exception record this ADR extends), ADR-006 (independently usable).
