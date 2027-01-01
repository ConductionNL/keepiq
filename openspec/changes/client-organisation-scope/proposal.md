---
kind: code
---

# Client organisation scope

## Why

Conduction hands environment credentials (API keys, OIDC client secrets, SMTP passwords, test logins) to its clients by mail and chat today. The boards merged in design-system #1500 move that into the client portal, built on keepiq. Before keepiq can hand anything to a client it must know who the client is.

keepiq has no notion of a client organisation. A secret belongs to a user, a team folder or an application. The only organisation it records is the one on a credential the OpenRegister broker minted (`keepiq_broker_mints.organisation_id`), and that is the tenant the credential belongs to, not a client of the operator. Recipients in keepiq are Nextcloud users with a vault and a master password. A client contact on mijn.conduction.nl or mijn.commonground.nu is a portal account in portaliq, without a vault.

This change gives keepiq a client organisation scope: a client organisation, its environments and the contacts who may receive credentials, resolved from the apps that own them, never copied into a second store, and checked again at every use.

Board canon: `conduction/CnKqHandover` (step 1 "Klant en ontvangers"), `conduction/PtCredentials` and `commonground/PtCredentials` ("Wie mag bekijken").

## What changes

- **A client directory contract.** keepiq asks, in process, for three things: the client organisations a staff member may hand over to, the environments of one client organisation, and the contacts of one client organisation with their portal role. It asks through typed events that the owning apps answer: pipelinq for clients (one client list shared by both portals), portaliq for portal accounts and roles, stackiq for environments (installations, fed by integriq from the platform and AIO). keepiq stores only references and the display labels it needs for its own log.
- **Only contacts with the client administrator role can receive.** The role is read from the portal at the moment of handover and again at the moment of reveal. A contact who lost the role, or whose portal access was withdrawn, can no longer reveal.
- **Fail closed.** When no app answers, or an answer is malformed, keepiq offers no client organisation, no recipient and no reveal. keepiq stays usable on its own (ADR-006): the handover feature is simply not available.
- **Who may hand over.** A staff member may hand over a secret only when they may create a link share for it (link-sharing, "Who May Create A Link Share") and belong to a group an admin named as handover staff.

## Capabilities

### New capabilities

- `client-organisation-scope`: the client directory contract, recipient eligibility by role, the staff permission, and fail-closed behaviour.

### Modified capabilities

None. `portal-handover` (a separate change) builds on this one.

## Impact

- **Backend**: a `ClientDirectory` service that dispatches `ClientOrganisationsRequestedEvent`, `ClientEnvironmentsRequestedEvent` and `ClientContactsRequestedEvent` through `OCP\EventDispatcher\IEventDispatcher` and validates every answer; an admin setting `handover_staff_groups` in `AdminSettingsService`, guarded by the existing People and offboarding admin area (admin-scoped-roles).
- **Other apps**: pipelinq answers client organisations, portaliq answers contacts with their role, stackiq answers environments (design D3). portaliq stamps the pipelinq client id on each client contact's portal account as the claim `clientOrganisation` (design D7). Each answer is a listener in that app, the same pattern as integriq's `CredentialExpiryRequestedEvent` that keepiq answers today.
- **Data**: no new table here. References are stored on the handover in `portal-handover`.
- **Security**: recipients are decided by the server, from the owning app, at handover and at reveal. No client input names a recipient's role.
- **Nextcloud**: `IEventDispatcher`, `IGroupManager`, `IUserSession`.
- **Feature tier**: V1 (`docs/FEATURES.md`).
- **OpenConnector / integriq**: none.
- **Not in this change**: the handover itself, the portal pages, and any client-side role management (portaliq `client-organisation-users`).
