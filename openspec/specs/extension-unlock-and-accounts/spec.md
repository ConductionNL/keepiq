# extension-unlock-and-accounts Specification

## Purpose
Unlocking and accounts in the browser extension: offline unlock, clear messages, the unlock screen, and logging out.

## Requirements

### Requirement: Unlock offline and say what went wrong
When the server cannot be reached, the extension MUST unlock with the suite in the account's vault snapshot, if there is one, and the master password. Without a snapshot it cannot unlock offline. A wrong master password MUST be reported as "Invalid master password". A failed pairing MUST say what to do about it: the user name and app password were refused, the account may not use Keepiq, Keepiq is not installed there or the address is wrong, the server could not answer, or the server cannot be reached. The unlock screen MUST put the cursor in the master password field, MUST offer Show and Hide for it, and MUST unlock on Enter.

#### Scenario: The server is away
- **GIVEN** a locked account with a vault snapshot, and no server
- **WHEN** the user enters the master password
- **THEN** the vault unlocks offline; a wrong password is still refused
- @e2e exclude covered by browser-extension/src/vault/unlock.test.ts 'opens the cached suite without a request' (the vault unlocks from the cached suite with no server call) and 'reports a wrong password, not offline, when the check cannot reach the server' (a wrong password is refused with the server away) (vitest, run green locally, mutation caught)

#### Scenario: Clear messages
- **GIVEN** a wrong master password, or a pairing the server refuses
- **WHEN** the user tries
- **THEN** the message says what went wrong in plain words
- @e2e exclude covered by browser-extension/entrypoints/popup/views/Unlock.test.tsx::clears and refocuses the field on a wrong password and browser-extension/entrypoints/popup/views/AddAccount.test.tsx::clears only the app password after a 401 (extension vitest, run with npm test in browser-extension)

#### Scenario: The unlock screen
- **GIVEN** a locked account
- **WHEN** the popup opens
- **THEN** the master password field has the cursor, Show and Hide switch it, and Enter unlocks
- @e2e exclude covered by browser-extension/entrypoints/popup/views/Unlock.test.tsx::shows who, a focused masked field, Unlock and Log out, and no Lock, ::toggles visibility without clearing the value and ::sends the master password as the unlock method (extension vitest, run with npm test in browser-extension)

### Requirement: Lock and log out per account or all
Settings MUST offer to log out of the account on screen and to log out of all accounts, each after asking: logging out deletes the account's app password in Nextcloud and signs it out here, keeping its address and user, so the user signs in again with a new app password. The signed-out screen MUST say whether the user logged out or the password was revoked. Settings MUST also offer to lock all accounts. The account bar MUST show the initials of the account on screen.

#### Scenario: Log out of one account
- **GIVEN** two unlocked accounts
- **WHEN** the user logs out of the one on screen, or of all
- **THEN** that account's (or every) app password is deleted in Nextcloud and the account shows as signed out
- @e2e exclude covered in part by browser-extension/src/background/router.test.ts 'deletes the app password in Nextcloud on Log out, of that account only' and 'deletes every app password on Log out all, but none of an account already signed out' (the app passwords are deleted; the tests show the account then gone, not listed as signed out, which the spec still says) (vitest, run green locally)

#### Scenario: From Settings
- **GIVEN** the popup with two unlocked accounts
- **WHEN** the user locks all accounts, then logs out of one and confirms
- **THEN** both lock, and the signed-out screen says the user logged out
- @e2e exclude covered in part by browser-extension/src/vault/unlock.test.ts::lock all locks every account and browser-extension/src/background/router.test.ts::deletes the app password in Nextcloud on Log out, of that account only (extension vitest, run with npm test in browser-extension). The signed-out screen saying the user logged out is not built: the popup's only signed-out notice is session_revoked (src/messages.ts NoticeCode), and a logged-out account is removed rather than listed as signed out, so the scenario or the code needs to change.
