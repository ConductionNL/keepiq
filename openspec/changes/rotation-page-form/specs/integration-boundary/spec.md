## ADDED Requirements

### Requirement: The rotation form declares what it accepts
The portal contribution MUST declare, on the rotation actions, `fieldConfigs` for the reason, the urgency and the note, and static `optionsProviders` whose values are exactly the reasons and urgencies the rotation service accepts. A page-level action `rotateCredential` MUST post to the rotation endpoint, MUST declare no `rowField`, and MUST take `itemId` from the client's `credentialHandovers` rows through `optionsFrom`. The handover page MUST carry an action block for it.

#### Scenario: The form offers what the service accepts
- **GIVEN** keepiq's portal contribution
- **WHEN** the portal reads the rotation actions
- **THEN** the reason and urgency options carry the values `RotationRequestService` accepts, and no others
- @e2e exclude declaration only; pinned by PortalContributionTest::testRotationFormOffersWhatTheServiceAccepts

#### Scenario: The page picks the value from the client's own handovers
- **GIVEN** the same contribution
- **WHEN** the portal reads `rotateCredential`
- **THEN** it declares no `rowField`, and its `itemId` options come from the `credentialHandovers` rows
- @e2e exclude declaration only; pinned by PortalContributionTest::testPageRotationPicksTheValueFromTheHandovers
