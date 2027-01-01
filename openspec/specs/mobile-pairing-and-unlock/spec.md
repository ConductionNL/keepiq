# Mobile pairing and unlock Specification

**Status**: done

**OpenSpec changes:**
- [clients-mobile-apps](../../changes/archive/2026-12-30-clients-mobile-apps/) _(archived 2026-12-30)_

## Purpose
The iOS and Android apps connect to a Nextcloud account through Login Flow v2, unpair cleanly, and unlock the vault with the master password, biometrics or a PIN, locking again on idle. Parity row clients-10. Manual phone checks and the store listings are tracked in ConductionNL/keepiq#2652; the iOS universal links in ConductionNL/keepiq#2909.

## Requirements

### Requirement: Pair a phone with Login Flow v2
The apps MUST connect to a Nextcloud account through Nextcloud Login Flow v2. The user types the server address, signs in on the server's own login page in the system browser, and the app receives an app password. Then it calls `POST /api/v1/extension/pair`. Manual entry of an app password MUST remain as a fallback. Up to 5 accounts can be paired on one device. The pair response MUST list the `totp-field` and `passkeys-field` capabilities; the apps MUST NOT pair a server that lacks either. An account paired before this check MUST be checked again, through the same pair call, before the app writes a login's `totp` or `passkeys`; when a capability is missing, the write MUST be refused before the write is sent, with the message pairing gives, so no code or passkey is sent to a server that would drop it.

#### Scenario: Sign in through the browser
- **GIVEN** a reachable https server
- **WHEN** the user enters its address and signs in on the login page, including two-factor
- **THEN** the app receives an app password, the pair call succeeds and the account appears in the app
- @e2e exclude covered by mobile/shared/src/commonTest/.../KeepiqClientTest.kt::loginFlowPairsWithTheGrantedAppPassword (login flow v2 grants the app password, pair succeeds, account returned) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: The user abandons the login
- **GIVEN** a started login flow
- **WHEN** the user closes the browser tab, or 20 minutes pass
- **THEN** the app stops polling and shows the address form again, with nothing stored

#### Scenario: Unsupported server
- **GIVEN** a server whose pair response reports an `apiVersion` the app does not support, or without keepiq installed
- **WHEN** the user pairs
- **THEN** the app explains what is missing and stores no account
- @e2e exclude covered by mobile/shared/src/commonTest/.../KeepiqClientTest.kt::anUnsupportedApiVersionStoresNothing (the refusal names the API version; no account stored) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: Server without a login's code and passkeys
- **GIVEN** a server whose pair response does not list `totp-field` or `passkeys-field` in its capabilities
- **WHEN** the user pairs
- **THEN** the app asks the user to have Keepiq updated and stores no account
- @e2e exclude covered by mobile/shared/src/commonTest/.../KeepiqClientTest.kt::pairingRefusesAServerWithoutLoginFields (message asks to update Keepiq; no account stored) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: An account paired earlier on a server without the fields
- **GIVEN** an account paired before the capability check, on a server whose pair response does not list `passkeys-field`
- **WHEN** a site asks the app to create a passkey, or the user removes a login's key or deletes a passkey
- **THEN** the app asks the pair call again, refuses before any key is made or the write is sent (a fresh read of the login and the pair call may go out first), and shows that Keepiq needs updating

### Requirement: Unpair removes the account everywhere
Unpairing MUST call `/api/v1/extension/unpair`, revoke the app password with `DELETE /ocs/v2.php/core/apppassword`, and delete the account's store, biometric and PIN wraps and autofill index on the device.

#### Scenario: Unpair a phone
- **GIVEN** a paired account
- **WHEN** the user unpairs it
- **THEN** the app password stops working on the server, and the system autofill no longer offers that account's logins
- @e2e exclude covered by mobile/shared/src/commonTest/.../KeepiqClientTest.kt::unpairRevokesTheAppPasswordAndWipesTheDevice (app password revoked, extension/unpair called, onWipe clears the account, nothing left in storage) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

### Requirement: Unlock with the master password
The app MUST unlock by deriving the unlock key from the master password and opening the private-key envelope on the device. The decrypted private key MUST live in memory only. When the server reports `unlockBlocked`, the app MUST explain the reason, for example that two-factor authentication must be set up first, and MUST NOT offer unlock.

#### Scenario: Wrong master password
- **GIVEN** the unlock screen
- **WHEN** the user enters a wrong master password
- **THEN** the envelope does not open, the app says so, and nothing is unlocked
- @e2e exclude covered by mobile/shared/src/commonTest/.../KeepiqClientTest.kt::aWrongMasterPasswordUnlocksNothing (WrongMasterPasswordException, no vault returned) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: Two-factor required
- **GIVEN** an account whose organisation requires two-factor and the user has none
- **WHEN** the user opens the app
- **THEN** the app says two-factor must be set up in Nextcloud first, and shows no unlock field
- @e2e exclude covered by mobile/shared/src/commonTest/.../KeepiqClientTest.kt::theTwoFactorBlockOffersNoUnlock (UnlockGate.Blocked two_factor_required with a two-factor message, no Ready gate) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

### Requirement: Biometric and PIN unlock
After a master-password unlock, the user MAY turn on biometric unlock or a PIN. Biometric unlock MUST wrap the unlock key with a hardware-backed key that requires the user's biometric and is invalidated when a new biometric is enrolled. A PIN MUST be 6 to 64 characters, wrap the unlock key with Argon2id, and be wiped after 5 wrong tries. Both wraps MUST be deleted when the suite's `unlockKeyEpoch` changes.

#### Scenario: Unlock with a fingerprint or face
- **GIVEN** biometric unlock turned on
- **WHEN** the user opens the app and passes the biometric prompt
- **THEN** the vault unlocks without the master password

#### Scenario: A new fingerprint is added to the phone
- **GIVEN** biometric unlock turned on
- **WHEN** someone enrols a new fingerprint or face in the system settings
- **THEN** the next unlock asks for the master password, and biometric unlock must be turned on again

#### Scenario: Five wrong PINs
- **GIVEN** PIN unlock turned on
- **WHEN** the user enters a wrong PIN five times
- **THEN** the PIN is wiped and the app asks for the master password
- @e2e exclude covered by mobile/shared/src/commonTest/.../KeepiqClientTest.kt::thePinOpensTheVaultAndFiveWrongOnesWipeIt (fifth wrong PIN: triesLeft 0 and the PIN is gone, so only the master password opens) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

### Requirement: Automatic locking
The app MUST lock after an idle time the user picks from 1, 5, 15, 30, 60 or 240 minutes (default 15), capped by the organisation's `maxIdleMinutes`. It MUST also lock when the device locks. The AutoFill extension on iOS and the autofill services on Android MUST honour the same lock state.

#### Scenario: The organisation caps the idle time
- **GIVEN** an organisation `maxIdleMinutes` of 5 and a user choice of 60
- **WHEN** the app is idle for 5 minutes
- **THEN** it locks
- @e2e exclude covered by mobile/shared/src/commonTest/.../account/IdlePolicyTest.kt::theOrganisationCapsTheUsersChoice and ::theTimerExpiresAfterTheDelayAndATouchRestartsIt (choice 60, cap 5: expires after 5 minutes) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: The phone is locked
- **GIVEN** an unlocked vault
- **WHEN** the user locks the phone
- **THEN** the vault is locked the next time the app or a fill sheet opens
