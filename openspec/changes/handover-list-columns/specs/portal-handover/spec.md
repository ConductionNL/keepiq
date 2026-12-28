## ADDED Requirements

### Requirement: The handover list declares its columns
The portal contribution MUST declare `columns` on the `credentialHandovers` collection: `label`, `type`, `status` and `expiresAt`, each with a translated heading. The `type` and `status` columns MUST carry `valueLabels` for every type and every item status, translated in the language the portal asks the contribution in. No other field of a row MAY be declared as a column.

#### Scenario: The portal list shows the declared columns
@e2e exclude keepiq has no portal page of its own: portaliq draws the list, and the declaration it reads is pinned in PortalContributionProviderTest
- **GIVEN** keepiq's portal contribution for the `credentialHandovers` collection
- **WHEN** the access details page of a client portal lists a handover with four items
- **THEN** the list shows only the declared columns (the item's name, its type, its state and when it expires, plus the row actions), each with a Dutch and an English heading
- **AND** no internal field such as `fieldLabels`, `canReveal`, `rotationRequest` or `expireReason` appears as a column

#### Scenario: Types and states read as words
@e2e exclude the words are server-side value labels pinned in PortalContributionProviderTest; portaliq draws them
- **GIVEN** items of type `api_key`, `client_secret`, `password` and `login`, in the states `sent`, `rotation_requested` and `expired`
- **WHEN** the list is drawn in Dutch or in English
- **THEN** each type and state shows as a word in that language, never as the stored code
