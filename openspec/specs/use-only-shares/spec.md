# use-only-shares Specification

## Purpose
An owner shares a secret so the recipient can sign in with it through the browser extension but never view, copy, export or edit its value in Keepiq's own clients.

## Requirements

### Requirement: Owners can share a secret as use-only

The system MUST let the owner mark a user share, a group share, or a team-folder membership with grade `read` as use-only, and MUST refuse use-only on a `write` or `manage` membership. The flag MUST be materialised on each recipient copy; a copy reached through several grants MUST be use-only only when every grant is use-only. Only the owner (or a team-folder manager for memberships) MUST be able to change the flag.

#### Scenario: Owner shares a login as use-only
@e2e exclude Server-side flag on the copy; covered by UseOnlyShareRefusalTest::testTheOwnerSetsUseOnlyAndTheCopyFollows (phpunit).

- **GIVEN** a vault owner in the share dialog for the secret "Supplier portal"
- **WHEN** they share it with Bob and tick "Use only (can sign in, cannot view or copy)"
- **THEN** Bob's copy MUST carry `useOnly` true

#### Scenario: A second, unrestricted grant lifts use-only
@e2e exclude Server-side resolution; covered by ShareRestrictionResolverTest::testAnUnrestrictedSecondGrantLiftsTheRestriction (phpunit).

- **GIVEN** Bob holds a use-only copy through a direct share
- **WHEN** the same secret reaches Bob through a team folder where he is a `read` member without use-only
- **THEN** Bob's copy MUST carry `useOnly` false

### Requirement: The share dialog states the limit of use-only

The share dialog and the team-folder dialog MUST state, next to the use-only option, that Keepiq's apps will not show or copy the value, that someone with technical skill can still read it from their own device, and that the owner should rotate it when access ends.

#### Scenario: The owner sees the limit before choosing
@e2e exclude Covered by tests/components/ShareRestrictionFields.spec.js 'shows use-only, its limit, and the end date' (the share form shows the use-only option with its limit explanation next to it) (vitest).

- **GIVEN** a vault owner opening the share dialog
- **WHEN** the use-only option is shown
- **THEN** the explanation of its limit MUST be visible next to it

### Requirement: Keepiq's clients never reveal a use-only value

For a use-only copy, the web app MUST NOT show or copy the value or additional fields, MUST NOT offer editing or version reveal, and MUST leave the value out of every export and bulk share, while it MAY show the name, URL, login name and a current TOTP code, and MAY list the metadata of a login's passkeys (relying party, user name and created date). The current code MAY come from an Authenticator item or from the login's own `totp` field and MAY be copied; the web app MUST NOT show or copy the seed itself, and MUST NOT show or copy any passkey private key, nor offer to delete a passkey. The browser extension MUST fill it only on a site whose registrable domain matches the copy's URL and only into a password field, MUST NOT show or copy it, MUST NOT offer to save or update it, and MUST report each fill. The CLI MUST refuse `show`, `get key` and `copy key` for it.

#### Scenario: Web app hides the password
@e2e exclude Needs a second user holding a use-only copy; covered by tests/components/PasswordField.spec.js 'offers no reveal toggle and no copy action on a use-only copy' and tests/components/SecretDetailSidebar.viewOnlyCopy.spec.js 'shows the name, address and login name on a use-only copy, with the password field in use-only mode' (vitest).

- **GIVEN** Bob with a use-only copy of "Supplier portal"
- **WHEN** he opens it in the secret list at /secrets
- **THEN** there MUST be no reveal toggle and no copy action for the password
- **AND** the name, URL and login name MUST be shown

#### Scenario: Web app shows the code but not the seed
@e2e exclude Needs a second user holding a use-only copy; covered by tests/components/SecretDetailSidebar.viewOnlyCopy.spec.js 'shows the one-time code and the passkey by site on a use-only copy, never the seed or the private key' (vitest, mutation-checked: a PasskeyList that keeps and shows the private key, and a sidebar that renders the seed, both fail it).

- **GIVEN** Bob with a use-only copy of "Supplier portal", whose login holds a seed in its `totp` field and one passkey
- **WHEN** he opens it in the secret list at /secrets
- **THEN** the current code and its copy action MUST be shown
- **AND** the passkey MUST be listed by relying party, user name and created date only
- **AND** the seed and the passkey's private key MUST NOT be shown or copyable anywhere on the page

#### Scenario: The extension signs Bob in
@e2e exclude Partly covered by browser-extension/src/background/requests.test.ts 'gives a use-only copy its login and refuses everything else' (the password is refused to the popup with use_only) and browser-extension/src/menus.test.ts 'never copy a use-only copy’s password, nor an item that no longer matches' (the password is never copied) (vitest); that the extension fills the login and password fields of the page and reports the fill is not asserted for a use-only copy yet

- **GIVEN** Bob with a use-only copy whose URL is `https://portal.supplier.example`
- **WHEN** he chooses it in the extension popup on `portal.supplier.example`
- **THEN** the extension MUST fill the login and password fields and report the fill
- **AND** the popup MUST NOT show or copy the password

#### Scenario: The extension refuses another site

- **GIVEN** Bob with the same use-only copy
- **WHEN** he is on `attacker.example.net`
- **THEN** the extension MUST NOT offer or fill the copy
- @e2e exclude covered by browser-extension/src/autofill/fill.test.ts::never fills a use-only copy on another site, and decrypts nothing (extension vitest, run with npm test in browser-extension)

#### Scenario: The CLI refuses to print it
@e2e exclude CLI-side, no browser; covered by cli TestUseOnlyCopyRefusesShowGetAndCopyOfTheValue (go test).

- **GIVEN** Bob with a use-only copy
- **WHEN** he runs `keepiq show <id>`
- **THEN** the CLI MUST refuse and print that the secret is use-only

### Requirement: The server refuses what it can enforce

The system MUST refuse any share whose source is a use-only copy (direct, batch, group, team-folder fan-out, link share, delegation and handover), MUST refuse recipient updates and share-saves of a use-only copy, MUST refuse the recipient's version history ciphertext for it, and MUST leave its value ciphertext out of the recipient's GDPR export.

#### Scenario: A modified client cannot share it onward
@e2e exclude API-only refusal; covered by UseOnlyShareRefusalTest::testAUseOnlyCopyCannotBeSharedOnward, UseOnlyServerRefusalTest::testALinkFromAUseOnlyCopyIsRefused and ::testADelegationOfAUseOnlyCopyIsRefused (phpunit).

- **GIVEN** Bob with a use-only copy
- **WHEN** a script with Bob's session calls `POST /api/v1/shares/register-batch` with that copy as source
- **THEN** the system MUST refuse the request and create no copy

#### Scenario: Bob cannot overwrite it
@e2e exclude API-only refusal; covered by UseOnlyServerRefusalTest::testTheHolderCannotEditAUseOnlyCopy (phpunit).

- **GIVEN** Bob with a use-only copy
- **WHEN** Bob calls `PUT /api/v1/secrets/{id}/share-save` for it
- **THEN** the system MUST refuse the request

### Requirement: Each use is recorded

The system MUST provide `POST /api/v1/secrets/{id}/used` for the recipient of a use-only copy, MUST record a `secret.used` audit event with identifiers only, and MUST show it in the owner's activity for the source secret.

#### Scenario: The owner sees who used the login
@e2e exclude Covered by tests/components/SecretActivityTab.spec.js 'lists the use of a use-only login under its own label, with who and when' (the activity tab shows a `secret.used` entry as "Secret used" with its actor and time) (vitest).

- **GIVEN** Bob filled a use-only copy through the extension
- **WHEN** the owner opens the activity tab of "Supplier portal"
- **THEN** the tab MUST list Bob's use with its time
