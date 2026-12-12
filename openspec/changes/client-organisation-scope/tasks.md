# Tasks: client organisation scope

Nothing here starts before Ruben approved the design and answered Q1 to Q3 in design.md.

## 0. Before building

- [ ] 0.1 Agree the three event classes and their answer shapes with the pipelinq and portaliq lanes; record the agreed shapes in `docs/integration-client-directory.md`.
- [ ] 0.2 Verify that a pipelinq client id and the `clientOrganisation` claim portaliq resolves for a portal account are the same identifier. If not, define the mapping and who owns it.

## 1. keepiq

- [ ] 1.1 Add `ClientOrganisationsRequestedEvent`, `ClientEnvironmentsRequestedEvent` and `ClientContactsRequestedEvent` under `lib/Event/` with typed answer setters that refuse malformed rows (REQ-COS-001, 002, 003). Verify: `ClientDirectoryEventTest`.
- [ ] 1.2 Add `ClientDirectory` that dispatches the events, catches listener failures, logs a warning per failure and returns empty lists (REQ-COS-005). Verify: `ClientDirectoryTest` (no listener, throwing listener, malformed row, good answer).
- [ ] 1.3 Add `ClientDirectory::assertAdministrator(clientId, subjectRef)` used by every portal endpoint (REQ-COS-004). Verify: `ClientDirectoryTest` (role removed, unknown subject, other client).
- [ ] 1.4 Add the admin setting `handover_staff_groups` to `AdminSettingsService` and the admin settings page, guarded by the People and offboarding area (REQ-COS-006). Verify: `AdminSettingsServiceTest`.
- [ ] 1.5 Add `HandoverPermission::canHandOver(uid, secretId)` reusing `LinkShareService`'s who-may-share rule plus the group check (REQ-COS-006). Verify: `HandoverPermissionTest`.

## 2. Other apps (their own lanes)

- [ ] 2.1 pipelinq: listener answering `ClientOrganisationsRequestedEvent` with the clients the staff member may see.
- [ ] 2.2 portaliq: listener answering `ClientContactsRequestedEvent` with portal accounts of the client and the client administrator role (portaliq `client-organisation-users`).
- [ ] 2.3 Environment owner (after Q1): listener answering `ClientEnvironmentsRequestedEvent`.

## 3. Verify

- [ ] 3.1 Diff check on touched files; `composer check:strict` once before the PR.
