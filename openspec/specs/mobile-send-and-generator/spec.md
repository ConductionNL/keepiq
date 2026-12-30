# Mobile Send and generator Specification

**Status**: done

**OpenSpec changes:**
- [clients-mobile-apps](../../changes/archive/2026-12-30-clients-mobile-apps/) _(archived 2026-12-30)_

## Purpose
The apps generate passwords and passphrases, create and manage a Send, and open a Send link in the app. Parity row clients-10. Manual phone checks and the store listings are tracked in ConductionNL/keepiq#2652; the iOS universal links in ConductionNL/keepiq#2909.

## Requirements

### Requirement: Generate passwords and passphrases
The apps MUST generate passwords and passphrases on the device with a cryptographically secure random source, using the same options as the web generator, and MUST meet the organisation's password policy from `GET /api/settings/policy`. The generator MUST be reachable from the item editor and on its own.

#### Scenario: Meet the organisation policy
- **GIVEN** an organisation policy of at least 20 characters with a digit
- **WHEN** the user generates a password
- **THEN** the result has at least 20 characters and a digit, and shorter lengths cannot be picked
- @e2e exclude covered by mobile/android/app/src/test/kotlin/nl/conduction/keepiq/android/ui/ScreensTest.kt::thePolicyLocksTheDigitSwitchAndRaisesTheLength (Robolectric, run green by the Mobile workflow's :android:app:testFdroidDebugUnitTest on main, run 50329479646; mobile/ unchanged since)

#### Scenario: Passphrase
- **GIVEN** the generator on passphrase
- **WHEN** the user picks 6 words
- **THEN** a passphrase of 6 words is generated without a server request
- @e2e exclude covered by mobile/shared/src/commonTest/.../generator/GeneratorVectorsTest.kt::aSixWordPassphraseHasSixListWords (generated locally from the EFF list) (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

### Requirement: Create and manage a Send
The apps MUST create a Send from text, encrypted on the device with a fresh AES-256-GCM key, with the same options as the web app: expiry, view limit and an optional password wrapped with Argon2id. The link MUST carry the key in the fragment (`#k=`) unless a password protects it. The system share sheet MUST offer the link. The user MUST be able to list and delete their Sends.

#### Scenario: Share a Send link
- **GIVEN** the Send screen
- **WHEN** the user enters text, picks one view and shares
- **THEN** the share sheet offers a link whose fragment holds the key, and the web page opens it once
- @e2e exclude covered by mobile/shared/src/jvmTest/.../send/SendServiceTest.kt::aTextSendCarriesItsKeyInTheFragmentOnly and ::theLinkOpensInTheAppOnceAndConfirmsTheView (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since)

#### Scenario: Send with a password
- **GIVEN** a Send protected with a password
- **WHEN** the recipient opens the link in a browser and enters the password
- **THEN** the text decrypts in the browser, so the server never sees the key
- @e2e exclude covered by mobile/shared/src/jvmTest/.../send/SendServiceTest.kt::aPasswordSendHasNoKeyInTheLinkAndCountsWrongPasswords (Kotlin, run green by the Mobile workflow's :shared:allTests on main, run 50329479646; mobile/ unchanged since) and tests/vitest/crypto-vectors-kotlin.spec.js::unwraps and opens a password Send the core made, with the real Argon2id (the web app's crypto opens it; vitest, run green locally)

### Requirement: Open a Send link in the app
When a Keepiq Send link is opened on a phone with the app installed, the app MAY open it, decrypting on the device as the public page does. The public web page MUST keep working for recipients without the app.

#### Scenario: Recipient without the app
- **GIVEN** a Send link and a phone without Keepiq
- **WHEN** the recipient taps the link
- **THEN** the public web page opens and decrypts it as before
- @e2e exclude covered by tests/vitest/crypto-vectors-kotlin.spec.js::opens a Send without a password from the link the core built (the public page's crypto opens a phone-made Send; vitest, run green locally)
