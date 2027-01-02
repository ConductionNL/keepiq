## ADDED Requirements

### Requirement: Handover status reaches the client portal live from keepiq

keepiq SHALL answer the client portal only through its own portal endpoints, only to a verified recipient of the client organisation, and only with these fields of a handover item: item id, client-facing label, type, status, sender's name and time, expiry, recipients' names, and who revealed and confirmed it and when. Board: conduction/PtCredentials, commonground/PtCredentials.

#### Scenario: The vault's own names stay in keepiq (commonground/PtCredentials)
@e2e exclude an answer-shape assertion; covered by tests/Unit/Service/Handover/PortalHandoverVaultNamesStayTest.php (phpunit: a form body that also names the vault "Omgevingen klanten" and folder "Noorderwaard" is drafted, stored and listed to the portal, and neither name is in the draft, the stored rows or the list answer, which holds the client-facing label)
- **GIVEN** an item handed over from the vault "Omgevingen klanten", folder "Noorderwaard"
- **WHEN** the portal list is answered
- **THEN** the answer holds the client-facing label and no vault name or folder

### Requirement: Handover data passes the exception gate and is stored nowhere else

keepiq SHALL NOT write handover fields to OpenRegister, to portaliq's tables or to any other store. This passes the exception gate: it modifies this capability, carries no secret material or vault structure, is scoped to the recipient's verified session, and names its fields. Board: conduction/PtCredentials.

#### Scenario: The portal reads, portaliq stores nothing (conduction/PtCredentials)
@e2e exclude a storage boundary, not a screen; covered by tests/Unit/Portal/PortalHandoverStoresNoObjectTest.php (phpunit: no handover class names OpenRegister, so nothing of a handover reaches the object store) and by portaliq tests/Unit/Controller/ContributionControllerHandoverListStoresNothingTest.php (phpunit: relaying the list writes no object, file, receipt or draft, and the audit holds no label, status or expiry)
- **GIVEN** Fatima opens Toegangsgegevens for `zuiddrecht.conduction.cloud`
- **WHEN** the OpenRegister object store and portaliq's tables are inspected afterwards
- **THEN** neither holds a handover label, status or expiry

