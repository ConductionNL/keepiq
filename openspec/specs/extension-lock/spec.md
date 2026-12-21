# extension-lock Specification

## Purpose
What locking does in the browser extension: the popup forgets the vault, a new master password locks, and Lock and Disconnect behave as the user expects.

## Requirements

### Requirement: The popup forgets the vault when it locks
When the worker locks the account on screen, for any reason (idle, system lock, a sync that finds a new suite or master password, a revoked app password), it MUST tell an open popup. The popup MUST at once drop the open item, the form, the vault list, the suggestions, the one-time code and the generated value, and show the lock screen.

#### Scenario: Locked while an item is open
- **GIVEN** the popup with an item open in the Vault tab
- **WHEN** the worker locks that account
- **THEN** the item's values and the list are gone from the popup and the lock screen shows
- @e2e exclude covered by browser-extension/entrypoints/popup/App.test.tsx::leaves no value of an open item on screen when the vault locks (extension vitest, run with npm test in browser-extension)

### Requirement: A changed master password locks the extension
The extension MUST remember the unlock-key epoch of the suite it was unlocked with. When a sync finds the same suite with another epoch, the master password changed: the extension MUST drop the snapshot, lock the account and ask for the new master password.

#### Scenario: The master password changed elsewhere
- **GIVEN** an account unlocked at epoch 1
- **WHEN** a sync finds epoch 2
- **THEN** the snapshot is gone, the account is locked and marked as having a changed key (notice `key_changed`)
- @e2e exclude covered by browser-extension/src/vault/sync.test.ts::purges the snapshot and the key when the epoch moved (extension vitest, run with npm test in browser-extension)

### Requirement: Lock locks the account on screen, and disconnect asks first
The popup's Lock button MUST lock the account on screen and leave the other accounts as they are; a system lock still locks every account. Disconnecting MUST ask first, naming the account and saying that its app password is deleted in Nextcloud and its data removed from the browser. Nothing happens when the user declines.

#### Scenario: Lock one of two
- **GIVEN** two unlocked accounts, the second on screen
- **WHEN** the user presses Lock
- **THEN** only the second account locks
- @e2e exclude covered by browser-extension/entrypoints/popup/views/settings/AccountSecurity.test.tsx::locks now (Lock sends vault.lock for the account on screen) and browser-extension/src/vault/unlock.test.ts::lock locks only the account it names (extension vitest, run with npm test in browser-extension)

#### Scenario: Decline a disconnect
- **GIVEN** a paired account
- **WHEN** the user presses Disconnect and declines
- **THEN** the account stays paired; when they confirm, it is disconnected
- @e2e exclude covered by browser-extension/entrypoints/popup/views/Unlock.test.tsx::Log out asks first, then removes the account and ::Cancel keeps the account and returns focus to Log out (the button reads Log out, the spec still says Disconnect) (extension vitest, run with npm test in browser-extension)
