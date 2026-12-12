## ADDED Requirements

### Requirement: Handover status reaches the client portal live from keepiq, never through a store

keepiq MAY answer the client portal, through its own portal endpoints and only to a verified recipient of the client organisation, with these fields of a handover item and nothing else: item id, client-facing label, type, status, sender's name and time, expiry, recipients' names, and who revealed and confirmed it and when. It SHALL NOT write any of them to OpenRegister, to portaliq's tables or to any other store, and SHALL NOT answer the vault name, a folder, the secret id, the version or a value. This passes the exception gate: it modifies this capability, carries no secret material and no vault structure (the label is chosen for the client and the vault's names stay in keepiq), is scoped to the recipient's own verified session, and names its fields here. Board: conduction/PtCredentials, commonground/PtCredentials.

#### Scenario: The portal reads, portaliq stores nothing (conduction/PtCredentials)
@e2e exclude spec first: a storage boundary; covered by a PHPUnit guard that the portal endpoints write no OpenRegister object and by the portaliq contract test
- **GIVEN** Fatima opens Toegangsgegevens for `zuiddrecht.conduction.cloud`
- **WHEN** the OpenRegister object store and portaliq's tables are inspected afterwards
- **THEN** neither holds a handover label, status or expiry

#### Scenario: The vault's own names stay in keepiq (commonground/PtCredentials)
@e2e exclude spec first: an answer-shape assertion; covered in PortalHandoverControllerTest
- **GIVEN** an item handed over from the vault "Omgevingen klanten", folder "Noorderwaard"
- **WHEN** the portal list is answered
- **THEN** the answer holds the client-facing label and no vault name or folder
