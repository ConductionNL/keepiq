# login-one-time-codes Specification

## Purpose
Let a login hold its own one-time code seed and passkeys, encrypted in the browser like its password, so the web app shows the live code and lists the passkeys on the login itself, keeps both through sharing, versions, offline editing, import and export, and never shows the seed or a passkey private key after it is saved.

## Requirements

### Requirement: A login can carry its own TOTP seed

The system MUST let a vault user store a TOTP seed on a login-type secret, entered in the Authenticator key field of the create and edit dialogs as an `otpauth://totp/` URI or a base32 secret, or read from a QR image that is decoded in the browser. A key that the TOTP generator cannot parse MUST be refused in the field before saving. Entering a key MUST be offered only for the Login type.

#### Scenario: A vault user adds a seed to a login

- **GIVEN** a vault user editing their login for `example.com` in the edit dialog
- **WHEN** the user pastes an `otpauth://totp/` URI into the Authenticator key field and saves
- **THEN** the request body carries the seed only as ciphertext in the `totp` field
- **AND** the additional fields are unchanged
- **AND** reopening the edit dialog shows "Authenticator key saved" with Replace and Remove, and not the seed

#### Scenario: A key the generator cannot read

- **GIVEN** a vault user in the Authenticator key field of a login
- **WHEN** the user types text that is neither an `otpauth://totp/` URI nor a base32 secret
- **THEN** the field shows that the key cannot be read
- **AND** the dialog does not save it
- @e2e exclude covered in part by tests/components/AuthenticatorKeyField.spec.js 'shows an inline error for a key it cannot use' (the field shows the error and marks the input invalid); no test shows the dialog refusing to save (vitest, run green locally)

### Requirement: A QR image is decoded in the browser only

A QR image MUST NOT be uploaded or requested over the network, an image over 10 MB MUST be refused with a readable message before it is decoded, and only QR content that is a parseable `otpauth://totp/` URI MUST be accepted as a seed.

#### Scenario: A vault user reads the seed from a QR image

- **GIVEN** a vault user in the create dialog for a login
- **WHEN** the user picks an image of the QR code a site showed for two-factor setup
- **THEN** the image is decoded in the browser with no network request
- **AND** the decoded `otpauth://totp/` URI is put in the Authenticator key field
- @e2e exclude covered by tests/vitest/authenticator-key.spec.js 'returns the link a QR image holds' (decoded in the browser) and tests/components/AuthenticatorKeyField.spec.js 'puts the link a QR image holds in the field' (the link lands in the field) (vitest, run green locally; the decoder is a local library and no test asserts that no request is made)

#### Scenario: A QR code that is not an authenticator key

- **GIVEN** a vault user in the Authenticator key field
- **WHEN** the user picks an image of a QR code holding a website address
- **THEN** the field shows that the QR code holds no authenticator key
- **AND** no seed is set
- @e2e exclude covered by tests/vitest/authenticator-key.spec.js 'refuses a QR code that is not an authenticator key' and tests/components/AuthenticatorKeyField.spec.js 'shows why a QR image could not be used' (the reason is shown and nothing is emitted) (vitest, run green locally)

#### Scenario: A QR image that is too large

- **GIVEN** a vault user in the Authenticator key field
- **WHEN** the user picks an image larger than 10 MB
- **THEN** the field shows that the image is too large and is not decoded
- **AND** no seed is set
- @e2e exclude covered by tests/vitest/authenticator-key.spec.js 'caps an image at 10 MB, as the spec says', 'refuses an image over the size cap before reading it' and tests/components/AuthenticatorKeyField.spec.js 'shows why a QR image could not be used' (vitest, run green locally, mutation caught)

### Requirement: The seed is kept in the login's own encrypted totp field

The seed MUST be stored in the secret's own `totp` field, RSA-encrypted in the browser with the holder's public key like `key`, `login` and `additionalFields` (chunked by the existing RSA encryption, so length is not capped by one RSA block). On the wire and at rest the field is null when it holds no value, the literal `''` when it is explicitly not set, and ciphertext otherwise; the web app MUST NOT send an encrypted empty string.

#### Scenario: A login saved without a seed

- **GIVEN** a vault user creating a login
- **WHEN** the user leaves the Authenticator key field empty and saves
- **THEN** the request body carries no encrypted empty string in `totp`
- @e2e exclude covered by tests/dialogs/SecretCreateDialog.totp.spec.js 'sends no totp when none was entered' (vitest, run green locally)

### Requirement: Additional fields are not read as the seed

The seed MUST NOT be stored in the additional fields, and an existing additional field named `totp`, `otp` or `otpauth` MUST be left as it is and MUST NOT be read as the seed.

#### Scenario: A custom field that happens to be named totp

- **GIVEN** a login whose additional fields hold a field named `totp` from an earlier import
- **WHEN** the user opens the login
- **THEN** the field is listed in the Additional fields box as any other field
- **AND** no code row is derived from it
- @e2e exclude covered by tests/components/SecretDetailSidebar.additionalFields.spec.js 'lists a member named totp, otp or otpauth as any other field, and derives no code row from it' (vitest, run green locally, mutation caught)

### Requirement: A saved seed is never shown again

After saving, the seed MUST NOT be shown again: not in the detail sidebar, the Additional fields box, the version details view, nor as a prefilled value in the edit dialog. The edit dialog MUST show that a key is saved and offer Replace and Remove; Replace sends the new encrypted seed, Remove sends `''`, and leaving the field untouched MUST send no `totp` value at all.

#### Scenario: Editing a login without touching the key

- **GIVEN** a login that holds a seed
- **WHEN** the user changes only its name in the edit dialog and saves
- **THEN** the request body carries no `totp` value
- **AND** the stored seed is unchanged
- @e2e exclude covered by tests/dialogs/SecretEditDialog.totp.spec.js 'sends no totp when the key is left alone' (a save that does not touch the key sends no totp, so the stored seed is untouched) (vitest, run green locally)

#### Scenario: Removing the key

- **GIVEN** a login that holds a seed
- **WHEN** the user chooses Remove in the edit dialog and saves
- **THEN** the request body carries `totp` as `''`
- **AND** the login no longer shows a code
- @e2e exclude covered in part by tests/dialogs/SecretEditDialog.totp.spec.js 'sends an empty totp on Remove, with the base version' (the request carries totp as ''); no test shows the login without a code afterwards (vitest, run green locally)

### Requirement: A saved key on another type can only be removed

On a row of a type other than Login whose `totp` holds a value, the edit dialog MUST show that a key is saved and offer Remove only.

#### Scenario: A saved key on an item that is not a login

- **GIVEN** an Authenticator item, made before this change, whose `totp` field holds a value
- **WHEN** the owner opens it in the edit dialog
- **THEN** the dialog shows that a key is saved and offers Remove only, with no field to enter a key
- @e2e exclude covered by tests/components/AuthenticatorKeyField.spec.js 'offers only Remove where no key may be entered' (Replace is absent and Remove is offered) (vitest, run green locally)

### Requirement: Keyboard focus follows the key controls

After choosing Replace, Remove or keeping the saved key, keyboard focus MUST move to the control that replaced the one chosen, never fall back to the page.

#### Scenario: Choosing Replace with the keyboard

- **GIVEN** a keyboard user in the edit dialog of a login that holds a seed
- **WHEN** the user chooses Replace
- **THEN** focus moves to the control that took the place of the Replace button
- **AND** focus is not on the page body
- @e2e exclude covered by tests/components/AuthenticatorKeyField.spec.js 'moves to the new entry on Replace and back to Replace on cancel' (focus lands on the entry field after Replace) (vitest, run green locally)

### Requirement: The login shows a live code

When a secret's decrypted `totp` field holds a seed, the secret detail sidebar MUST show the current code with its countdown and a copy button, computed in the browser by the existing TOTP generator, and MUST NOT show the seed. This read-only row MUST show for any secret type whose row holds a value, not only for logins. A seed that cannot be parsed MUST show the invalid-seed state and no code.

#### Scenario: A vault user reads the code of a login

- **GIVEN** a vault user whose login for `example.com` holds a seed in its `totp` field
- **WHEN** the user opens that login in the secret detail sidebar on /secrets
- **THEN** a 6-digit code and a countdown are shown with a copy button
- **AND** the seed text is shown nowhere on the page
- @e2e exclude covered by tests/components/SecretDetailSidebar.loginTotpPasskeys.spec.js 'shows the code from the seed, never the seed itself' and 'never puts the seed in the page through the real code display' (a six-digit code is rendered, the seed, the otpauth link and the secret parameter are nowhere in the page), tests/components/TotpDisplay.spec.js 'renders a one-time code + countdown for a valid seed while unlocked' (the countdown) and tests/components/TotpDisplay.reprompt.spec.js 'hands the guard to the copy button, and shows the code at once without a guard' (the copy button) (vitest, run green locally)

#### Scenario: A malformed seed

- **GIVEN** a login whose `totp` field holds text that is not a TOTP URI or base32 secret
- **WHEN** the user opens the login
- **THEN** the code row shows that the seed is invalid and shows no code
- @e2e exclude covered by tests/components/TotpDisplay.spec.js 'shows the invalid state and never a code for an unparseable seed' (vitest, run green locally)

### Requirement: The seed and the code stay in browser memory

The seed, any key derived from it and the code MUST NOT be sent to the server or kept in browser storage, and MUST be discarded on lock, as for the Authenticator item.

#### Scenario: Locking the vault while a code is shown

- **GIVEN** a vault user viewing the live code of a login
- **WHEN** the vault locks
- **THEN** the seed and the code are discarded from memory
- **AND** neither was sent to the server or written to browser storage
- @e2e exclude covered in part by tests/components/TotpDisplay.spec.js 'discards all TOTP state when the vault locks' (the code, the parameters and the timer are gone after a lock; skipping the discard makes it fail) and 'does not write the seed or code to browser storage' (no setItem); no test asserts that nothing was sent to the server (vitest, run green locally)

### Requirement: A login carries its own passkeys

The system MUST let a login hold passkeys in its own `passkeys` field, RSA-encrypted in the browser like the other value fields, with the same null, `''` and ciphertext states as `totp`. The plaintext MUST be a JSON array of credential objects, each in the canonical credential schema a standalone passkey item holds in its `key`. Passkeys MUST NOT be typed into the web app; they are created by a passkey provider or an import.

#### Scenario: The passkeys field of a login

- **GIVEN** a login whose `passkeys` field holds one credential
- **WHEN** the web app decrypts the field
- **THEN** the plaintext is a JSON array with one entry in the canonical credential schema
- **AND** the create and edit dialogs offer no field to type a passkey

### Requirement: The passkeys of a login are listed without private keys

The detail sidebar MUST list a secret's passkeys, for any type whose row holds a value, with relying party, user name and created date, and MUST NOT show or offer to copy any passkey's private key, in any mode.

#### Scenario: A vault user sees the passkeys of a login

- **GIVEN** a login whose `passkeys` field holds two credentials
- **WHEN** the user opens it in the secret detail sidebar
- **THEN** both passkeys are listed with relying party, user name and created date
- **AND** no private key, masked or otherwise, and no copy action for one is shown
- @e2e exclude covered by tests/components/PasskeyList.spec.js 'lists each passkey by site, account and date, never its private key' (a list of two shows site, account and date, no private key, no reveal and no copy) (vitest, run green locally)

### Requirement: A passkey can be deleted from a login

Where the holder may edit the login, each passkey MUST have a Delete action behind a confirmation; confirming MUST save every other entry exactly as stored, or `''` when none remain. After a delete, keyboard focus MUST move to the passkey list when passkeys remain, and otherwise to the Edit button or the detail itself. When a partner organisation the login is shared with stops the save (federated-sharing, "An unreachable partner stops the save unless the user saves without them"), nothing MUST be deleted, and the error MUST name each such partner with its own reason and ask the user to try again later.

#### Scenario: A vault user deletes one passkey

- **GIVEN** the owner of a login with two passkeys
- **WHEN** the owner chooses Delete on the first and confirms
- **THEN** the login is saved with only the second passkey, byte for byte as before
- **AND** cancelling the confirmation instead leaves both passkeys stored
- @e2e exclude covered by tests/components/PasskeyList.spec.js 'asks first, then emits the others exactly as stored' (Delete asks first, then emits the other entry exactly as stored) and tests/components/PasskeyList.more.spec.js 'deletes nothing when the confirmation is cancelled' (vitest, run green locally)

#### Scenario: A partner stops the passkey delete
@e2e exclude Covered by tests/components/SecretDetailSidebar.loginTotpPasskeys.spec.js 'names why it stopped for a partner with outbound_disabled, without offering to save without them' (the stopped save leaves the stored passkeys as they were, and the error reads 'An administrator turned off sharing with these partner organisations: bob@partner. The passkey was not deleted. Try again later.') (vitest).

- **GIVEN** the owner of a login with two passkeys, shared with Bob on `cloud.partner.example`, to which outbound sharing is turned off
- **WHEN** the owner deletes the first passkey and confirms
- **THEN** both passkeys MUST stay stored
- **AND** the error MUST say that sharing to Bob's organisation is turned off and that the passkey was not deleted

### Requirement: Use-only and read-only copies of a login keep the seed and private keys hidden

On a use-only copy, the web app MUST show and allow copying the current code and MUST list the passkeys by their metadata, and MUST NOT show the seed or any passkey private key. On view-only, read-only and federated read-only copies, the code and passkey rows MUST follow the login's existing rules: no Delete action on a passkey and no editing of the seed.

#### Scenario: A use-only recipient copies the code

- **GIVEN** Bob with a use-only copy of a login that holds a seed and a passkey
- **WHEN** he opens it in the secret list at /secrets
- **THEN** he can see and copy the current code
- **AND** the passkey is listed with relying party, user name and created date
- **AND** neither the seed nor the private key is shown, and no Delete action is offered
- @e2e exclude covered in part by tests/components/SecretDetailSidebar.loginTotpPasskeys.spec.js 'a use-only copy shows the code and lists the passkeys, without Delete' (the code row and both passkeys show, no seed, no private key, no Delete; the test mounts the detail sidebar, not the secret list at /secrets, and does not press the copy button) (vitest, run green locally)

### Requirement: Version history keeps the code and passkeys

Each version of a secret MUST carry its `totp` and `passkeys` values, and restoring a version MUST restore both. The version details view MUST show only "Authenticator key set" for a version that holds a seed, never the seed, and MUST list a version's passkeys by their metadata only.

#### Scenario: Restoring a version restores the seed

- **GIVEN** a login whose seed was removed after version 3 was saved
- **WHEN** the owner restores version 3
- **THEN** the login holds version 3's seed again and shows a code
- @e2e exclude covered in part by tests/store/secretVersion.spec.js 'sends the seed and passkeys a version holds to the row and every copy' (the restore saves version 3's seed on the row and the copy, readable only by their holders); no test shows the code on screen afterwards (vitest, run green locally)

#### Scenario: Restoring a version without a seed takes the seed away

- **GIVEN** a login that had no seed when version 3 was saved, and gained one after
- **WHEN** the owner restores version 3
- **THEN** the login holds no seed, on the row, on every copy and on every partner share
- **AND** the same holds for the passkeys
- @e2e exclude covered by tests/store/secretVersion.spec.js 'takes a seed and passkeys away when the version records them as empty' (the row and every copy carry '' for both) and "clears a partner's seed when the version records none" (the partner share) (vitest, run green locally)

#### Scenario: A version from before the fields existed leaves them alone

- **GIVEN** a version saved before a secret could hold a seed or passkeys, which records neither as empty
- **WHEN** the owner restores it
- **THEN** the login keeps the seed and passkeys it holds
- @e2e exclude covered by tests/Unit/Service/SecretVersionServiceTest.php::testARestoreOfAVersionWithoutTotpOrPasskeysKeepsTheHeads (phpunit)

#### Scenario: The version details hide the seed

- **GIVEN** a version of a login that holds a seed and a passkey
- **WHEN** the owner opens its details
- **THEN** "Authenticator key set" is shown and not the seed
- **AND** the passkey is listed without its private key
- @e2e exclude covered by tests/dialogs/VersionDetailsDialog.loginFields.spec.js 'says a seed was set and never shows it, even revealed' and 'lists the passkeys by metadata, without a private key or Delete' (vitest, run green locally)

### Requirement: Every copy of a login carries the code and passkeys

The share-save of an edit, direct user shares, group shares, team-folder shares, ownership transfer, the offline cache and offline edit queue, and encryption suite migration MUST carry `totp` and `passkeys` with the other value fields, each re-encrypted for its target key in the browser. A copy of a login without a value MUST carry null, never an encrypted empty string.

#### Scenario: A shared login gets its seed on the copy
@e2e exclude Needs a second signed-in user to open the copy; covered by tests/store/sharedLoginSeed.spec.js (vitest, real crypto: the seed is encrypted for Bob with the rest of the value, and his copy computes the owner's live code) and DirectShareRegistrarTest::testTheTotpAndPasskeysOfARowReachTheCopy (phpunit: the server stores the seed ciphertext on Bob's copy).

- **GIVEN** the owner of a login with a seed shares it with Bob
- **WHEN** Bob opens his copy
- **THEN** his copy shows the same live code

#### Scenario: An edit made offline reaches the copies
@e2e exclude covered by tests/store/offlineQueue.spec.js::a login seed changed offline (keepiq#1326) replays a removal as a literal '' for the row and every copy (vitest).

- **GIVEN** an owner offline who removes the seed of a shared login
- **WHEN** the queued edit replays after reconnecting
- **THEN** the owner's row and every copy carry `totp` as `''`

### Requirement: Federated partners only receive fields they store

The web app MUST send `totp` and `passkeys` to a federated partner only when the partner advertises that it stores them. A patch that sets neither field MUST reach a partner that does not advertise them with both fields null.

#### Scenario: Renaming a login shared with an older partner

- **GIVEN** a login without a seed or passkeys, shared with a user on a federated partner on an older Keepiq release
- **WHEN** the owner renames the login
- **THEN** the patch reaches the partner with `totp` and `passkeys` both null
- @e2e exclude covered by tests/store/shareSave.valueFields.spec.js::saves to an older partner a login that holds neither, with both fields null (vitest)

### Requirement: A value for an older partner is refused

Setting a value, or newly sharing a login that already holds a value, to a partner that does not advertise the fields MUST be refused with a readable message that names the Keepiq release the partner needs; the server refuses it with 409 `partner_upgrade_required`, and the web app MUST show that message for the refusal.

#### Scenario: Sharing a login with a seed to an older partner

- **GIVEN** a login that holds a seed and a federated partner on an older Keepiq release
- **WHEN** the owner shares the login with a user on that partner
- **THEN** nothing is shared
- **AND** the owner reads that the partner needs a newer Keepiq release before a login with a code or passkeys can be shared with it
- @e2e exclude covered by tests/store/shareSave.valueFields.spec.js::refuses a login with a seed for an older partner, before anything is sent (vitest)

### Requirement: Link shares leave the code and passkeys out

A public link share MUST NOT carry `totp` or `passkeys`. A link recipient decrypts the whole shared value in their browser, so carrying them would hand out the seed and the passkey private keys.

#### Scenario: A link share of a login with a seed

- **GIVEN** a login that holds a seed and a passkey
- **WHEN** the owner creates a public link share of it
- **THEN** the encrypted link payload holds neither the seed nor the passkeys
- @e2e exclude covered by tests/dialogs/ShareLinkDialog.spec.js 'carries neither the one-time code seed nor the passkeys of a login' (linkSnapshot, the payload the dialog encrypts, has no totp, passkeys, seed or key material) (vitest, run green locally, mutation caught)

### Requirement: New items are not created as Authenticator or Passkey items

The create dialog and the default item type setting MUST NOT offer the Authenticator (`totp`) and Passkey (`passkey`) types. A saved default of either type MUST fall back to Login. Existing items of those types MUST keep showing, editing and sharing as before and MUST stay in the vault list's type filter.

#### Scenario: A saved default of Authenticator

- **GIVEN** a user whose saved default item type is Authenticator
- **WHEN** the user opens the create dialog
- **THEN** Login is preselected and Authenticator is not in the type list
- @e2e exclude covered by tests/dialogs/SecretCreateDialog.totp.spec.js::opens on Login when the saved default is Authenticator (vitest)

#### Scenario: An existing Authenticator item

- **GIVEN** a vault with an Authenticator item made before this change
- **WHEN** the user filters the vault by the Authenticator type and opens the item
- **THEN** the item is listed, shows its code and can be edited and shared

### Requirement: The vault list marks logins with a code or passkeys

A vault row whose `totp` or `passkeys` field holds a value MUST carry a small marker for each, in the list, card and table views, with a text alternative for assistive technology, and in the list and card views the row's accessible name MUST say that the item has a one-time code, passkeys, or both. The marker MUST be derived from the presence of ciphertext only, without decrypting it.

#### Scenario: A login with a code in the table view

- **GIVEN** a login that holds a seed and no passkeys
- **WHEN** the user views the vault as a table
- **THEN** the login's row shows the one-time code marker, announced as "Has a one-time code"
- **AND** no passkeys marker
- @e2e covered by tests/e2e/workflows/login-one-time-codes.spec.ts 'in the table view the login with a seed carries the one-time code marker only' (Playwright, not run in this session); unit tests tests/components/SecretListItem.spec.js (the marker carries aria-label 'Has a one-time code', no seed in the markup) and tests/views/SecretList.valueMarkers.spec.js 'marks the rows holding a code or passkeys, and only those' (vitest, run green locally)

#### Scenario: A screen reader user in the list view

- **GIVEN** a login named GitHub that holds a seed and no passkeys
- **WHEN** a screen reader user moves to its row in the list view
- **THEN** the row is announced as "Open GitHub, has a one-time code"
- @e2e covered by tests/e2e/workflows/login-one-time-codes.spec.ts 'in the list view a login with a seed is announced as having a one-time code' (Playwright, not run in this session)

### Requirement: Password health ignores seeds and passkeys

The password health analysis MUST NOT decrypt, score, reuse-match or breach-check a secret's `totp` or `passkeys` value; it reads only `key`.

#### Scenario: A login with a seed in a health run

- **GIVEN** a login with a password and a seed
- **WHEN** password health runs
- **THEN** only the password is analysed
- @e2e exclude covered by tests/store/health.spec.js::never decrypts a login's totp seed or passkeys, only its key (keepiq#1326) (vitest)

### Requirement: The login fields wait for a server that stores them

The web app MUST offer the Authenticator key field and the passkey Delete action only when the server declares, in the `loginValueFields` initial state, that it stores `totp` and `passkeys`; the read-only code and passkey rows depend only on the row holding a value. No new Nextcloud OCP interface is used; session and user handling are those of the existing secret views.

#### Scenario: A web app served by an older server

- **GIVEN** a web app served by a server that does not declare `loginValueFields`
- **WHEN** the user opens the create dialog for a login
- **THEN** no Authenticator key field is shown
- @e2e exclude covered by tests/dialogs/SecretCreateDialog.totp.spec.js::shows on a login only, and only when the server stores it (vitest)

### Requirement: The partner release comes from the server

The web app MUST keep no release number of its own: the release that first stored the fields, named in the message for a partner that must upgrade, comes from the `loginValueFields` initial state.

#### Scenario: The release named for an older partner
@e2e exclude Covered by tests/vitest/partner-upgrade-release.spec.js 'names the release the loginValueFields initial state declares' and 'follows a server that declares another release, with no number of its own' (a 409 partner_upgrade_required is worded with the initial state's release) and tests/components/FederatedShareForm.spec.js 'says an older partner cannot store it, and sends nothing' (vitest).

- **GIVEN** a server whose `loginValueFields` initial state names the release that first stored the fields
- **WHEN** a share to an older partner is refused with 409 `partner_upgrade_required`
- **THEN** the message names that release

### Requirement: Import and export keep a login's code and passkeys on it

An import MUST put a one-time code and passkeys found with a login on that login's own `totp` and `passkeys` fields, encrypted in the browser like the other value fields, and MUST NOT create separate `(TOTP)` or `(passkey)` items. Passkeys MUST be stored as a JSON array in the canonical credential schema. A row without a code or passkeys MUST send neither field.

#### Scenario: A Bitwarden login with a code and a passkey
@e2e exclude Covered by tests/store/import.spec.js 'imports a Bitwarden login with its code and passkeys as one encrypted item (keepiq#1327)' (one login row, no extra rows, totp and passkeys posted only as ciphertext that decrypts to the seed and credential) (vitest).

- **GIVEN** a Bitwarden JSON export with a login that has a `totp` and one complete `fido2Credentials` entry
- **WHEN** the user imports it
- **THEN** one login is created whose encrypted `totp` holds the seed and whose encrypted `passkeys` holds the credential
- **AND** no `(TOTP)` or `(passkey)` item is created

### Requirement: An import accepts only a seed the TOTP parser reads

A seed MUST go on `totp` only when the TOTP parser reads it, an `otpauth://totp/` URI or a base32 secret, normalised as the create dialog stores an entered key; any other value (a Steam code, an HOTP URI, junk) MUST stay an additional field in Bitwarden, CSV and KeePass imports, and MUST be rejected with a reason in a CXF import.

#### Scenario: A Steam code in a Bitwarden login

- **GIVEN** a Bitwarden login whose `totp` is `steam://` followed by a secret
- **WHEN** the user imports it
- **THEN** the login has no `totp` value and the Steam code is kept as an additional field named `totp`
- @e2e exclude covered by tests/vitest/import-parsers.spec.js 'keeps a seed that is no authenticator key as an additional field' (the Steam code gives no totp and stays the additional field totp) and tests/vitest/bitwarden-json.golden.spec.js (the golden record holds the Steam row with only that additional field) (vitest).

### Requirement: Seed parameters given one by one become one seed

Seed parameters given one by one (CXF 1.0 `secret`, `period`, `digits`, `algorithm`; KeePass `TimeOtp-*`) MUST be stored as the bare base32 secret when period, digits and algorithm are 30, 6 and SHA1 and no issuer or account is given, and as an otpauth URI carrying them otherwise, so the code display keeps its issuer and account. KeePass parameter strings folded into the seed MUST NOT also stay additional fields.

#### Scenario: A KeePass seed with a 60-second period

- **GIVEN** a KeePass XML export with an entry holding `TimeOtp-Secret-Base32` and `TimeOtp-Period` of 60
- **WHEN** the user imports it
- **THEN** the login holds an otpauth URI with that secret and a period of 60 in `totp`
- **AND** the `TimeOtp-*` strings are not among its additional fields
- @e2e exclude covered by tests/vitest/import-parsers.spec.js 'folds KeePass TimeOtp parameters into the seed and consumes them' (an otpauth URI with the secret and period 60, and no additional fields left) (vitest).

### Requirement: An unusable CXF seed is rejected

A CXF TOTP with an algorithm or digit count the code generator cannot use MUST be rejected with a reason, never stored as a wrong code; KeePass strings of such a seed stay additional fields.

#### Scenario: A CXF TOTP with an unknown algorithm

- **GIVEN** a CXF item with a login and a TOTP whose `algorithm` is not `sha1`, `sha256` or `sha512`
- **WHEN** the user imports it
- **THEN** the login is imported without a code
- **AND** the TOTP appears in the rejected list with a reason
- @e2e exclude covered by tests/vitest/cxf.spec.js 'rejects a CXF TOTP with an unknown algorithm or digit count, not a wrong code' (the login has no totp and the TOTP row is rejected with a reason) (vitest, run green locally)

### Requirement: Bitwarden and KeePass codes go to the entry's login

Bitwarden's `login.totp` and `login.fido2Credentials[]` and KeePass's `otp` and `TimeOtp-*` strings MUST go to the entry's login; a different second KeePass seed MUST stay an additional field. A Bitwarden login without a URI that brings passkeys MUST take the first passkey's RP id as its URL.

#### Scenario: A KeePassXC entry with a code

- **GIVEN** a KeePass XML export with an entry whose `otp` string holds an otpauth URI
- **WHEN** the user imports it
- **THEN** the entry's login holds that URI in its `totp` field and the URI is not among its additional fields
- @e2e exclude covered by tests/vitest/import-parsers.spec.js "puts a KeePass one-time-code seed on the login's totp field (keepiq#1327)" (the otp URI lands in totp and no additional field is left) (vitest).

### Requirement: A CXF item's code and passkeys go on its first accepted row

In a CXF item, whatever the order of its credentials, a TOTP or passkey credential MUST go on the item's first accepted login, else on its first accepted other row (a note or key), else on a new login with an empty password named after the item. A code or passkey MUST NOT go on a rejected row: when the item's login is rejected for its own reason (such as a missing name), they go on the new login instead.

#### Scenario: A CXF item with only a TOTP

- **GIVEN** a CXF item whose only credential is a TOTP
- **WHEN** the user imports it
- **THEN** a login with the item's title, an empty password and that seed in `totp` is created
- @e2e exclude covered by tests/vitest/cxf.spec.js 'turns an item with only a TOTP into a login carrying it' (vitest, run green locally)

#### Scenario: A CXF note carrying a code

- **GIVEN** a CXF item holding a note and a TOTP
- **WHEN** the user imports it
- **THEN** one note is created that holds the seed in `totp`
- @e2e exclude covered by tests/vitest/cxf.spec.js 'puts a code and passkeys of an item without a login on its own row' (one note row holds the seed in totp) (vitest).

### Requirement: A CXF item keeps one seed and each passkey once

The first seed of an item MUST win: an identical one is the same code, and a different one MUST land in the rejected list with a reason. A passkey with the credential id, RP id and private key of one already on the row MUST be folded in; one with the same credential id and RP id but another private key MUST land in the rejected list with a reason.

#### Scenario: A CXF item with two different TOTPs

- **GIVEN** a CXF item with a login and two TOTP credentials with different seeds
- **WHEN** the user imports it
- **THEN** the login holds the first seed
- **AND** the second appears in the rejected list with a reason
- @e2e exclude covered by tests/vitest/cxf.spec.js 'keeps the first TOTP, folds an identical one and rejects a different one' (vitest, run green locally)

### Requirement: An incomplete passkey entry is rejected

A passkey entry without a credential id, RP id or key material MUST be rejected with a reason while its login still imports. CXF passkeys MUST be read from `username` (CXF 1.0) or `userName` (earlier Keepiq exports).

#### Scenario: A CXF passkey without an RP id

- **GIVEN** a CXF item with a login and a passkey credential that has no RP id
- **WHEN** the user imports it
- **THEN** the login is imported without the passkey
- **AND** the passkey appears in the rejected list with a reason
- @e2e exclude covered by tests/vitest/cxf.spec.js 'imports the login without a passkey that has no RP id and says why' (the login imports without passkeys and the passkey is rejected with a reason; checked to fail when the RP id requirement is dropped) (vitest).

### Requirement: The import preview marks rows with a code or passkeys

The import preview and the duplicates list MUST mark a row that brings a code or passkeys.

#### Scenario: A Bitwarden login with a code in the preview

- **GIVEN** a Bitwarden JSON export with a login that has a `totp`
- **WHEN** the import wizard shows its preview
- **THEN** the login's row carries the one-time code marker
- @e2e exclude covered by tests/vitest/import-parsers.spec.js 'maps login items incl. TOTP + folder, rejects non-login items' (the Bitwarden login's seed lands on the row's totp field) and tests/dialogs/ImportWizardDialog.spec.js 'marks a preview row that brings a code or passkeys along (keepiq#1327)' (a row with a totp carries the one-time code marker) (vitest, run green locally, mutation caught)

### Requirement: A CXF export keeps a login's code and passkeys in its item

A CXF export MUST write a login's code and passkeys as credentials of that login's own CXF item, in the CXF 1.0 shape (TOTP: base32 `secret`, `period`, `digits`, lower-case `algorithm`, and `username` and `issuer` when the URI names them; passkey: `username`), so that a re-import gives the same login back with the same code.

#### Scenario: A CXF round trip

- **GIVEN** a login with a password, a seed and two passkeys
- **WHEN** the user exports it as CXF and imports the file again
- **THEN** one login comes back with the same password, seed and passkeys
- @e2e exclude covered by tests/vitest/cxf-passkey-roundtrip.spec.js::re-imports a login with a code and passkeys as that one login (vitest)

### Requirement: A CXF export reports what it cannot carry

A CXF export MUST report a stored code or passkey it cannot export in the unmapped-item list, and the counter and transports loss once per secret. Standalone Authenticator and Passkey items MUST keep exporting as items of their own; on re-import they come back as logins.

#### Scenario: Exporting a standalone Authenticator item

- **GIVEN** a vault with an Authenticator item made before this change
- **WHEN** the user exports the vault as CXF
- **THEN** the item is exported as a CXF item of its own
- **AND** importing the file again gives a login that holds its seed
- @e2e exclude covered by tests/vitest/cxf.spec.js::exports a standalone TOTP item as an item of its own, in the CXF 1.0 shape and ::turns an item with only a TOTP into a login carrying it (vitest)

### Requirement: Backups, the GDPR package and CSV carry the code

The encrypted backup and the GDPR package MUST carry both fields when they are set, and a backup restore MUST put them back on the login. The plaintext CSV export MUST write a login's seed in a `totp` column that the generic CSV import maps back; it has no column for passkeys and leaves them out, which `docs/importing.md` and `docs/gdpr.md` state.

#### Scenario: A backup restore

- **GIVEN** an encrypted backup of a login with a seed and passkeys
- **WHEN** the user restores it
- **THEN** the restored login holds the same seed and passkeys
- @e2e exclude covered by tests/vitest/import-backupParser.spec.js::reads a login's code and passkeys back from the backup (keepiq#1327) (vitest), and tests/vitest/export-serializer.spec.js (the backup payload carries the login's own totp) (vitest)

#### Scenario: A CSV round trip of a code

- **GIVEN** a login with a seed
- **WHEN** the user exports a plaintext CSV and imports it as a generic CSV
- **THEN** the `totp` column is mapped to the Authenticator key and the login holds the same seed
- @e2e exclude covered by tests/vitest/import-parsers.spec.js::round-trips the totp column through the generic CSV import (vitest)

### Requirement: A clone of a login carries neither the code nor the passkeys

Cloning a login MUST NOT copy its `totp` seed or its `passkeys` into the new secret. The create dialog opened by Clone MUST start with an empty authenticator key and MUST say that passkeys and the one-time code are not copied. A user who wants the same code on the copy enters the key on it themselves. Print never shows the seed or a passkey private key (D4 of `vault-item-clone-preview-and-print`).

#### Scenario: A login with a seed and passkeys is cloned
@e2e exclude Covered by tests/dialogs/SecretCreateDialog.clone.spec.js 'a clone of a login with a seed and passkeys saves neither' and 'starts from the source and says what is not copied' (create body has no totp or passkeys; clone note says passkeys and the one-time code are not copied) (vitest).
- **GIVEN** a login that holds a seed and one passkey
- **WHEN** the user clones it and saves the copy
- **THEN** the create request carries no `totp` and no `passkeys`
- **AND** the dialog said that passkeys and the one-time code are not copied

### Requirement: The Passkey type filter also finds logins with passkeys

When the vault list is filtered on the built-in Passkey type, the list and its total MUST also hold the logins whose `passkeys` field holds ciphertext. The server MUST decide this from the presence of ciphertext only, as the vault list marker does, without decrypting it and without storing a new plaintext flag. Every other type filter keeps matching on the type alone.

#### Scenario: Filtering on Passkey
- **GIVEN** a standalone Passkey item and a login with one passkey
- **WHEN** the user filters the vault on Passkey
- **THEN** both are listed and the total is 2

#### Scenario: Filtering on another type
- **GIVEN** a login with one passkey
- **WHEN** the user filters the vault on Login
- **THEN** the login is listed because of its type, and no other row is added for holding passkeys
