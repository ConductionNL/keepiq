## MODIFIED Requirements

### Requirement: The handover log is a row action
The portal contribution MUST declare `rowActions` on the `credentialHandovers` collection naming `revealCredential`, `credentialLog`, `confirmCredential` and `requestCredentialRotation`, and each of those actions MUST declare `rowField: itemId`, so the portal forwards the row's item id and keepiq proves the row itself. The list action MUST NOT declare a `rowField`.

#### Scenario: The log is a row action
- **GIVEN** keepiq's portal contribution
- **WHEN** the portal reads the `credentialHandovers` collection
- **THEN** its `rowActions` name `revealCredential`, `credentialLog`, `confirmCredential` and `requestCredentialRotation`, and `credentialLog` declares `rowField: itemId`

#### Scenario: The list stays a source, not a row action
- **GIVEN** the same contribution
- **WHEN** its actions are read
- **THEN** `listCredentialHandovers` declares no `rowField`
