# Tasks: client organisation scope

Ruben decided the open questions on 12 Dec 2026 (design.md, Decisions).

## 0. Before building

- [ ] 0.1 Agree the three event classes and their answer shapes with the pipelinq and portaliq lanes; record the agreed shapes in `docs/integration-client-directory.md`.
- [x] 0.2 Establish the client identifier: the pipelinq `client` uuid, carried as the portaliq claim `clientOrganisation` (design D7, checked 12 Dec 2026). The stamping is portaliq task 2.2.

## 1. keepiq

- [ ] 1.1 Add `ClientOrganisationsRequestedEvent`, `ClientEnvironmentsRequestedEvent` and `ClientContactsRequestedEvent` under `lib/Event/` with typed answer setters that refuse malformed rows (REQ-COS-001, 002, 003). Verify: `ClientDirectoryEventTest`.
- [ ] 1.2 Add `ClientDirectory` that dispatches the events, catches listener failures, logs a warning per failure and returns empty lists (REQ-COS-005). Verify: `ClientDirectoryTest` (no listener, throwing listener, malformed row, good answer).
- [ ] 1.3 Add `ClientDirectory::assertAdministrator(clientId, subjectRef)` used by every portal endpoint (REQ-COS-004). Verify: `ClientDirectoryTest` (role removed, unknown subject, other client).
- [x] 1.4 Add the admin setting `handover_staff_groups` to `AdminSettingsService` and the admin settings page, guarded by the People and offboarding area (REQ-COS-006). Verify: `AdminSettingsServiceTest`.
  Built: People is now a settings area (`GET/PUT /api/settings/admin/people`, `#[AuthorizedAdminSetting(PeopleAdminSettings)]`) owning `handover_staff_groups`, a JSON list of existing Nextcloud groups (an unknown group answers 400). `HandoverStaffSection` on the People and offboarding page picks the groups. Tests: `AdminSettingsAreaTest::testPeopleStoresTheHandoverStaffGroups`, the admin payload golden, `tests/components/HandoverStaffSection.spec.js`.
- [x] 1.5 Add `HandoverPermission::canHandOver(uid, secretId)` reusing `LinkShareService`'s who-may-share rule plus the group check (REQ-COS-006). Verify: `HandoverPermissionTest`.
  Built: `lib/Service/Handover/HandoverPermission.php` (group check first, then `ShareAuthorizationService::assertMayReshare`, every refusal the same false); it reads the JSON list in app config `handover_staff_groups`, so an unset or malformed value means nobody. The writer and the admin page for that key are 1.4.

## 2. Other apps (their own lanes)

- [ ] 2.1 pipelinq: listener answering `ClientOrganisationsRequestedEvent` with the clients the staff member may see.
- [ ] 2.2 portaliq: link a client contact's portal account to its pipelinq `contact`, stamp `claims.clientOrganisation` with that contact's `client` uuid server-side (design D7), and answer `ClientContactsRequestedEvent` with the client's portal accounts and the client administrator role (portaliq `client-organisation-users`).
- [ ] 2.3 stackiq: an installation record carrying the pipelinq client id (fed by integriq from the platform and AIO) and a listener answering `ClientEnvironmentsRequestedEvent`.

## 3. Verify

- [ ] 3.1 Diff check on touched files; `composer check:strict` once before the PR.
