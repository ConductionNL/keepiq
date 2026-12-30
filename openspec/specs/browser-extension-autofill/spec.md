# Browser Extension + Autofill Specification

**Status**: done

**OpenSpec changes:**
- [browser-extension-autofill](../../changes/browser-extension-autofill/)
- [clients-extension-unlock-lock-and-accounts](../../changes/archive/2026-10-02-clients-extension-unlock-lock-and-accounts/) _(archived 2026-10-02)_

## Purpose

Keepiq has no way to fill a credential into a login form — every secret must be opened in the web UI and copy-pasted. Autofill via a browser extension is table-stakes for a 2026 password manager and the #1 experiential complaint across the Nextcloud secrets ecosystem (Nextcloud Passwords extension pairing and iframe-autofill failures; Padloc's decline partly from lacking autofill). This feature adds a Manifest V3 WebExtension (Firefox/Chrome/Edge) plus the thin API contract it needs, **without weakening zero-knowledge**: the extension pairs against the Nextcloud session, unlocks the vault in the extension (client-side decrypt), lists URL-matched credentials, autofills login forms including iframes, prompts to save/update on submit, and auto-locks on idle. The server only ever ships encrypted blobs (ADR-003).

## Requirements

### Requirement: Pairing against the Nextcloud session
The system MUST let a browser extension authenticate using a Nextcloud-native credential (app password or OAuth-style flow) tied to the logged-in user, and MUST NOT mint a new long-lived Keepiq credential so revocation stays native to Nextcloud.

#### Scenario: Revocation is native
@e2e exclude Nextcloud's own token authentication rejects a revoked app password before any Keepiq code runs, and Keepiq mints no credential of its own: tests/Unit/Service/ExtensionAppPasswordTest.php shows the app password is only read back through Nextcloud's token provider and only for its own user (phpunit). A request refused after a real revocation needs a live Nextcloud and is not asserted.
- GIVEN a paired extension using a Nextcloud app password
- WHEN the user revokes that app password in Nextcloud
- THEN the extension's later API requests MUST be rejected with no Keepiq admin action

### Requirement: In-extension unlock preserves zero-knowledge
The system MUST require the master password to be entered in the extension and used only client-side; the master password, derived key, and plaintext MUST NEVER reach the server.

#### Scenario: Paired but locked cannot decrypt
@e2e exclude Partly covered by tests/Unit/Controller/SecretControllerTest.php::testShowReturnsCiphertext (the secret endpoint returns the encrypted blob, never a decrypted value) (phpunit); that an extension that is paired but locked holds no key is covered by browser-extension/src/vault/key-store.test.ts (vitest)
- GIVEN a paired extension that has not been unlocked
- WHEN it requests secret data
- THEN the server MUST return only encrypted blobs and no value MUST be decryptable until the master password is entered

#### Scenario: Key never persisted

@e2e exclude Covered by browser-extension/src/vault/key-store.test.ts::stores the bytes in session only and imports a non-extractable key (the key lives in storage.session and is imported with extractable false); the opt-in Never timeout that also writes it to storage.local is covered by the same file's 'the Never timeout' tests (vitest).
- GIVEN an unlocked extension holding a WebCrypto key
- WHEN it stores configuration
- THEN the key, master password, and plaintext MUST NOT be written to any persistent extension storage, and the key MUST be `extractable: false`

### Requirement: URL-matched listing, decrypt-on-demand
The system MUST offer credentials matching the active tab's origin using the unencrypted `url`/`name` fields, decrypting a value client-side only when selected.

#### Scenario: Candidates for the active origin


@e2e exclude Covered by browser-extension/src/autofill/fill.test.ts 'lists matching logins last used first' (the logins matching the active origin are listed with no decrypt; only the one chosen to fill is decrypted) (vitest).
- GIVEN an unlocked extension and secrets whose `url`/`name` match the active origin
- WHEN the extension evaluates candidates
- THEN it MUST list them without decrypting values until one is chosen

### Requirement: Autofill including iframes
The system MUST fill detected username/password fields on the page and inside scriptable iframes, and MUST degrade to manual copy for cross-origin frames it cannot script.

#### Scenario: Fill inside an iframe
- GIVEN a login form in a scriptable iframe and a chosen matching credential
- WHEN the user fills it
- THEN the username and password fields inside the iframe MUST be populated
- @e2e exclude covered by browser-extension/src/autofill/fill.test.ts 'fills a login form in a same-site iframe' (the fill reaches the iframe's frame and its origin) and browser-extension/src/autofill/execute.test.ts 'fills username and password with input and change events' (the fields are populated) (vitest, run green locally, mutation caught)

### Requirement: Save/update capture on submit
The system MUST detect credentials on login-form submit and offer to save (new) or update (changed), encrypting client-side and sending only a blob.

#### Scenario: Save a new credential
- GIVEN a submitted login form with credentials not stored for the origin
- WHEN the user confirms save
- THEN the extension MUST encrypt client-side and POST only the encrypted blob
- @e2e exclude covered by browser-extension/src/vault/write.test.ts 'encrypts key, login and additional fields and sends the rest as plaintext' (the POST body holds only ciphertext for key, login and fields; the password appears nowhere in it) and browser-extension/src/autofill/capture-queue.test.ts 'saves from it' (Save from the bar posts that body) (vitest, run green locally, mutation caught)

### Requirement: Auto-lock
The system MUST clear the in-memory key on a configurable idle timeout, on browser/OS lock or service-worker termination, and on manual lock, requiring re-unlock before further decryption.

#### Scenario: Idle timeout locks
- GIVEN an unlocked extension left idle beyond its timeout
- WHEN the timeout elapses
- THEN the in-memory key MUST be cleared and the next decrypt attempt MUST require the master password
- @e2e exclude covered by browser-extension/src/background/background.test.ts::locks on the timeout alarm and browser-extension/src/vault/unlock.test.ts::survives Lock now, lock all and the timeout (a locked extension holds no key, so the next decrypt needs the master password) (extension vitest, run with npm test in browser-extension)

## User Stories

- As a user, I want the extension to offer my saved credentials on the login page I'm visiting so I don't have to open Keepiq and copy-paste
- As a user, I want autofill to work on login forms embedded in iframes, which the incumbent fails to do
- As a user, I want to be prompted to save or update a credential when I log in, so my vault stays current
- As a security-conscious user, I want unlocking to happen in the extension so the server never sees my master password or plaintext
- As an admin, I want extension access to be revocable from Nextcloud security settings without a Keepiq-specific credential to manage
- As a user, I want the extension to lock itself when I'm away

## Acceptance Criteria

- [ ] The extension pairs via a Nextcloud app password or OAuth-style flow; no new long-lived Keepiq credential is minted
- [ ] Revoking the Nextcloud credential immediately kills the extension's access
- [ ] Unlock happens in the extension; master password, derived key, and plaintext never reach the server
- [ ] A paired-but-locked extension can list unencrypted names/URLs but cannot decrypt any value
- [ ] The key and plaintext are never persisted to extension storage; the key is `extractable: false`
- [ ] URL-matched candidates are offered for the active origin and decrypted only on selection
- [ ] Login forms are autofilled including inside scriptable iframes; non-scriptable frames degrade to manual copy
- [ ] Save/update capture encrypts client-side and sends only a blob
- [ ] The extension auto-locks on idle, browser/OS lock, worker termination, and manual lock
- [ ] The server never returns plaintext to the extension at any step

## Notes

- MV3 WebExtension lives in an in-repo `browser-extension/` workspace, importing the web frontend's shared crypto module to honor ADR-003's dual-implementation invariant.
- Reuses the existing JWT/app-password auth middleware (`JwtAuthService`, `JwtAuthMiddleware`), the discovery document (`DiscoveryController`), and the always-E2E blob-returning secret endpoints.
- Out of scope: Passkey/WebAuthn interception (owned by `passkey-item-type`), mobile apps, TOTP autofill, Bitwarden wire-protocol emulation.
- Related ADRs: ADR-001 (own tables), ADR-003 (always E2E, decrypt location by client type, unencrypted `name`/`url` for matching).

### Requirement: User-chosen idle lock period with an administrator maximum

The extension MUST let the user choose the idle lock period per paired account from 1, 5, 15, 30, 60 and 240 minutes, with 15 as the default, and MUST store the choice in extension storage. On every unlock the extension MUST read `maxIdleMinutes` from `GET /api/v1/extension/policy` and MUST use the lower of the user's choice and that maximum. The lock on OS or browser lock, on worker termination and on manual lock MUST stay in force whatever the period.

#### Scenario: A user picks five minutes

- **GIVEN** a vault owner with an unlocked extension and an administrator maximum of 240 minutes
- **WHEN** they choose 5 minutes in the popup settings view and leave the browser idle for 5 minutes
- **THEN** the extension MUST lock and the next fill MUST ask for an unlock
- @e2e exclude covered by browser-extension/src/vault/timeout.test.ts 'locks once the timeout has passed since the last interaction' (a 5 minute timeout holds at 4 idle minutes and locks at 6), browser-extension/src/autofill/fill.test.ts 'refuses while locked, without decrypting' and browser-extension/entrypoints/popup/views/VaultList.test.tsx 're-reads the state when the fill gets no answer, so a vault locked meanwhile shows Unlock' (vitest, run green locally, mutation caught)

#### Scenario: The administrator maximum wins

- **GIVEN** a vault owner who chose 240 minutes
- **WHEN** an administrator sets the extension maximum to 30 minutes in the Keepiq admin settings and the owner next unlocks the extension
- **THEN** the extension MUST lock after 30 idle minutes
- **AND** the popup settings view MUST show that 60 and 240 minutes exceed the organisation's maximum
- @e2e exclude covered by browser-extension/src/vault/timeout.test.ts::locks a stored 4 hours after 30 idle minutes under a maximum of 30 and browser-extension/entrypoints/popup/views/settings/AccountSecurity.test.tsx::clamps to the organisation maximum and says so (extension vitest, run with npm test in browser-extension)
