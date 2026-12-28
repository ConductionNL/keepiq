## ADDED Requirements

### Requirement: The handover list offers its row actions to the portal

The portal contribution MUST declare `rowActions` on the `credentialHandovers` collection naming `revealCredential`, `confirmCredential` and `requestCredentialRotation`, and each of those actions MUST declare `rowField: itemId`, so the portal forwards the row's item id and keepiq proves the row itself. The list and log actions MUST NOT declare a `rowField`.

#### Scenario: The list offers the row actions
@e2e exclude a contribution manifest, not a page; covered by tests/Unit/Portal/PortalContributionProviderTest.php::testTheListOffersTheRowActionsAndForwardsTheRowItemId
- **GIVEN** keepiq's portal contribution for the client audience
- **WHEN** portaliq reads the `credentialHandovers` collection
- **THEN** the collection declares `rowActions` `revealCredential`, `confirmCredential` and `requestCredentialRotation`, and each of those actions declares `rowField: itemId`

#### Scenario: The highlight's button opens the reveal
@e2e exclude needs portaliq and keepiq in one stack; the portal side is portaliq#5605
- **GIVEN** mijn-commonground's "Staat klaar" note with `action: revealCredential`
- **WHEN** a client employee presses "Nu bekijken"
- **THEN** keepiq's reveal opens for the handover that waits, with its trust step
