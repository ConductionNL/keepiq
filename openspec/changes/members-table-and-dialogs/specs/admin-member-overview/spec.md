## MODIFIED Requirements

### Requirement: Administrator acts on a member row

The admin settings MUST show the member overview as a full-width table in the "Members" section of the People area, with a status filter and a search field above it, and no separate "Encryption suites" or "Team offboarding" section next to it. Each row MUST offer "Offboard", which opens the team offboarding form in a dialog with the leaving user filled in, and "Revoke suite", when the user has an active suite, which opens the suite revocation form in a dialog with the suite id filled in. An action above the table MUST open the same revocation dialog with an empty suite id, so that an application-owned suite can be revoked and a revoked suite reinstated. Closing a dialog MUST return focus to the action that opened it.

#### Scenario: Members is a full-width table
@e2e exclude Covered by tests/components/MemberOverviewSection.spec.js (vitest).

- **GIVEN** an administrator on the People area of the Keepiq admin settings
- **WHEN** the page loads
- **THEN** "Members" MUST be a table with the status filter and the search field above it, a column per value and the row actions in the last column
- **AND** the page MUST NOT show a separate "Encryption suites" or offboarding card

#### Scenario: Revoke suite opens a dialog
@e2e exclude Covered by tests/components/MemberOverviewSection.spec.js 'opens the revoke dialog from a row with the member and the suite id filled in' (vitest).

- **GIVEN** `alice` has an active suite
- **WHEN** the administrator chooses "Revoke suite" on her row
- **THEN** a dialog MUST open that names `alice` and her suite id, asks for the reason and the typed suite id, shows the account recovery warning when she is enrolled, and offers the "compromised" switch
- **AND** confirming MUST run the existing force-revoke with Nextcloud password confirmation, refresh her row, and close the dialog when the revoke left nothing to read

#### Scenario: Offboard opens a dialog
@e2e exclude Covered by tests/components/MemberOverviewSection.spec.js 'opens the offboarding dialog with the row user as the leaving user' (vitest).

- **GIVEN** `bob` has a vault
- **WHEN** the administrator chooses "Offboard" on his row
- **THEN** the team offboarding form MUST open in a dialog with `bob` as the leaving user

#### Scenario: A suite without a member row can still be handled
@e2e exclude Covered by tests/components/MemberOverviewSection.spec.js 'opens the revoke dialog with an empty suite id from the by suite id action' (vitest).

- **GIVEN** an application-owned suite, or a revoked suite to reinstate
- **WHEN** the administrator chooses "Revoke or reinstate a suite by ID" above the table
- **THEN** the revocation dialog MUST open with an empty suite id field, and reinstating a revoked suite MUST stay possible

#### Scenario: The row action is never silent
@e2e exclude Covered by tests/components/MemberOverviewSection.spec.js 'gives focus back to the row action when the dialog closes' (vitest).

- **GIVEN** any member row
- **WHEN** a row action is chosen
- **THEN** focus MUST move into the opened dialog, and closing it MUST return focus to the row's action
