## MODIFIED Requirements

### Requirement: A refused password confirmation says so in words

When the administrator's Nextcloud password is not confirmed (wrong password, or the prompt closed), the force-revoke, reinstate and re-enrol actions MUST show that the Nextcloud password was not confirmed and that nothing was changed, and MUST NOT show the library's raw text "Dialog closed".

#### Scenario: A failed password confirmation says so in words
@e2e exclude Covered by tests/store/adminSuiteRevocation.spec.js (vitest).

- **GIVEN** the force-revoke dialog with a reason and the typed suite id
- **WHEN** the administrator enters a wrong Nextcloud password in the confirmation prompt, or closes that prompt
- **THEN** the dialog MUST say that the Nextcloud password was not confirmed and that nothing was revoked
