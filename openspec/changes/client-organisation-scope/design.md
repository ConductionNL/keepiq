# Design: client organisation scope

## Context

- keepiq main `061003f6c`. Owners of a secret are `user`, team folder or `application` (`Secret::getOwnerType()`). `SecretOrganisationService` is about favourites and tags, not organisations.
- `lib/Db/BrokerMint.php` records the organisation a broker-minted credential belongs to. That organisation is a tenant of the instance, not a client of the operator.
- integriq asks keepiq for a certificate expiry through `CredentialExpiryRequestedEvent`, an in-process event defined by the asking app and answered by a listener in keepiq (integration-boundary). This change uses the same pattern in the other direction.
- portaliq signs every forwarded action with an `X-Portal-Subject` HS256 assertion carrying `sub`, `audience`, `organisation`, `trust`, `jti`, `use`, `iat`, `exp`, `iss`, plus at most one declared scope claim (portal-contribution-contract, "Frozen assertion wire format"). Its `organisation` claim is the portal's organisation, which is the operator (Conduction) on both portals, not the client.
- portaliq `client-organisation-users` (merged spec-only, #4337) makes the client administrator role the gate for everything a client changes, checked on the server (REQ-COU-001). Where the role lives (portal account, seats) is its open question Q3.

## Decisions

### D1. keepiq asks, it does not copy

keepiq keeps no list of clients, environments or contacts. At the moment it needs one it dispatches an event and takes the answer. It stores on a handover only what its own log must still show after the source changed: the client organisation id and name, the environment reference and label, and per recipient the portal subject reference and display name. This follows ADR-001 (own tables) without making keepiq a second client register.

Rejected: reading pipelinq or portaliq schemas from OpenRegister directly. That couples keepiq to two schemas it does not own and skips the role logic that lives in portaliq.

### D2. The client is a scope claim, not the assertion's organisation

The assertion's `organisation` is the operator on both portals. The client organisation reaches keepiq as the action's declared scope claim, `clientOrganisation`, resolved by portaliq on the server from the subject's own portal account (portal-contribution-contract, "An endpoint action MUST be able to receive the subject's scope from the server"). keepiq compares it with the handover's `client_organisation_id`. A missing claim means no access.

### D3. Who answers what

| Question | Event | Expected owner | Answer keepiq accepts |
| --- | --- | --- | --- |
| Which clients may this staff member hand over to | `ClientOrganisationsRequestedEvent` (staff uid) | pipelinq (clients) | list of `{id, name}` |
| Which environments does this client have | `ClientEnvironmentsRequestedEvent` (client id) | open, see Q below | list of `{ref, label}` |
| Which contacts of this client have which portal role | `ClientContactsRequestedEvent` (client id, optional subject refs) | portaliq (portal accounts, client administrator role) | list of `{subjectRef, name, role, isAdministrator, lastActive?}` |

The environment owner is the same open question as portaliq `client-environment-status` Q1 (Argo platform, stackiq installations or a new register). Until it is answered the handover form accepts a free environment label typed by staff, flagged in the audit as unverified.

### D4. The role is checked twice

At handover, keepiq offers as recipients only contacts the directory marks `isAdministrator`. At reveal, confirm and rotation request, keepiq asks again for the one subject and refuses when the subject is no longer an administrator of that client. A withdrawn portal account also ends its sessions in portaliq (REQ-COU-004), so no assertion can be minted for it, but keepiq does not rely on that alone.

### D5. Fail closed, stay independent

No listener, an exception in a listener, a malformed row, or a row without an id: keepiq treats the answer as empty, logs a warning with the event name, and offers nothing. The rest of keepiq works without pipelinq or portaliq (ADR-006).

### D6. Staff permission

Handing over is widening the audience of a secret, so the rule of link sharing applies: the staff member must be able to create a link share for the item (owner, or active delegate). On top of that they must be in a group listed in `handover_staff_groups`. An empty setting means nobody may hand over.

## Risks

- A listener in another app decides who can receive a secret. A bug there widens the audience. Mitigation: keepiq validates shape, re-checks at reveal, and every recipient set is in the audit with the names as they were.
- Pipelinq client ids and portaliq organisation references must be the same identifier. To verify with both apps before building (task 0.2).

## Open questions (for Ruben)

- Q1. Who owns a client's environments (same as portaliq CES Q1)?
- Q2. Is the client administrator role the right gate, or does credentials need its own portal permission (for example a technical contact who is not an administrator)?
- Q3. Do commonground.nu clients get their own pipelinq organisation, or do both portals share Conduction's client list (portaliq ledger question)?
