# extension-pin-unlock Specification

## Purpose
Unlocking the browser extension with a PIN for the browser session.

## Requirements

### Requirement: Unlock with a PIN until the browser closes
While an account is unlocked, Settings MUST offer to set a PIN of at least six characters, after the user enters the master password again. The worker MUST wrap the account's unlock key under a key derived from the PIN with Argon2id, and MUST keep the wrapped key in session storage only, so the PIN works until the browser closes and is never written to disk. The lock screen MUST then offer the PIN first and the master password below it. After five wrong PINs the PIN MUST be forgotten. When the master password changed, the wrapped key opens nothing: the PIN MUST be forgotten and the user told to unlock with the master password. Logging out, a revoked app password and disconnecting MUST forget the PIN. Settings MUST offer to remove it.

#### Scenario: Set and use a PIN
- **GIVEN** an unlocked account
- **WHEN** the user sets a PIN with the right master password, locks, and enters the PIN
- **THEN** the vault unlocks; a wrong master password sets no PIN, and the wrapped key is only in session storage
- @e2e exclude covered by browser-extension/src/vault/unlock.test.ts::needs the master password, keeps the wrapped key in session only and seals the PIN to the private key and ::refuses a wrong master password (in the PIN setting block) (extension vitest, run with npm test in browser-extension)

#### Scenario: Five wrong PINs
- **GIVEN** a PIN
- **WHEN** a wrong PIN is entered five times
- **THEN** each try says how many are left, and the fifth forgets the PIN
- @e2e exclude covered by browser-extension/src/vault/unlock.test.ts::says how many attempts are left after a wrong PIN and ::forgets the PIN on the fifth wrong one in a row (extension vitest, run with npm test in browser-extension)

#### Scenario: The master password changed
- **GIVEN** a PIN set before the master password changed
- **WHEN** the user enters the PIN
- **THEN** the PIN is forgotten and the user is told to unlock with the master password; logging out forgets a PIN too
- @e2e exclude covered by browser-extension/src/vault/unlock.test.ts::forgets a PIN made for another vault key (code pin_key_changed) and browser-extension/src/accounts/store.test.ts::loses both copies on %s (401, timeout Log out, Log out, Log out all) (extension vitest, run with npm test in browser-extension)
