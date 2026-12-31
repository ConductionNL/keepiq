# extension-generator Specification

## Purpose
The Generator tab of the browser extension: passwords, passphrases and usernames made in the extension, under the organisation's policy.

## Requirements

### Requirement: Generator tab in the popup
The popup MUST offer a Generator tab that makes passwords (length 8 to 128, special characters, excluded characters) and passphrases (4 to 12 words, separator, capitals, a digit) in the extension with the web app's generator, applying the account's org password policy, and MUST let the user copy the result. When the policy switches passphrases off, the tab MUST offer passwords only.

#### Scenario: Generate a password and a passphrase
- **GIVEN** an unlocked extension
- **WHEN** the user opens the Generator tab and switches to Passphrase
- **THEN** the output shows a 20-character password, then five words separated by hyphens
- **AND** no request is made to `/api/v1/generate-key`
- @e2e exclude covered in part by browser-extension/src/generator/generate.test.ts::generates a passphrase, or says the word list or the organisation stops it (a passphrase is five lowercase words joined by hyphens, generated in the worker) (extension vitest, run with npm test in browser-extension). The 20-character password and the absence of a request to `/api/v1/generate-key` are not asserted by a test of their own.

### Requirement: Suggest a strong password in a sign-up field
When a field for a new password gets focus on a page, the extension MUST offer to use a strong password. On the user's own click it MUST fill a password generated under the org policy into that field and its confirmation field. A script-dispatched click MUST be ignored, and a field for the current password MUST NOT get the offer.

#### Scenario: Sign up on a site
@e2e exclude In-page content script of the browser extension. Covered by browser-extension/e2e/password-suggest.spec.ts in Chromium, and walked live in Firefox on a sign-up form.
- **GIVEN** a page with a new-password field and a confirmation field
- **WHEN** the user focuses the first field and clicks "Use a strong password"
- **THEN** both fields hold the same generated password

#### Scenario: A page script clicks the offer
@e2e exclude In-page content script of the browser extension. Covered by browser-extension/e2e/password-suggest.spec.ts ("a click the page script dispatches on the offer fills nothing").
- **GIVEN** the offer is shown
- **WHEN** page script dispatches a click on it
- **THEN** nothing is generated or filled

#### Scenario: Change a password on a site
@e2e exclude In-page content script of the browser extension. Covered by the vitest field-role tests in browser-extension/src/autofill/ and browser-extension/e2e/password-suggest.spec.ts.
- **GIVEN** a change-password form with a current-password field, a new-password field and a confirmation field
- **WHEN** the user focuses the current-password field
- **THEN** no offer is shown
- **AND** focusing the new-password field shows "Use a strong password"

### Requirement: Generator sub-tabs
The Generator tab MUST offer the sub-tabs Password, Passphrase and Username, open on the sub-tab last used for the account, generate a value when it opens and again when an option changes, and show the value in a monospace font with digits and special characters in their own colours, with Regenerate and Copy. Copy MUST copy the whole value.

#### Scenario: Switch to Username
- **GIVEN** the Generator tab open on Password
- **WHEN** the user chooses Username
- **THEN** a capitalised list word with four digits is shown
- @e2e exclude covered by browser-extension/entrypoints/popup/views/Generator.test.tsx::shows the username defaults and browser-extension/src/generator/username.test.ts::is a capitalised list word with four digits by default (extension vitest, run with npm test in browser-extension)

### Requirement: Password options
The Password sub-tab MUST offer a length from 8 to 128 (default 14), toggles for uppercase, lowercase, numbers and special characters (on, on, on, off), minimum numbers and minimum special characters (0 to 9, default 1), and avoiding ambiguous characters (on; leaves out I, O, l, 0 and 1). At least one class MUST stay on, the length MUST grow to the sum of the minimums, counting one for every other chosen class (see extension-generator-policy), and the org policy MUST be applied.

#### Scenario: Avoid ambiguous characters
@e2e exclude Browser-extension popup. Covered by tests/vitest/generator-options.spec.js and live in Chromium.
- **GIVEN** the default options
- **WHEN** a password is generated
- **THEN** it has 14 characters and none of I, O, l, 0 or 1

### Requirement: Username generator
The Username sub-tab MUST offer Random word (a list word, capitalised, with four digits, both switchable), Plus addressed email (the account's email, prefilled from Nextcloud, with `+` and eight random characters or the website name before the `@`) and Catch-all email (a domain with eight random characters or the website name). Without an active website the website choice MUST be disabled with "No website detected".

#### Scenario: Plus-addressed email with the website name
@e2e exclude Browser-extension popup. Covered by tests/vitest/generator-options.spec.js and live in Chromium (admin+localhost@example.org).
- **GIVEN** the email `admin@example.org` and the active tab on `localhost`
- **WHEN** the user picks Plus addressed email with Website name
- **THEN** the value is `admin+localhost@example.org`

### Requirement: Generator history
The extension MUST keep the last 50 generated values per account with their kind and time, newest first, in session storage only, and MUST clear them when the account locks, when it is removed and when the browser restarts. A History view MUST list them with Copy per entry and Clear.

#### Scenario: Lock clears the history
- **GIVEN** a generated value in the history
- **WHEN** the vault locks
- **THEN** the history is empty
- @e2e exclude covered by browser-extension/src/generator/history.test.ts::clears, and goes with the key on lock and logout and browser-extension/src/vault/key-store.test.ts::clears the key, what edit forms opened with it and the generator history (extension vitest, run with npm test in browser-extension)

### Requirement: Options remembered per account
The extension MUST store the generator options and the last sub-tab per account, sanitise them against the ranges and the policy when loading, and forget them when the account is removed.

#### Scenario: Options come back
- **GIVEN** the user set the length to 24 and chose Passphrase
- **WHEN** the popup opens again
- **THEN** Passphrase is selected and the length shows 24
- @e2e exclude covered by browser-extension/entrypoints/popup/views/Generator.test.tsx 'brings back the saved length and Passphrase choice when the popup opens again' (stored options reopen on Passphrase and the Password slider shows 24) (vitest, run green locally, mutation caught)

### Requirement: Pick mode from the item form
From the item form the user MUST be able to open the Generator to pick a password or a username; "Use this value" MUST return it to the field that asked and show the form again with the rest of its input intact.

#### Scenario: Pick a password
- **GIVEN** a new item with a name and username typed
- **WHEN** the user generates a password and chooses Use this value
- **THEN** the password field holds it and the name and username are unchanged
- @e2e exclude covered by browser-extension/entrypoints/popup/views/ItemForm.test.tsx 'puts a picked password in its field and leaves the typed name and username as they were' (vitest, run green locally, mutation caught)

### Requirement: Works while locked and offline
The Generator MUST be reachable from the lock screen and MUST generate, copy and keep history while locked and while the server is unreachable, using the last policy it saw. No generation path may need the vault key or the network.

#### Scenario: Generate while locked
- **GIVEN** a locked extension
- **WHEN** the user chooses Generate a password on the lock screen
- **THEN** a value is generated
- @e2e exclude covered by browser-extension/entrypoints/popup/App.test.tsx 'generates and copies from the lock screen without unlocking, then goes back' (the Generate a password link opens the Generator on the locked popup, a value is generated and copied, no vault.unlock is sent) (vitest, run green locally, mutation caught)
