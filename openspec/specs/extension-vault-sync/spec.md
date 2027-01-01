# extension-vault-sync Specification

## Purpose
The vault copy the browser extension keeps per account, its sync, and what works while the server cannot be reached.

## Requirements

### Requirement: Keep a snapshot of the vault
The extension MUST keep a snapshot of each account's vault in persistent extension storage: the active suite, every secret row as the server stores it (ciphertext and plaintext metadata), the folders and the types, and when it was synced. The snapshot MUST be replaced in one write, MUST be discarded when the account is removed, and MUST hold nothing decrypted. It comes from the offline manifest, or page by page when an administrator switched offline caching off.

#### Scenario: One write per sync
- **GIVEN** an unlocked account
- **WHEN** a sync completes
- **THEN** the snapshot is stored with one write, with its time and change check
- @e2e exclude covered by browser-extension/src/vault/sync.test.ts::stores the snapshot with one write, with its time and change check (extension vitest, run with npm test in browser-extension)

### Requirement: Sync when it matters and cheaply
The extension MUST sync an account when it unlocks, when the popup opens with a snapshot older than 15 minutes, every 15 minutes while unlocked, after every change made in the extension and on "Sync now", and never while locked. A sync that is not forced MUST first ask only for the most recently updated secret and the total, and stop there when nothing changed. At most one sync per account MUST run at a time.

#### Scenario: Nothing changed
- **GIVEN** a fresh snapshot and an unchanged vault
- **WHEN** a scheduled sync runs
- **THEN** only the latest-secret request is made
- @e2e exclude covered by browser-extension/src/vault/sync.test.ts 'costs the probe and the suite list when nothing changed' (the probe asks for the latest secret and the total, plus the policy and suite checks, and no list or manifest is fetched; the stored snapshot stays as it was) (vitest, run green locally)

#### Scenario: Unlock and lock
- **GIVEN** a paired account
- **WHEN** it unlocks and then locks
- **THEN** a sync runs and a 15-minute alarm is set, and the alarm is cleared on lock
- @e2e exclude covered by browser-extension/src/background/background.test.ts::creates the sync alarm on unlock and syncs the active account when it fires (a sync runs, a 15-minute alarm is set, and the lock clears it) (extension vitest, run green with npx vitest run in browser-extension)

### Requirement: Work offline from the snapshot
When the server cannot be reached the extension MUST keep serving the snapshot: the Vault tab lists and opens items from it, autofill offers logins from it, and the tab shows "Last synced <time>" with an offline note. Changes MUST NOT be queued: while offline the controls that change the vault are disabled with "You are offline. Changes need a connection to Keepiq."

#### Scenario: Offline
- **GIVEN** a synced account and no connection to the server
- **WHEN** the user opens a login page and the Vault tab
- **THEN** the saved login is offered, the vault is listed, and New item is disabled with the offline note
- @e2e exclude covered in part by browser-extension/src/vault/sync.test.ts 'reports offline without a network and recovers on the next success' (the sync keeps the snapshot and reports offline), browser-extension/entrypoints/popup/views/VaultList.test.tsx 'shows the offline banner with the last sync and Sync now' (the vault list shows with its banner) and browser-extension/entrypoints/popup/views/ItemForm.test.tsx 'disables Save and explains why, with a way to retry' (a new item cannot be saved, with the offline note); no test offers the saved login on a page while offline, and the New button itself stays enabled, the form is what refuses to save (vitest, run green locally)

### Requirement: A changed suite discards the snapshot
When the synced active suite differs from the one the vault is unlocked with, the extension MUST discard the snapshot and lock the account, so a fresh unlock and sync come first. An authentication failure MUST lock the account; a key-migration lock MUST keep the snapshot and try again later.

#### Scenario: Suite changed
- **GIVEN** a snapshot made with one suite
- **WHEN** a sync finds another active suite
- **THEN** the snapshot is gone and the account is locked
- @e2e exclude covered by browser-extension/src/vault/sync.test.ts::purges the snapshot and the key when the epoch moved and ::fetches everything when the suite changed though the vault did not (extension vitest, run with npm test in browser-extension)
