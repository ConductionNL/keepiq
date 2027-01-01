# portal-handover: delta for handover-done-record

## ADDED Requirements

### Requirement: Confirming a handover opens its own page in the portal

The portal contribution SHALL name `idField: itemId` on the `credentialHandovers` source, SHALL name that collection as the `record` of its page, and SHALL mark `confirmCredential`, and only that action, with `thenOpen: record`. No action's endpoint, fields, minimum trust or `rowField` SHALL change, and no row SHALL carry a value, a vault name or a secret id.

#### Scenario: Confirming opens the item's page
- GIVEN keepiq's portal contribution
- WHEN the portal reads the `confirmCredential` action
- THEN it says `thenOpen: "record"`, so after a 2xx answer the portal opens the row's record page

#### Scenario: A handover has a record page
- GIVEN the same contribution
- WHEN the portal reads the `credentialHandovers` collection and its page
- THEN the collection's `source` names `idField: itemId`, and the page declares the collection as its record

#### Scenario: Nothing else changes
- GIVEN the same contribution
- WHEN its actions are read
- THEN every action keeps its endpoint, fields, minimum trust and `rowField`
