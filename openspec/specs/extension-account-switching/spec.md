# Extension account switching Specification

**Status**: done

**OpenSpec changes:**
- [clients-extension-unlock-lock-and-accounts](../../changes/archive/2026-10-02-clients-extension-unlock-lock-and-accounts/) _(archived 2026-10-02)_

## Purpose
One browser extension holds up to five paired Nextcloud accounts, on one or more servers, and switches between them from the popup header. Each account has its own keys, lock state, idle timer and settings, and filling uses the active account only. Parity row clients-21.

## Requirements

### Requirement: Up to five paired accounts in one extension

The extension MUST let a user pair up to five Nextcloud accounts, on the same or different servers, each with its own app password, lock state, idle timer and settings, and MUST refuse a sixth pairing with a clear message. An extension paired before this change MUST keep its pairing as the first account without asking the user to pair again.

#### Scenario: Work and personal servers side by side

- **GIVEN** a user who has paired `alice@cloud.work.example` in the extension
- **WHEN** they choose "Add account" in the popup and pair `alice@cloud.home.example`
- **THEN** the popup header MUST list both accounts
- **AND** the first account MUST keep its lock state
- @e2e exclude covered by browser-extension/src/background/router.test.ts::switching keeps the other account unlocked and browser-extension/entrypoints/popup/views/AccountSwitcher.test.tsx::labels each account and offers Lock only when unlocked (extension vitest, run with npm test in browser-extension)

#### Scenario: An existing pairing survives the update

- **GIVEN** an extension paired under the old single-pairing storage
- **WHEN** the updated extension starts
- **THEN** the pairing MUST appear as the first account and the old storage key MUST be removed

### Requirement: Switching and isolation between accounts

The extension MUST show the active account in the popup header and switch to another account in one click. Matching, filling, the one-time code and save prompts MUST use the active account only. Key material, cached blobs and idle timers MUST be kept per account, and the worker MUST refuse to fill a secret id that did not come from the active account's own match.

#### Scenario: Switching changes the candidates

- **GIVEN** two unlocked accounts with different logins for `example.com`
- **WHEN** the user switches the active account in the popup header while on `example.com`
- **THEN** the candidate list MUST show only the newly active account's logins
- @e2e exclude covered by browser-extension/src/background/requests.test.ts::suggests only the active account’s logins for the site, and the other account’s after a switch (extension vitest, run with npm test in browser-extension)

#### Scenario: A cross-account fill is refused

- **GIVEN** a match result from account A
- **WHEN** a fill message arrives for one of those secret ids while account B is active
- **THEN** the worker MUST refuse the fill and decrypt nothing
- @e2e exclude covered by browser-extension/src/background/background.test.ts 'refuses a fill for an id the active account does not hold, decrypting and sending nothing' (fill looks the id up only in the active account's snapshot; an id of another account answers none and nothing reaches the tab) (vitest, run green locally, mutation caught)

#### Scenario: Each account locks on its own timer

- **GIVEN** account A with a 5 minute idle period and account B with a 60 minute idle period, both unlocked
- **WHEN** 5 idle minutes pass
- **THEN** account A MUST be locked and account B MUST stay unlocked
- **AND** an OS lock MUST lock both
- @e2e exclude covered in part by browser-extension/src/vault/timeout.test.ts::locks each account on its own idle timer and leaves it paired (account A at 5 minutes locks, account B at 60 minutes stays unlocked, A stays paired) (extension vitest, run with npm test in browser-extension). That an OS lock locks both is covered only in part: ::locks the account on a timer first, then the one on system lock, and keeps both paired shows an OS lock locking the account set to lock on system lock, after the timed account already locked; no test asserts that an OS lock also locks an account whose own timer has not run out yet.
