# new-device-approval Specification

## Purpose
A user unlocks a new browser or the browser extension by approving it from a device that is already unlocked, without typing the master password on the new device. The server only relays a sealed unlock key it cannot open.

## Requirements

### Requirement: A new device requests approval with a one-time key

A signed-in client whose vault is locked (the web app at /lock, or the paired browser extension) MUST be able to request approval by generating a one-time X25519 key pair, keeping the private key in memory only, and calling `POST /api/v1/device-approvals` with the public key, its client kind and a device label. The system MUST store the request with the caller's IP address and user agent and a 15 minute expiry, MUST return a request secret once, MUST raise a Nextcloud notification to the user, and MUST refuse more than three requests per user per hour.

#### Scenario: A user asks from a new laptop

- **GIVEN** a user signed in to Nextcloud on a new laptop whose Keepiq vault is locked
- **WHEN** they choose "Approve from another device" on the lock screen at /lock
- **THEN** a pending request MUST be stored with a 15 minute expiry and the laptop MUST show a verification phrase
- **AND** the user MUST receive a Nextcloud notification about the request
- @e2e exclude covered by tests/Unit/Service/DeviceApprovalCreateTest.php::testARequestIsStoredPagedAndAudited (a pending row with a 900-second expiry and a device_approval_requested notification to the user) (phpunit, run green locally) and tests/store/deviceApproval.spec.js::unlocks this session after a mocked approval and drops the one-time key (the request carries a five-word verification phrase) (vitest, run green locally)

#### Scenario: Request spam is limited
@e2e exclude API-only rate limit; covered by DeviceApprovalControllerTest::testCreationIsRateLimitedToThreeAnHour (phpunit).

- **GIVEN** a user who created three requests in the last hour
- **WHEN** a fourth `POST /api/v1/device-approvals` arrives
- **THEN** the system MUST refuse it with a rate-limit response

### Requirement: Both devices show the same verification phrase

The requesting device and the approval dialog MUST show a phrase derived from the SHA-256 of the one-time public key. The approval dialog MUST also show the device label, client kind, IP address and request time.

#### Scenario: A swapped key is visible
@e2e exclude Covered by tests/vitest/verificationPhrase.spec.js 'gives a different phrase for a swapped key' (a different public key yields a different verification phrase) (vitest).

- **GIVEN** a request whose public key was replaced on its way to the approving device
- **WHEN** the user compares the two screens
- **THEN** the phrases MUST differ

### Requirement: Approval seals the unlock key and needs proof of the master password

An unlocked user MUST be able to approve a pending request of their own from the web app only after confirming their master password or a PRF passkey. The approving browser MUST seal the raw vault unlock key to the request public key with HPKE, and MUST send only the sealed key. `POST /api/v1/device-approvals/{id}/approve` MUST require a vault-key proof from the user's active suite for purpose `approve-device` bound to the request id and the sealed key. The system MUST refuse approval of an expired, decided or foreign request.

#### Scenario: The user approves their own new laptop
@e2e exclude Server-side transition; covered by DeviceApprovalControllerTest::testApprovalStoresTheSealedKeyAndPickupReleasesItOnce (phpunit).

- **GIVEN** a user with Keepiq unlocked on their desktop and a pending request from their new laptop with matching phrases
- **WHEN** they approve in the dialog and confirm their master password
- **THEN** the request MUST become `approved` and hold a sealed unlock key
- **AND** the approve request MUST NOT contain the master password or the raw unlock key

#### Scenario: An unlocked tab cannot approve by itself
@e2e exclude Server-side guard; covered by VaultKeyProofAttributesTest::testDestructiveMethodCarriesTheGuard with data set 'approve a new device', VaultKeyProofMiddlewareTest::testAFailedProofPropagatesAsTheGuardException and VaultKeyProofMiddlewareTest::testAfterExceptionMapsTheGuardExceptionTo428 (the approve action never runs, so the request stays pending) (phpunit).

- **GIVEN** an unlocked web app session and a pending request
- **WHEN** a script calls the approve route with a sealed key but without a vault-key proof
- **THEN** the system MUST refuse the approval and the request MUST stay pending

### Requirement: Pickup is one-time and unlocks one session

The requesting client MUST fetch the result with its request secret. The system MUST return the sealed key at most once and then clear it and mark the request `consumed`. The client MUST open the sealed key with its one-time private key, unlock its session, and discard the one-time key. The unlock MUST NOT be remembered beyond that session.

#### Scenario: The new laptop unlocks

- **GIVEN** an approved request
- **WHEN** the new laptop polls `GET /api/v1/device-approvals/{id}` with its request secret
- **THEN** it MUST receive the sealed key and unlock its vault view
- **AND** a second fetch MUST return no key
- @e2e exclude covered by tests/Unit/Controller/DeviceApprovalControllerTest.php::testApprovalStoresTheSealedKeyAndPickupReleasesItOnce (the first fetch with the request secret returns the sealed key, the second answers consumed without it) (phpunit, run green locally) and tests/store/deviceApproval.spec.js::unlocks this session after a mocked approval and drops the one-time key (vitest, run green locally)

#### Scenario: The extension unlocks through approval

- **GIVEN** a paired but locked browser extension
- **WHEN** the user requests approval from the popup and approves it in their unlocked web app
- **THEN** the extension MUST unlock and list matching logins for the current site
- @e2e exclude covered by browser-extension/src/background/router.test.ts::unlocks the account once the web app approved the request (the popup asks, a key the web app's sealUnlockKey sealed to the one-time key is picked up with the request secret, and the popup ends on the unlocked screen, whose vault list is the existing matching-logins view), browser-extension/src/vault/device-approval.test.ts, browser-extension/src/crypto/device-approval.test.ts and browser-extension/entrypoints/popup/views/Unlock.test.tsx::asks for an approval, then polls until the popup closes (vitest, run green locally); a live approval needs a second signed-in device

### Requirement: Deny, expiry, audit and administrator switch

The user MUST be able to deny a pending request, after which the dialog MUST point to the Nextcloud security settings to end other sessions. The system MUST expire pending requests after 15 minutes, MUST audit creation, approval, denial, expiry and pickup with identifiers only, and MUST let an administrator turn device approval off with `device_approval_enabled`.

#### Scenario: An unknown device is denied
@e2e exclude Server-side transition; covered by DeviceApprovalControllerTest::testADeniedRequestNeverReleasesAKey (phpunit).

- **GIVEN** a pending request from a device the user does not recognise
- **WHEN** the user denies it
- **THEN** the request MUST become `denied` and no key MUST ever be released for it
- **AND** the dialog MUST offer the link to end other sessions

#### Scenario: Feature switched off

- **GIVEN** an administrator who turned device approval off
- **WHEN** a user opens the lock screen at /lock
- **THEN** the "Approve from another device" option MUST NOT be shown and the create route MUST refuse
- @e2e exclude covered by tests/views/LockScreen.more.spec.js::online: shows no device approval option when the administrator turned it off (vitest) and tests/Unit/Controller/DeviceApprovalControllerTest.php::testCreationIsRefusedWhenSwitchedOffOrMalformed (phpunit)

### Requirement: The administrator path goes through organisation account recovery

For a user enrolled in organisation account recovery, the requesting device MUST offer to file a recovery request with purpose `device` carrying its one-time key, approved by recovery officers under that capability's threshold and verification phrase. For purpose `device`, the device MUST unlock the session with the recovered private key without asking for a new master password. For a user who is not enrolled, no administrator path MUST be offered.

#### Scenario: Officers approve a device for an enrolled user
@e2e exclude Covered by tests/components/DeviceApprovalRequest.more.spec.js 'files a device-purpose request and shows its phrase' and 'unlocks the device once an officer handed the key over' (Ask your organisation instead files the request, shows the phrase to compare, and unlocks the laptop once approved), tests/store/accountRecovery.spec.js 'files with purpose device and unlocks once from the recovered key, without a password reset' (the session unlocks from the handoff opened with the request key kept in this browser) and tests/store/accountRecovery.officer.spec.js 'posts only a result sealed to the request key' (the server only ever holds the result sealed to the laptop's request key, which never leaves the browser) (vitest).

- **GIVEN** an enrolled user on a new laptop with no other unlocked device
- **WHEN** they choose "Ask your organisation instead" and the required officers approve after comparing the phrase
- **THEN** the laptop MUST unlock the vault for this session
- **AND** the server MUST never have held a key that opens the handoff

#### Scenario: Not enrolled, no administrator path

- **GIVEN** a user who is not enrolled in organisation account recovery
- **WHEN** they open the device approval screen
- **THEN** the option to ask the organisation MUST NOT be shown
- @e2e exclude covered by tests/components/DeviceApprovalRequest.more.spec.js 'administrator path: with status {enrolled:false, policy:optional} offers it: false' (the Ask your organisation button is absent for a user who is not enrolled) (vitest, run green locally)
