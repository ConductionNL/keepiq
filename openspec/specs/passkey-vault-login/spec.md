# Passkey Vault Login Specification

**Status**: done

**Standards**: WebAuthn Level 2 (`prf` extension / CTAP2 `hmac-secret`), WebCrypto (HKDF-SHA256, AES-256-GCM)
**Feature tier**: V1

**OpenSpec changes:** [passkey-vault-login](../../changes/archive/2026-07-20-passkey-vault-login/)

## Purpose

Let a Keepiq user unlock their vault passwordlessly with a platform or roaming
WebAuthn authenticator, using the authenticator's PRF output to derive a
key-encryption key that wraps a copy of the vault unlock key — an alternative
unlock envelope stored alongside the canonical master-password envelope. The
master password stays canonical and always available as a fallback, so losing the
authenticator loses no data. The design preserves ADR-003's always-E2E,
zero-knowledge model: the server never sees the master password, the plaintext
unlock key, or the raw PRF output.

Competitive context: Bitwarden is the only vendor in the category with shipped
passkey vault-login (`docs/FEATURES.md:494`), and passkeys are now a tier-1
Nextcloud-platform expectation (`docs/FEATURES.md:499`). Canonical feature
`passkey-vault-login`, Spectr demand 60, competitorCoverage 1 — open frontier.

## Requirements

### Requirement: Passkey enrollment requires an unlocked vault
The system MUST require an unlocked vault to enroll a passkey and MUST store only
the credential metadata plus a client-side-produced wrapped copy of the vault
unlock key — never the master password, the plaintext unlock key, or the raw PRF
output.

#### Scenario: Enrollment while unlocked stores a wrapped envelope


@e2e exclude Covered by tests/store/passkeyEnroll.golden.spec.js 'enrolls with a label' (the only write is POST /api/v1/passkeys with credentialId, wrappedUnlockKey, prfSalt and the attestation: no master password, no unlock key, no PRF output; 'vault locked: no key' sends nothing) and tests/Unit/Service/PasskeyServiceTest.php::testEnrollBindsCurrentEpoch and testEnrollRejectsMissingEnvelope (the credential record is persisted with its envelope) (vitest, phpunit).
- GIVEN a user with an unlocked vault and a PRF-capable authenticator
- WHEN they enroll a passkey
- THEN the system MUST persist a credential record plus an AES-256-GCM envelope
  wrapping the vault unlock key, and MUST NOT receive the master password, the
  plaintext unlock key, or the raw PRF output

### Requirement: Passwordless unlock derives the unlock key client-side
The system MUST unlock the vault from a WebAuthn assertion's PRF output —
deriving the KEK, unwrapping the vault unlock key, and importing a
non-extractable `CryptoKey` — without the master password being entered or sent
to the server.

#### Scenario: Passkey unlock opens the vault
@e2e exclude Covered by tests/store/passkeyUnlock.spec.js 'asks the authenticator for every passkey, sends the assertion to the server and unwraps the envelope it returns' and 'evaluates the PRF with the salt of the passkey that answered', tests/vitest/passkey-prf.spec.js 'the PRF-recovered raw key decrypts the same private-key blob as the master password' and tests/store/session.more.spec.js 'unlocks with the raw unlock key and uses it as the AES key' (passkey unlock unwraps the unlock key and the session reaches the same AES key and unlocked state as the master-password path) (vitest).
- GIVEN a user with an enrolled, active passkey and a locked vault
- WHEN they complete the "Unlock with passkey" ceremony
- THEN the vault MUST reach the same unlocked state as a master-password unlock

#### Scenario: The vault key is released only after a verified assertion
- GIVEN a user with an enrolled, active passkey and a locked vault
- WHEN the lock screen asks for the unlock options
- THEN the response MUST carry the challenge and the allowed credential ids but no wrapped unlock key
- AND the server MUST return the wrapped unlock key of the answering passkey only after it verified the assertion's type, challenge, origin, relying party, user presence, signature and counter
- AND any failed check MUST be refused without a wrapped unlock key

@e2e exclude An API scenario that needs a WebAuthn authenticator; covered by PHPUnit tests/Unit/Service/PasskeyUnlockTest.php with a software authenticator and vitest tests/store/passkeyUnlock.spec.js.

### Requirement: Master password remains the canonical fallback
The system MUST keep the master-password unlock envelope intact and available at
all times; a lost or removed authenticator MUST NOT cause any loss of vault data
or access.

#### Scenario: Lost authenticator loses no data
@e2e exclude Covered by tests/views/LockScreen.more.spec.js "online: offers passkey and device approval from the stores' answers" (with a passkey enrolled the master-password unlock stays offered) and tests/views/LockScreen.handleUnlock.spec.js 'online: unlocks the session, enrols, and goes to the return URL' (the master password unlocks the vault; passkey envelopes only wrap the unlock key, the vault is untouched) (vitest).
- GIVEN a user whose only enrolled authenticator is lost
- WHEN they open the lock screen
- THEN they MUST be able to unlock with their master password with no secret lost

### Requirement: Passkeys are manageable, revocable, and owner-scoped
The system MUST let a user list and revoke their enrolled passkeys; revocation
MUST delete the server-side envelope; and all passkey endpoints MUST be
authenticated and reject cross-user credential access.

#### Scenario: Revocation deletes the unlock envelope
- GIVEN a user with an active enrolled passkey
- WHEN they revoke it
- THEN the server MUST delete its envelope and the authenticator MUST no longer
  be able to unlock the vault
- @e2e exclude covered by tests/Unit/Service/PasskeyServiceTest.php::testRevokeByOwner and ::testRevokeMissingThrows (phpunit; the envelope is a column of the credential row, so deleting the row deletes it and a later unlock finds nothing)

### Requirement: PRF support is feature-detected and degrades gracefully
The system MUST feature-detect WebAuthn PRF availability at runtime and hide the
passkey option where unsupported, never blocking the master-password path.

#### Scenario: Unsupported browser shows only the master-password path
@e2e exclude Covered by tests/store/passkeyUnlock.spec.js 'offers no passkey unlock, and asks the server nothing, in a browser without support', tests/views/LockScreen.more.spec.js 'online: without a passkey offer shows only the master-password unlock' and tests/views/LockScreen.handleUnlock.spec.js 'online: unlocks the session, enrols, and goes to the return URL' (master-password unlock works) (vitest).
- GIVEN a browser or authenticator without PRF support
- WHEN the lock screen loads
- THEN the passkey option MUST NOT be offered and master-password unlock MUST work

### Requirement: Envelopes are invalidated when the unlock key changes
The system MUST mark passkey envelopes stale on a routine master-password change
and MUST delete all of an owner's passkey envelopes on a compromise-recovery
suite rotation.

#### Scenario: Compromise recovery deletes all passkey envelopes
- GIVEN a user with enrolled passkeys
- WHEN compromise recovery rotates their suite to a new RSA key pair
- THEN all their passkey envelopes MUST be deleted and re-enrollment MUST be
  required before passwordless unlock is available again
- @e2e exclude covered by tests/Unit/Service/MigrationServiceTerminationTest.php::testCompleteCallsInOrder and tests/Unit/Service/PasskeyServiceTest.php::testStalenessAndRotationHooks (phpunit)

## User Stories

- As a user, I want to unlock my vault with Touch ID / a security key so that I
  do not have to type my master password every time
- As a user, I want my master password to keep working so that losing my
  authenticator never locks me out of my secrets
- As a user, I want to see and revoke my enrolled passkeys so that I control which
  devices can open my vault
- As a user on an unsupported browser, I want the app to just show me the
  master-password screen without errors

## Acceptance Criteria

- [ ] Enrollment requires an unlocked vault; the server never receives the master password, plaintext unlock key, or raw PRF output
- [ ] Passkey unlock reaches the identical unlocked end-state as a master-password unlock
- [ ] The master password is always offered and always works; a lost authenticator causes no data loss
- [ ] Revocation deletes the server-side envelope and removes the passkey unlock option for that authenticator
- [ ] PRF is feature-detected at runtime; unsupported browsers/authenticators see only the master-password path
- [ ] Routine master-password change marks passkey envelopes stale; compromise recovery deletes them all
- [ ] All passkey endpoints are `#[NoAdminRequired]` and reject cross-user credential access

## Notes

- New table `keepiq_passkey_credentials` (own Doctrine entity/migration per ADR-001 — no OpenRegister).
- KEK = HKDF-SHA256(prfOutput, salt=credentialId, info="keepiq-passkey-kek-v1"); envelope reuses `src/crypto/envelope.js` (AES-256-GCM).
- Staleness is tracked via an `unlock_key_epoch` on the private-key wrap.
- Related specs: encryption-suites (unlock/session, master-password change), user-settings (management surface). Related ADRs: ADR-001, ADR-003.
- Related change (composes later): offline-readonly-cache (offline passkey unlock is out of scope for v1).
