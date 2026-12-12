## ADDED Requirements

### Requirement: keepiq resolves client organisations from the app that owns them (REQ-COS-001)

The system MUST obtain the client organisations a staff member may hand over to by dispatching `ClientOrganisationsRequestedEvent` with the staff member's uid, and MUST accept only rows that carry a non-empty `id` and `name`. It MUST NOT keep its own list of clients. It MUST store on a handover only the client organisation id and the name as it was at that moment. Board: conduction/CnKqHandover ("Klantorganisatie", "Uit Pipelinq").

#### Scenario: Noor picks Gemeente Zuiddrecht (conduction/CnKqHandover)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** pipelinq answers the client list with Gemeente Zuiddrecht for staff member Noor de Vries
- **WHEN** Noor opens a new handover
- **THEN** the client field offers Gemeente Zuiddrecht with the line that the list comes from Pipelinq

#### Scenario: A malformed row is left out (conduction/CnKqHandover)
@e2e exclude spec first: an in-process answer with a broken row; the build change covers it in ClientDirectoryTest
- **GIVEN** an answer holding one row without an `id`
- **WHEN** keepiq reads the client list
- **THEN** that row is not offered and a warning naming the event is logged

### Requirement: keepiq resolves the environments of a client organisation from stackiq (REQ-COS-002)

The system MUST obtain the environments of one client organisation by dispatching `ClientEnvironmentsRequestedEvent` with the client organisation id, answered by stackiq from its installations, and MUST accept only rows with a non-empty `ref` and `label`. Board: conduction/CnKqHandover ("Omgeving", "De geheimen komen in het portaal bij deze omgeving te staan").

#### Scenario: The environment comes from stackiq (conduction/CnKqHandover)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** stackiq answers the installation `zuiddrecht.conduction.cloud` for Gemeente Zuiddrecht
- **WHEN** Noor has chosen Gemeente Zuiddrecht
- **THEN** the environment field offers `zuiddrecht.conduction.cloud`

### Requirement: Without an environment from stackiq no handover is sent (REQ-COS-002b)

The system MUST offer no environment and MUST refuse to create a handover when no app answers `ClientEnvironmentsRequestedEvent`, and staff MUST NOT be able to type an environment instead. Board: conduction/CnKqHandover.

#### Scenario: stackiq does not answer (conduction/CnKqHandover)
@e2e exclude spec first: an instance without stackiq; the build change covers it in ClientDirectoryTest
- **GIVEN** no app answers environments for Gemeente Zuiddrecht
- **WHEN** Noor has chosen Gemeente Zuiddrecht
- **THEN** the environment field says no environments are available and the handover cannot be sent

### Requirement: Only contacts with the client administrator role can be recipients (REQ-COS-003)

The system MUST offer as recipients only the contacts that the answer to `ClientContactsRequestedEvent` marks as administrator of that client organisation, and MUST refuse a handover whose recipient list names any other contact. Contacts without the role MUST be shown as not selectable, with their role. Board: conduction/CnKqHandover ("Contactpersonen die mogen bekijken", "Alleen contactpersonen met de rol beheer"), conduction/PtCredentials and commonground/PtCredentials ("Wie mag bekijken").

#### Scenario: Fatima and Joris can receive, Bram cannot (conduction/CnKqHandover)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** Gemeente Zuiddrecht has Fatima el Idrissi and Joris Smit with the administrator role and Bram Kok with a read role
- **WHEN** Noor opens the recipients of a handover
- **THEN** Fatima and Joris are checkable rows and Bram is shown as "geen beheerrol" and cannot be checked

#### Scenario: A crafted request naming Bram is refused (conduction/CnKqHandover)
@e2e exclude spec first: an API-level refusal the form never sends; the build change covers it in HandoverServiceTest
- **GIVEN** a create request whose recipients include Bram Kok
- **WHEN** keepiq validates it
- **THEN** the request is refused with 422 and no handover is written

#### Scenario: The client sees who may view (commonground/PtCredentials)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** Sanne de Vries and Tom Bakker are the administrators of the environment `noorderwaard.commonground.nu`
- **WHEN** Sanne opens Toegangsgegevens
- **THEN** the card "Wie mag bekijken" names Sanne de Vries and Tom Bakker

### Requirement: The recipient's role is checked again at every use (REQ-COS-004)

The system MUST ask `ClientContactsRequestedEvent` for the acting subject at every reveal, receipt confirmation and rotation request, and MUST refuse with the answer for an unknown item when the subject is not an administrator of the handover's client organisation at that moment. Board: conduction/PtCredentialReveal, conduction/PtCredentialRotate ("De vertrokken collega staat hier niet meer").

#### Scenario: A colleague who left cannot reveal (conduction/PtCredentialReveal)
@e2e exclude spec first: needs a role change between handover and reveal; the build change covers it in PortalHandoverControllerTest
- **GIVEN** a handover to Fatima and a former colleague, whose administrator role was removed on 1 December
- **WHEN** a valid assertion for the former colleague asks to reveal it
- **THEN** keepiq answers 404 and the handover stays unrevealed

### Requirement: The client organisation comes only from the verified portal claim (REQ-COS-004b)

The system MUST take the client organisation of a portal request from the `clientOrganisation` claim of a verified portal assertion, and MUST NOT read it from the request body. Board: conduction/PtCredentialReveal.

#### Scenario: A client claim in the body is ignored (conduction/PtCredentialReveal)
@e2e exclude spec first: a hand-crafted body; the build change covers it in PortalHandoverControllerTest
- **GIVEN** an assertion whose `clientOrganisation` is Gemeente Zuiddrecht
- **WHEN** the body names Gemeente Noorderwaard
- **THEN** keepiq uses Gemeente Zuiddrecht and reads nothing of Noorderwaard

### Requirement: One client identifier from pipelinq reaches keepiq through the portal (REQ-COS-007)

The system MUST use the OpenRegister uuid of the pipelinq `client` object as the client organisation id on every handover, and MUST match it against the `clientOrganisation` claim that portaliq stamps server-side on the portal account of that client's contacts; both portals MUST share this one client list. Board: conduction/PtCredentials, commonground/PtCredentials.

#### Scenario: A commonground.nu client is a pipelinq client too (commonground/PtCredentials)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** Gemeente Noorderwaard is a client in Conduction's pipelinq, and Sanne's portal account on mijn.commonground.nu carries `clientOrganisation` with that client's uuid
- **WHEN** Sanne opens Toegangsgegevens
- **THEN** she sees the items handed over to Gemeente Noorderwaard

#### Scenario: An account without the claim sees nothing (conduction/PtCredentials)
@e2e exclude spec first: a fail-closed contract; covered in PortalHandoverControllerTest
- **GIVEN** a portal account that is not linked to a pipelinq contact
- **WHEN** it opens Toegangsgegevens
- **THEN** the list is empty and no forward reaches keepiq

### Requirement: Without an answer there is no client scope (REQ-COS-005)

The system MUST treat a missing listener, an exception in a listener or an empty answer as an empty list, and MUST then offer no client organisation, no recipient and no reveal, while every other keepiq feature keeps working. Board: conduction/CnKqHandover.

#### Scenario: pipelinq is not installed (conduction/CnKqHandover)
@e2e exclude spec first: an instance without pipelinq; the build change covers it in ClientDirectoryTest
- **GIVEN** an instance where no app answers `ClientOrganisationsRequestedEvent`
- **WHEN** a staff member opens the handover page
- **THEN** the page says that no client organisations are available and offers no form
- **AND** the vault, sharing and sends work as before

### Requirement: Only named staff can hand over (REQ-COS-006)

The system MUST allow a staff member to create a handover only when they may create a link share for the secret (link-sharing, "Who May Create A Link Share") and belong to a group listed in the admin setting `handover_staff_groups`, and MUST refuse every other create with the answer for an unknown secret. An empty setting MUST mean nobody may hand over. Board: conduction/CnKqHandover ("Overdragen via het portaal").

#### Scenario: Noor is handover staff (conduction/CnKqHandover)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** Noor owns the secret "API-sleutel OpenRegister" in the vault "Omgevingen klanten" and is in the group named in `handover_staff_groups`
- **WHEN** she hands it over to Gemeente Zuiddrecht
- **THEN** the handover is created

#### Scenario: A vault user outside the group is refused (conduction/CnKqHandover)
@e2e exclude spec first: an API-level refusal; the build change covers it in HandoverServiceTest
- **GIVEN** a user who owns a secret but is not in a handover staff group
- **WHEN** they post a handover for it
- **THEN** keepiq answers 404 and writes nothing
