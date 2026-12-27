# Tasks: client organisation scope

Ruben decided the open questions on 12 Dec 2026 (design.md, Decisions).

## 0. Before building

- [x] 0.1 Agree the three event classes and their answer shapes with the pipelinq and portaliq lanes; record the agreed shapes in `docs/integration-client-directory.md`. Recorded 26 Dec 2026 from the three answering listeners as built.
- [x] 0.2 Establish the client identifier: the pipelinq `client` uuid, carried as the portaliq claim `clientOrganisation` (design D7, checked 12 Dec 2026). The stamping is portaliq task 2.2.

## 1. keepiq

- [x] 1.1 Add `ClientOrganisationsRequestedEvent`, `ClientEnvironmentsRequestedEvent` and `ClientContactsRequestedEvent` under `lib/Event/` with typed answer setters that refuse malformed rows (REQ-COS-001, 002, 003). Verify: `ClientDirectoryEventTest`.
- [x] 1.2 Add `ClientDirectory` that dispatches the events, catches listener failures, logs a warning per failure and returns empty lists (REQ-COS-005). Verify: `ClientDirectoryTest` (no listener, throwing listener, malformed row, good answer).
- [x] 1.3 Add `ClientDirectory::assertAdministrator(clientId, subjectRef)` used by every portal endpoint (REQ-COS-004). Verify: `ClientDirectoryTest` (role removed, unknown subject, other client).
- [x] 1.4 Add the admin setting `handover_staff_groups` to `AdminSettingsService` and the admin settings page, guarded by the People and offboarding area (REQ-COS-006). Verify: `AdminSettingsServiceTest`. Built in `HandoverSettings` with the release gate section, not in `AdminSettingsService`; verified by `HandoverSettingsTest`.
- [x] 1.5 Add `HandoverPermission::canHandOver(uid, secretId)` reusing `LinkShareService`'s who-may-share rule plus the group check (REQ-COS-006). Verify: `HandoverPermissionTest`.

## 2. Other apps (their own lanes)

- [x] 2.1 pipelinq: listener answering `ClientOrganisationsRequestedEvent` with the clients the staff member may see. Merged in ConductionNL/pipelinq#5797.
- [x] 2.2 portaliq: link a client contact's portal account to its pipelinq `contact`, stamp `claims.clientOrganisation` with that contact's `client` uuid server-side (design D7), and answer `ClientContactsRequestedEvent` with the client's portal accounts and the client administrator role (portaliq `client-organisation-users`). Built in portaliq: `ClientContactLink` links the account at sign-in and writes `clientOrganisation`; `ClientContactsListener` answers.
- [x] 2.3 stackiq: an installation record carrying the pipelinq client id (fed by integriq from the platform and AIO) and a listener answering `ClientEnvironmentsRequestedEvent`. Built in stackiq, but it listened under the wrong class name and answered through a method keepiq does not have; fixed and merged in ConductionNL/stackiq#3138.

## 3. Verify

- [ ] 3.1 Diff check on touched files; `composer check:strict` once before the PR.

## Build notes (feat/client-credential-handover, 13 Dec 2026)

Ticked tasks are built. Their tests are under `tests/Unit/Service/Handover`, `tests/Unit/Portal`, `tests/Unit/Controller/PortalHandoverControllerTest.php` and `tests/vitest/handover`; some test names differ from the names above. The form's scenarios are tested end to end in `tests/e2e/workflows/handover-client-scope.spec.ts`, which answers keepiq's staff directory endpoints with what pipelinq, stackiq and portaliq would answer, because a CI instance runs keepiq alone (keepiq#2444, 27 Dec 2026). The remaining `@e2e exclude` lines name the unit test that covers the scenario, or say why it belongs to portaliq.
