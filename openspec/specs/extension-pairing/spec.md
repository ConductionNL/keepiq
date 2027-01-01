# extension-pairing Specification

## Purpose
Connecting the browser extension to a Keepiq server: a clean https address, no cookies, and signing out when the app password is revoked.

## Requirements

### Requirement: A server address is https and stored clean
When an account is paired, the extension MUST store the server address as scheme, host, port and any Nextcloud subfolder, without a page path, query or fragment, so an address pasted from a Nextcloud page works. It MUST refuse plain http, except for a local development host (`localhost`, `127.0.0.1`, `::1`, or a name ending in `.localhost`, `.test` or `.local`), before any request is made. It MUST refuse an address with a user name or password in it. An account stored over plain http before this rule MUST NOT send its app password; the popup asks to disconnect it and connect again over https.

#### Scenario: Paste a page address
- **GIVEN** the pairing form
- **WHEN** the user pastes `https://one.example/index.php/apps/keepiq/vault`
- **THEN** the account is stored with the address `https://one.example`
- @e2e exclude covered by browser-extension/entrypoints/popup/views/AddAccount.test.tsx::requests the host permission, then adds with the server URL and browser-extension/src/accounts/normalize-server-url.test.ts (extension vitest, run with npm test in browser-extension)

#### Scenario: Plain http
- **GIVEN** the pairing form, or an account paired over http earlier
- **WHEN** the address is `http://plain.example`
- **THEN** no request is made and the user is told Keepiq needs https
- @e2e exclude covered by browser-extension/entrypoints/popup/views/AddAccount.test.tsx::stops at plain http on a public host without asking anything (extension vitest, run with npm test in browser-extension)

### Requirement: Requests carry the app password and no cookies
Every request to the server MUST authenticate with the account's app password only and MUST be sent without cookies, so a Nextcloud browser session never rides along.

#### Scenario: No cookies
- **GIVEN** a paired and unlocked account
- **WHEN** the extension talks to the server
- **THEN** every request is sent with `credentials: 'omit'`
- @e2e exclude covered by browser-extension/src/baseline.test.ts::sends every server request without cookies and browser-extension/src/api/client.test.ts::calls the Keepiq route with auth, the OCS header and no cookies (extension vitest, run with npm test in browser-extension)

### Requirement: A revoked app password signs the account out
When the server answers 401 to a stored account's app password, the extension MUST sign that account out: lock it, delete the stored app password, the vault snapshot and the generator state, and keep the account with its address and user. A signed-out account MUST NOT unlock. The popup MUST say the app password was revoked or changed, show "(signed out)" in the account switcher, and offer to sign in again with a new app password, which is verified before it is stored. A 401 while pairing is a wrong password and signs nothing out.

#### Scenario: The app password is revoked
- **GIVEN** an unlocked account
- **WHEN** the server answers 401 to its app password
- **THEN** the account is locked and marked signed out, its app password and snapshot are gone, and unlocking is refused
- @e2e exclude covered by browser-extension/src/vault/sync.test.ts::logs the account out on 401, browser-extension/src/accounts/store.test.ts::on a 401 purges credentials and caches but keeps identity and settings and browser-extension/src/vault/unlock.test.ts::refuses a logged out account (extension vitest, run with npm test in browser-extension)

#### Scenario: Sign in again
- **GIVEN** a signed-out account
- **WHEN** the user enters a new app password in the popup
- **THEN** a refused password changes nothing, and an accepted one is stored and the account can unlock
- @e2e exclude covered by browser-extension/src/background/router.test.ts::changes nothing for a refused app password, and unlocks with an accepted one (extension vitest, run with npm test in browser-extension)
