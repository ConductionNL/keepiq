# Mobile vault Specification

**Status**: done

**OpenSpec changes:**
- [clients-mobile-apps](../../changes/archive/2026-12-30-clients-mobile-apps/) _(archived 2026-12-30)_

## Purpose
The apps browse, search, view, copy, create and edit vault items and folders, carry a value change to every copy, and read the vault offline. Parity row clients-10. Manual phone checks and the store listings are tracked in ConductionNL/keepiq#2652; the iOS universal links in ConductionNL/keepiq#2909.

## Requirements

### Requirement: Browse and search the vault
The apps MUST list the user's items, with their own items, shared items and team folders, and the folder tree as the web app shows them. Search MUST match names, URLs and user names on the device. The list MUST NOT decrypt secret values: it shows names and URLs, and decrypts an item when the user opens it.

#### Scenario: Find an item
- **GIVEN** an unlocked vault with 2,000 items
- **WHEN** the user types part of a name or domain into search
- **THEN** matching items appear while typing, without a server request
- @e2e exclude covered by mobile/shared/src/jvmTest/.../vault/VaultRepositoryTest.kt::searchMatchesNameAndAddressAndFoldersFollowTheTree (VaultIndex.filter on the local index, name and address) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: Open a folder
- **GIVEN** a folder with subfolders
- **WHEN** the user opens it
- **THEN** its subfolders and items are listed, in the same order as the web app

### Requirement: View and copy an item
Opening an item MUST show its fields as its type defines them, with secret values hidden until the user reveals them. Copy MUST put the value on the clipboard marked as sensitive, so the system hides its preview, and clear it after the user's clipboard timeout (default 60 seconds). A TOTP item MUST show the current code and the seconds left.

#### Scenario: Copy a password
- **GIVEN** an open login item
- **WHEN** the user taps copy on the password
- **THEN** the password is on the clipboard without a visible preview, and is cleared after the timeout
- @e2e exclude covered by mobile/shared/src/commonTest/.../vault/SensitiveClipboardTest.kt::aCopyIsMarkedSensitiveAndClearedAfterTheDefaultMinute (marked sensitive, so the system shows no preview; cleared after 60 s) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since) and mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::aPasswordIsHiddenUntilShownAndCopiesThroughTheCallback (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

#### Scenario: Use-only item
- **GIVEN** an item shared as use-only
- **WHEN** the user opens it
- **THEN** the app offers fill and copy where the share allows it, never reveal, and records the use with `POST /api/v1/secrets/{id}/used`

### Requirement: Create and edit items and folders
The apps MUST create, edit and move items and folders, and move items to the trash, through the same endpoints as the web app. Every write MUST encrypt the secret fields to the right suite's public key on the device before sending them. A write the server refuses MUST be shown as refused, never as saved.

#### Scenario: Create a login
- **GIVEN** an unlocked vault
- **WHEN** the user creates a login with a name, URL, user name and generated password
- **THEN** the item appears in the web app with the same values

#### Scenario: Edit a shared item
- **GIVEN** an item the user may edit that is shared with a team
- **WHEN** the user changes its password on the phone
- **THEN** the team members see the new password after their next sync

#### Scenario: Refused write
- **GIVEN** an item the user may only read
- **WHEN** the server refuses an edit
- **THEN** the app shows the refusal and keeps the old value
- @e2e exclude covered by mobile/shared/src/jvmTest/.../vault/VaultRepositoryTest.kt::aRefusalInsideAnHttp200IsShownAsRefusedNeverAsSaved (WriteResult.Refused with the server message, stored value unchanged) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

### Requirement: A value change reaches every copy
A change of an item's `key`, `login`, `additionalFields`, `totp` or `passkeys` MUST go through `PUT /api/v1/secrets/{id}/share-save`, as the web app and the extension save it: the row, every copy sealed to its holder's certificate, and every partner share sealed to a verified partner certificate, in one transaction or not at all (keepiq#1300). This holds for the edit form, an autofill password update and a passkey write. A change of only the name, address or folder MAY stay a plain `PUT /api/v1/secrets/{id}`. A copy whose holder has no write grade, as `GET /api/v1/secrets/{id}/write-context` grades it, MUST NOT offer Edit or passkey Delete, and any change of it but a move MUST be refused before anything is sent; while write-context has not answered, or could not, Edit and passkey Delete MUST NOT be enabled. Every item is encrypted to the same user key, so before an item is opened for edit or its passkeys are written, each value ciphertext the server sent MUST be the one the device holds for that item, after one sync, or on the passkey provider one read of the vault, when it is not yet (ADR-002); otherwise nothing is opened or written, and a failed sync is named as such. A partner share gets the whole value, so the save MUST vouch only for the fields the edit form shows in full, and fail as unverified on any other.

#### Scenario: Edit the password of a source with copies
- **GIVEN** a login the user owns, shared with two users
- **WHEN** the user changes its password on the phone
- **THEN** the save names both copies, each encrypted to its holder, and both users read the new password

#### Scenario: Edit as a team folder editor
- **GIVEN** a copy in a team folder where the user has the write grade
- **WHEN** the user changes its password on the phone
- **THEN** the save goes to the source on the version the form opened, and every copy gets the new password
- @e2e exclude covered by mobile/shared/src/jvmTest/.../vault/ShareSaveTest.kt::aWritersCopySavesThroughTheSourceOnTheVersionTheFormOpened (sourceBaseUpdatedAt = the opened version, the copy sealed with the new password) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: A copy shared to view only
- **GIVEN** a copy the user may only view
- **WHEN** the user opens it
- **THEN** the item shows no Edit and no passkey Delete, and says it is shared to view only
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::aCopySharedToViewOnlyOffersNoEditAndNoPasskeyDelete (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since) and mobile/shared/src/jvmTest/.../vault/ShareSaveTest.kt::aCopySharedToViewOnlyIsRefusedBeforeAnythingIsSent (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: A partner can't be reached
- **GIVEN** a login shared with a partner organisation that does not answer
- **WHEN** the user saves a new password
- **THEN** nothing is saved, the partner is named, and Save without them saves it for everyone else and pauses the partner share
- @e2e exclude covered by mobile/shared/src/jvmTest/.../vault/ShareSaveTest.kt::anUnreachablePartnerStopsTheSaveUntilTheUserSavesWithoutThem and ::saveWithoutThemSuspendsOnlyTheUnreachablePartner (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since), and mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::anUnreachablePartnerOffersSaveWithoutThem and ::afterSaveWithoutThemTheDetailSaysTheShareIsPaused (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

#### Scenario: An autofill update of a login shared with a partner
- **GIVEN** a login shared with a partner organisation
- **WHEN** the system autofill offers to update its password
- **THEN** the update is refused, since the partner gets the whole value and no form showed it, and the phone says the password was not updated and that the app's edit form or the web app makes the change
- @e2e exclude covered by mobile/shared/src/jvmTest/.../autofill/AutofillSaverTest.kt::aLoginWithAPartnerShareIsNotUpdatedWithoutAForm (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since) and mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/autofill/AutofillToastTest.kt::aSharedLoginsPasswordThatWasNotUpdatedIsSaid (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

#### Scenario: A value the device does not hold
- **GIVEN** an item whose ciphertext from the server differs from the one the device holds for it, also after a sync
- **WHEN** the user opens it for edit, or deletes a passkey on it
- **THEN** it is not opened or written, and the phone says the server sent a value it doesn't hold

#### Scenario: A passkey written to a login the device does not hold
- **GIVEN** a login whose ciphertext from the server differs from the one the device holds for it, also after reading the vault again
- **WHEN** a site registers a passkey that would go on it, or signs in with a passkey on it whose counter must be written
- **THEN** the new passkey goes on a new login, and the sign-in fails; nothing is written to that login
- @e2e exclude covered by mobile/shared/src/jvmTest/.../passkey/PasskeysTest.kt::aLoginTheIndexDoesNotHoldAsTheServerSentItTakesNoPasskey (new login, no share-save) and ::aCounterIsNotWrittenOnALoginWhoseKeyTheIndexDoesNotHold (sign-in fails, no share-save) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: A failed sync during the check
- **GIVEN** an item changed elsewhere since the last sync
- **WHEN** the user opens it for edit, or a site registers or signs in with a passkey on it, and the sync or the read of the vault fails
- **THEN** the edit form names the failure, such as being offline or a locked vault, and does not say the server sent a value it doesn't hold
- **AND** a passkey registration or sign-in fails with that reason, not as a conflict, and makes no new login
- @e2e exclude covered by mobile/shared/src/jvmTest/.../vault/VaultRepositoryTest.kt::aSyncThatFailsInsideTheCacheMatchIsNotCalledAConflict (edit open fails as OFFLINE or failed, never CONFLICT) and mobile/shared/src/jvmTest/.../passkey/PasskeysTest.kt::aReadAgainThatFailsMakesNoNewLoginAndIsNotAConflict (registration and sign-in fail with the read's reason, no new login) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: A card member the form does not show
- **GIVEN** a card shared with a partner organisation whose key holds a member the card form has no field for
- **WHEN** the user changes only its notes
- **THEN** nothing is saved, and the phone says to make the change in the web app

### Requirement: Offline reading
When the device is offline, the apps MUST open the vault from the local store with biometric, PIN or master-password unlock, show when it last synced, and refuse edits with a clear message. When the organisation turned offline caching off, the apps MUST say the vault needs a connection.

#### Scenario: Read a password on a plane
- **GIVEN** a synced vault and no network
- **WHEN** the user unlocks and opens an item
- **THEN** the item shows, with a note saying when the vault last synced

#### Scenario: Edit offline
- **GIVEN** no network
- **WHEN** the user tries to save a change
- **THEN** the app says edits need a connection and keeps the item unchanged
- @e2e exclude covered by mobile/shared/src/jvmTest/.../vault/VaultRepositoryTest.kt::offlineTheVaultReadsFromTheStoreAndRefusesEditsBeforeSending (Refused OFFLINE, nothing sent) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

### Requirement: A login's code on the detail screen
In the Android app, an item whose `totp` field holds a value, an Authenticator item included, MUST show its current code and the seconds left, with copy, as a standalone Authenticator item does (on an Authenticator item, under its own label next to the code of its `key`); a use-only copy MUST show and copy the code too. The seed MUST NOT be shown.

#### Scenario: A login with a code
- **GIVEN** a login with a seed in `totp`
- **WHEN** the user opens it on the phone
- **THEN** the detail screen shows the current code with its seconds left and a copy button
- **AND** the seed is not shown

#### Scenario: A use-only login with a code
- **GIVEN** a login shared as use-only that holds a seed
- **WHEN** the recipient opens it
- **THEN** the current code shows and copies

### Requirement: A login's passkeys on the detail screen
In the Android app, an item whose `passkeys` field holds credentials MUST show one row per passkey on its detail screen, with the date it was added in the phone's locale, and the account it is for, when it has one and the item holds more than one. A credential without a readable date MUST show that a passkey is saved. Passkeys MUST NOT be shown in the vault list or search, and the app MUST NOT show a passkey's private key, credential id or site. A use-only copy MUST NOT list passkeys.

#### Scenario: A login with a passkey
- **GIVEN** a login with one passkey added on 12 March 2026
- **WHEN** the user opens it on the phone
- **THEN** one passkey row reads "Added" and the date in the phone's locale, e.g. "Added March 12, 2026" in US English or "Toegevoegd op 12 maart 2026" in Dutch
- **AND** the vault list shows no passkey marker on the login
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::aPasskeyRowShowsTheDateItWasAdded and ::theVaultListShowsNoPasskeyMarker (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

#### Scenario: Two passkeys on one login
- **GIVEN** a login with passkeys for the accounts `alice` and `alice-work`
- **WHEN** the user opens it
- **THEN** each passkey row names its account next to its added date
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::twoPasskeysNameTheirAccounts (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

#### Scenario: A use-only login with a passkey
- **GIVEN** a login shared as use-only that holds a passkey
- **WHEN** the recipient opens it
- **THEN** no passkey row and no Delete is shown
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::aUseOnlyCopyShowsItsCodeButNoPasskeys (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

### Requirement: Deleting a passkey from a login
In the Android app, where the user may edit the item and the phone is online, each passkey row MUST offer Delete behind a confirmation. Deleting MUST fetch the item fresh, remove every entry with that credential id and rpId, and save the others, or `''` when none remain, sending the fetched row's `updatedAt` as `baseUpdatedAt` so a passkey added elsewhere in between is never overwritten.

#### Scenario: Deleting a passkey
- **GIVEN** a login the user may edit, with two passkeys
- **WHEN** the user deletes one and confirms
- **THEN** the login keeps only the other passkey, in the web app as well
- @e2e exclude covered by mobile/shared/src/jvmTest/.../vault/VaultRepositoryTest.kt::deletingAPasskeyKeepsTheOthersFromTheFreshRow (the share-save carries only the other passkey) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

### Requirement: Focus after deleting a passkey
In the Android app, after a passkey is deleted, focus MUST move to the next passkey row, else the Edit button: input focus for keyboard and switch users, and accessibility focus while touch exploration is on, as with TalkBack.

#### Scenario: Focus after a delete with a keyboard
- **GIVEN** a login the user may edit, with three passkeys, used with a keyboard
- **WHEN** the user deletes the second and confirms
- **THEN** input focus is on the Delete of the passkey that took its place
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::afterADeleteOnTheScreenFocusGoesToThePasskeyThatTookItsPlace (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

#### Scenario: Focus after a delete with TalkBack on
- **GIVEN** TalkBack on and a login the user may edit, with three passkeys
- **WHEN** the user deletes the second and confirms
- **THEN** accessibility focus is on the Delete of the passkey that took its place

#### Scenario: Focus after the last delete
- **GIVEN** a login the user may edit, with one passkey
- **WHEN** the user deletes it and confirms
- **THEN** focus is on the Edit button
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::afterTheLastDeleteFocusGoesToEdit (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

### Requirement: An Authenticator key on a login
In the Android app, the edit screen of a login MUST offer an Authenticator key field that takes a base32 secret or an `otpauth://totp/` URI and refuses a key the code generator cannot read before saving. The seed MUST be stored in the login's `totp` field, encrypted on the device, never in the additional fields. An edit MUST NOT send `passkeys`.

#### Scenario: Adding a key to a login
- **GIVEN** a login without a seed
- **WHEN** the user pastes an `otpauth://totp/` URI into the Authenticator key field and saves
- **THEN** the login shows the current code on its detail screen

#### Scenario: A key that gives no code
- **GIVEN** the Authenticator key field
- **WHEN** the user enters text that is neither a base32 secret nor an `otpauth://totp/` URI
- **THEN** the field shows that it is not an authenticator key and the login is not saved

#### Scenario: Editing a login without touching its passkeys
- **GIVEN** a login with a passkey
- **WHEN** the user changes only its name and saves
- **THEN** the update carries no `passkeys`, and the passkey is unchanged

### Requirement: A saved Authenticator key is write-only
In the Android app, a saved seed MUST NOT be loaded into the edit form: the field MUST show that a key is saved and offer Replace and Remove, Remove MUST send `''`, and an untouched field MUST send no `totp` value. On an item of another type whose `totp` holds a value, an Authenticator item included, the field MUST offer Remove only.

#### Scenario: Reopening a login with a saved key
- **GIVEN** a login with a seed
- **WHEN** the user opens its edit screen
- **THEN** the field shows that a key is saved, not the key, and offers Replace and Remove
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::aSavedKeyIsNeverShown (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

#### Scenario: Editing a login without touching its key
- **GIVEN** a login with a seed
- **WHEN** the user changes only its name and saves
- **THEN** the update carries no `totp`, and the seed is unchanged

#### Scenario: Removing a saved key
- **GIVEN** a login with a seed
- **WHEN** the user chooses Remove and saves
- **THEN** the update sends `totp` as `''`

#### Scenario: Another type with a key
- **GIVEN** an Authenticator item whose own `totp` holds a value
- **WHEN** the user opens its edit screen
- **THEN** that field offers Remove only
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::anotherTypeWithASavedKeyOffersRemoveOnlyOnTheEditScreen (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

### Requirement: No new Authenticator or Passkey items
The Android app MUST NOT offer the Authenticator or Passkey type for a new item (the iOS screens of this capability follow in keepiq#1353; until then iOS gets from this change only what the shared core gives it, and its edit view opens an item without decrypting a login's saved key). Existing Authenticator and Passkey items MUST keep opening, showing, filling and, for an Authenticator item, editing as before.

#### Scenario: Creating an item
- **GIVEN** an unlocked vault
- **WHEN** the user creates an item
- **THEN** the type list offers neither Authenticator nor Passkey
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::aNewItemOffersNeitherAuthenticatorNorPasskey (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

#### Scenario: An existing Authenticator item
- **GIVEN** an Authenticator item saved before this change
- **WHEN** the user opens it
- **THEN** it shows its current code as before
