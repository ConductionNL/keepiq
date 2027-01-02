## ADDED Requirements

### Requirement: Recovery officers are picked from a list of users

The admin section MUST offer the officers as a multi-select over Nextcloud users, searched by name, and MUST NOT offer a free-text field for user ids.

#### Scenario: Officers are picked from a list
@e2e exclude component behaviour; covered by AccountRecoverySection.spec.js (vitest).
- **GIVEN** an administrator on the "Account recovery" section of the Keepiq admin settings
- **WHEN** they open the officers field
- **THEN** it MUST be a multi-select that searches users by name and shows each pick with display name and user id
- **AND** the comma-separated text field MUST be gone

#### Scenario: Only users with a vault can be picked
@e2e exclude component behaviour; covered by AccountRecoverySection.spec.js (vitest).
- **GIVEN** `olga` has an active encryption suite and `piet` has none
- **WHEN** the administrator searches for both
- **THEN** `olga` MUST be pickable and `piet` MUST be shown as not available, with the reason that he has not set up a vault yet

#### Scenario: The threshold follows the picks
@e2e exclude component behaviour; covered by AccountRecoverySection.spec.js (vitest).
- **GIVEN** two picked officers
- **WHEN** the administrator sets the required approvals
- **THEN** the field MUST accept 1 to 2 and say so, and saving a higher number MUST NOT be possible

#### Scenario: Stored officers are shown
@e2e exclude component behaviour; covered by AccountRecoverySection.spec.js (vitest).
- **GIVEN** officers were saved earlier
- **WHEN** the section loads
- **THEN** they MUST appear as picks with their display names, and an officer whose account no longer exists MUST be marked
