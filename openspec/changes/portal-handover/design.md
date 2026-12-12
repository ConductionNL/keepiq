# Design: portal handover

## Context

- keepiq main `061003f6c`. Vault items are encrypted per user suite (RSA-OAEP-4096 wrapping AES keys); browsers decrypt with WebCrypto after the master password unlocked the private key (ADR-003). The server never holds plaintext or a usable key for vault items.
- `link-sharing`: Argon2id-derived key from a generated password, snapshot of a stored secret, usage limit 1 to 10, five failed attempts burn the link, end date, revoke. Anonymous.
- `ephemeral-send`: client-side AES-256-GCM with a random key in the URL fragment, optional Argon2id password, burn after max views, TTL, "My Sends". Anonymous.
- `secret-audit-trail`: typed events through `IEventDispatcher` and one audit listener, append-only, retention 365 days (minimum 30), fail-soft.
- `rotation-expiry-policies`: rotation flags with reasons and a proven mark-rotated flow.
- portaliq forwards endpoint actions server to server with a 60-second `X-Portal-Subject` HS256 assertion, signed with portaliq's `jwt_signing_secret` app value. docudesk and openregister already verify it (`PortalAssertionVerifier`, `PortalSubjectAssertion`).
- Board canon, design-system #1500: staff `conduction/CnKqHandover`, `CnKqHandovers`, `CnKqRotationRequest`; client `conduction/` and `commonground/` `PtCredentials`, `PtCredentialReveal`, `PtCredentialDone`, `PtCredentialRotate`, and the Toegangsgegevens tab on `PtEnvironment`.

## Goals / non-goals

**Goals**
- A client contact with the administrator role reveals a credential once, in the portal, without a vault or master password.
- No secret in mail, chat, notices, logs or OpenRegister.
- Staff and client see the same log lines.
- Nothing decryptable remains once an item is revealed, revoked or expired.

**Non-goals**
- End to end encryption to the client's device (see D1, alternative A, kept as a later option).
- Handing over files, certificates with private keys, or the environment's admin account.
- A second portal: portaliq renders, keepiq holds.

## D1. Crypto for a reveal without a master password

### Decision: sealed for the portal, released once by keepiq

1. **Seal in the staff browser.** Staff unlock their vault as today. The browser decrypts the chosen vault item version, builds a JSON payload of the fields staff picked for the client (for example the API key and its base URL), generates a 256-bit content key `K` and a 96-bit nonce with WebCrypto, and encrypts the payload with AES-256-GCM. The additional data is `keepiq-handover-v1|<handover item id>|<client organisation id>`, so a ciphertext cannot be moved to another item or client. The browser posts the ciphertext, the nonce and `K` over TLS. The code path is the one ephemeral send already ships.
2. **Wrap at once on the server.** keepiq wraps `K` with `OCP\Security\ICrypto::encrypt()` under the instance secret, stores the wrapped key and the ciphertext on the item row, and clears `K` from memory with `sodium_memzero`. `K` is a `#[\SensitiveParameter]` everywhere and never reaches a log, an exception message or the audit.
3. **Release once.** A reveal runs in one database transaction: a conditional update claims the item (`revealed_at IS NULL`, not revoked, not expired, status `sent`), keepiq unwraps `K`, opens the ciphertext with the same additional data, sets ciphertext and wrapped key to null, records who revealed and when, and commits. Only then is the plaintext returned, with `Cache-Control: no-store`. If the commit fails nothing is returned. If the answer is lost after the commit the item counts as shown, and the boards' path applies: the client asks for a new one, staff resend.
4. **Delete on every other end.** Revoke and expiry null the ciphertext and wrapped key in the same statement that sets the status. Expiry is checked at access time and by an hourly job.

### What this protects, and what it does not

This is not end to end encryption. Said plainly:

- **Until the reveal, whoever controls the server can read a pending handover.** That is an instance admin with both the database and `config.php` (the instance secret), or anyone with code execution on the server. A database dump alone, a stolen backup of the database alone, or a read-only SQL account cannot.
- **Staff cannot read it back through keepiq.** No endpoint returns a sealed payload to staff; a resend reads the vault again.
- **After the reveal nothing decryptable remains on the server.** Backups taken while the item was pending keep a wrapped key and ciphertext until they age out (handover-hardening).
- **The portal page is served by the server.** Any browser crypto, ours or true end to end, is defeated by a server that serves malicious JavaScript to the client. E2E would protect against a passive server compromise (dumps, backups), not against an active one.
- **Compared with today**, a mail holds the plaintext in two mailboxes, their backups and every synced device for years. A handover holds it sealed for at most 30 days and then never again.

### Alternatives considered

- **A. Device key for the recipient (true E2E). The planned upgrade path.** On first sign-in the portal makes a non-extractable RSA-OAEP or ECDH key in the browser (IndexedDB) and registers its public key; staff seal to every recipient's public key. Protects against passive server compromise. Rejected for now: the key is bound to one browser on one device, so Fatima on her laptop and Joris on his phone each need an enrolled device before a handover can be sent; clearing site data loses every pending item; the boards promise "log in, read, show" without setup. It also does not help against an active server. Ruben decided (12 Dec 2026) to plan it as a later change: recipients enrol a device key, staff seal to every enrolled recipient's public key, and this release stays only as the fallback for recipients without one (ADR-008, Planned upgrade path).
- **B. Argon2id with a one-time code over a second channel.** Needs SMS or another channel the boards do not have; a code by mail brings the secret's key back into mail.
- **C. Key fragment in the mail link.** The mail would carry half the key. Breaks "the mail only says something is waiting" and "whoever opens first", and makes mailbox plus server enough to read it.
- **D. `ICredentialsManager`.** It stores per Nextcloud user credentials encrypted with `ICrypto`. Recipients are portal accounts, not Nextcloud users, and keepiq owns its tables (ADR-001). We use the same primitive, `ICrypto`, directly.
- **E. Reuse link shares.** A link share needs a password beside the link and is anonymous. The boards want the reveal behind the client's own login.

### Accepted (Ruben, 12 Dec 2026)

Ruben's rule is to build on Nextcloud security primitives and never a parallel mechanism: `ICrypto` for the key, the portal's own authenticated session (portaliq) for who may reveal, `IThrottler` for rate limits, `IEventDispatcher` for audit. The exception to ADR-003 is narrow: one payload, chosen fields only, one reveal, at most 30 days, server-held only while pending. [ADR-008](../../architecture/adr-008-server-mediated-handover-release.md) records the decision and amends ADR-003 with this one exception (task 0.1, done in this change's PR).

## D2. Data model

All in keepiq's own tables (ADR-001). Nothing in OpenRegister.

`keepiq_handovers`

| Field | Type | Encrypted | Notes |
| --- | --- | --- | --- |
| `id` | UUID | No | |
| `client_organisation_id` | string | No | the pipelinq `client` uuid (client-organisation-scope D7) |
| `client_organisation_name` | string | No | name at handover time, for the log |
| `environment_ref` | string | No | the stackiq installation reference; required |
| `environment_label` | string | No | label as stackiq answered it |
| `recipients` | JSON | No | list of `{subjectRef, name}` |
| `note` | text | No | shown to the client before reveal; never a secret (hardening scans it) |
| `expires_at` | datetime | No | 24 h, 7 d or 30 d after create |
| `confirmation_required` | bool | No | |
| `rotation_allowed` | bool | No | |
| `created_by` | uid | No | |
| `created_at` | datetime | No | |
| `resend_of` | UUID | No | the item this handover replaces, if any |

`keepiq_handover_items`

| Field | Type | Encrypted | Notes |
| --- | --- | --- | --- |
| `id` | UUID | No | |
| `handover_id` | FK | No | |
| `secret_id` | FK | No | the vault item, for staff only; never sent to the portal |
| `secret_version` | int | No | the version sealed |
| `label` | string | No | client-facing name, defaults to the secret's name, staff may edit |
| `type` | enum | No | `api_key`, `client_secret`, `password`, `login` (V1; nothing else) |
| `field_labels` | JSON | No | the labels of the sealed fields, in order, no values |
| `ciphertext` | blob | Yes (AES-256-GCM) | null after reveal, revoke or expiry |
| `nonce` | binary | No | |
| `wrapped_key` | text | Yes (ICrypto) | null after reveal, revoke or expiry |
| `status` | enum | No | `sent`, `shown`, `confirmed`, `expired`, `rotation_requested`, `revoked` (transitions in handover-receipt-and-status) |
| `revealed_by` / `revealed_by_name` / `revealed_at` | | No | |
| `revoked_by` / `revoked_at` / `revoke_reason` | | No | |

The payload is a few hundred bytes. It is AES-GCM, so the RSA chunking limit of the vault does not apply. A payload over 16 KiB is refused.

## D3. Portal endpoints and their authentication

keepiq serves these under `/apps/keepiq/api/portal/`, each `#[PublicPage]` and `#[NoCSRFRequired]`, because portaliq calls them server to server. Authentication is the `X-Portal-Subject` assertion, verified like docudesk does: HS256 only, portaliq's `jwt_signing_secret`, `iss` `portaliq`, `use` `assertion`, `exp` in the future, `exp - iat` at most 60, and `jti` taken once from a distributed cache (`ICacheFactory`) for the reveal. Then:

1. the `clientOrganisation` claim must be present (client-organisation-scope D2);
2. the subject must be an administrator of that client now (REQ-COS-004);
3. the item must belong to a handover of that client and name the subject as recipient;
4. the assertion's `trust` must be `substantial` or higher (a second step at sign-in). The admin setting `handover_min_trust` can raise this to `high`, never lower it.

Any failure answers 404 with the same body, so a guess cannot tell a missing item from a foreign one. Every endpoint is throttled with `IThrottler` per subject and IP.

| Endpoint | Method | Body (whitelisted by portaliq) | Answer |
| --- | --- | --- | --- |
| `handovers` | POST | `environmentRef?` | rows: item id, label, type, status, client-facing detail, sent at, sent by name, expires at, recipients' names, revealed by name and at, confirmed by name and at, open rotation request |
| `handovers/reveal` | POST | `itemId` | once: `fields` as `[{label, value}]`, `shownAt`, `hideAfterSeconds` (60); then 404 |
| `handovers/log` | POST | `itemId` | the item's log lines, the same lines staff see |
| `handovers/confirm` | POST | `itemId` | see handover-receipt-and-status |
| `rotation-requests` | POST | see client-rotation-request | |

The list never carries a value, a vault name, a folder, the secret id or the version.

## D4. Notices

keepiq dispatches `PortalHandoverNoticeEvent` with: kind (`waiting`, `reminder`, `confirmed`, `rotation_progress`), client organisation id, environment label, recipients' subject refs, count of waiting items, and the portal path of the credentials tab. It carries no secret, no item label and no field. portaliq listens when keepiq is installed and sends the mail under its own notification preferences. Staff notices (item shown, no confirmation after 48 hours, rotation requested) use Nextcloud notifications (`INotificationManager`) to the handover's creator.

## D5. Resend and revoke

Revoke is possible while the item is `sent`; afterwards only rotation helps. Resend creates a new handover from the vault with `resend_of` pointing at the old item; the old item keeps its status and log. Remind sends a `reminder` notice and writes an audit line, at most once per 24 hours per item.

## Risks

- **The exception to always end to end.** Accepted by Ruben (ADR-008), bounded by D1's limits and by `handover-hardening`.
- **portaliq relays the plaintext answer.** portaliq must not log, cache or store that body. The contract marks the action as sensitive.
- **A lost answer after commit.** The item counts as shown. The client asks for a new one; staff see that it was shown and resend.
- **Clock skew** between portaliq and keepiq. Same instance, same clock.

## Decisions (Ruben, 12 Dec 2026)

- D1's server-mediated one-time release is accepted as a named exception to ADR-003 (ADR-008).
- True end to end to the recipient's device (alternative A) is the planned upgrade path, as a later change.
- Reveal, confirm and rotation request need portal trust `substantial` (a second step). portaliq must map a password plus second-step sign-in to `substantial` (portaliq COU Q5); until it does, no client can reveal.
- V1 item types: API key, client secret, password, login. Never private keys, recovery codes or an environment's admin account.
- Backups keep pending items for their normal retention; this is documented, not prevented (handover-hardening D4).
