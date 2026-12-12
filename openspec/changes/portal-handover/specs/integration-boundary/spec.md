## ADDED Requirements

### Requirement: Handover status reaches the client portal live from keepiq

keepiq SHALL answer the client portal only through its own portal endpoints, only to a verified recipient of the client organisation, and only with these fields of a handover item: item id, client-facing label, type, status, sender's name and time, expiry, recipients' names, and who revealed and confirmed it and when. Board: conduction/PtCredentials, commonground/PtCredentials.

#### Scenario: The vault's own names stay in keepiq (commonground/PtCredentials)
@e2e exclude spec first: an answer-shape assertion; covered in PortalHandoverControllerTest
- **GIVEN** an item handed over from the vault "Omgevingen klanten", folder "Noorderwaard"
- **WHEN** the portal list is answered
- **THEN** the answer holds the client-facing label and no vault name or folder

### Requirement: Handover data passes the exception gate and is stored nowhere else

keepiq SHALL NOT write handover fields to OpenRegister, to portaliq's tables or to any other store. This passes the exception gate: it modifies this capability, carries no secret material or vault structure, is scoped to the recipient's verified session, and names its fields. Board: conduction/PtCredentials.

#### Scenario: The portal reads, portaliq stores nothing (conduction/PtCredentials)
@e2e exclude spec first: a storage boundary; covered by a PHPUnit guard that the portal endpoints write no OpenRegister object and by the portaliq contract test
- **GIVEN** Fatima opens Toegangsgegevens for `zuiddrecht.conduction.cloud`
- **WHEN** the OpenRegister object store and portaliq's tables are inspected afterwards
- **THEN** neither holds a handover label, status or expiry

