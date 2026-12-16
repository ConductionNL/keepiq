# Tasks: client admin handover

## 0. Decisions on paper

- [x] 0.1 Amend ADR-008: the exception excludes the platform `admin`, not the named client admin (REQ-ELH-001). Verify: ADR text and this change agree. Done in keepiq#2236 (ADR-008 "Amended 14 Dec 2026").
- [x] 0.2 Reword REQ-PHO-002 in `portal-handover` (REQ-ELH-001). Verify: `openspec validate --changes --strict`. Done in keepiq#2236 (portal-handover spec REQ-PHO-002).

## 1. keepiq

- [x] 1.1 Item type `environment-login` with fields username, password, url; refuse username `admin`, expiry above 7 days and confirmation off (REQ-ELH-001, REQ-ELH-002). Verify: `HandoverServiceTest`. Done in `HandoverDraft` (the create body's validator, before anything is written): the item carries its username and url in the clear beside the sealed fields, `admin` in any case is refused (`platform_admin`), 30 days (`expiry`) and confirmation off (`confirmation`) are refused with 422; verified in `HandoverDraftTest` (5 new cases). `HandoverDraft::TYPES` (the form's type list) is unchanged until 1.5 offers the type; the username and url are not persisted yet (1.2/1.5 show them).
- [ ] 1.2 The reveal screen's change-password advice for this type (REQ-ELH-002). Verify: vitest on the reveal component.
- [ ] 1.3 Secret request with the three fields per environment, created by customer service or by stackiq's machine client (REQ-ELH-003). Verify: `SecretRequestServiceTest`. Service done: `EnvironmentLoginRequest::create()` checks handover staff, the client and the environment (ClientDirectory), and makes a secret request for `login`, `key`, `url` through `SecretRequestService::createForUserVault()` (write once, encrypted fill, expiry and revoke unchanged); `EnvironmentLoginRequestTest`. Route done: `POST /api/handovers/organisations/{clientId}/environment-login-requests` (body `environmentRef`, 201 with the request, 404/409/422 refusals; in openapi.json). Left: stackiq's machine client calling it.
- [ ] 1.4 Default team folder per client for deposits (REQ-ELH-004). Verify: `SecretRequestServiceTest` placement case. Store and placement done: `DepositFolders` (app config map client -> team folder); the request's placeholder is filed in that folder and with none set nothing is created (409, never a personal vault); `DepositFoldersTest`, `EnvironmentLoginRequestTest`. Admin endpoint done: `GET /api/admin/handover-deposit-folders` and `PUT /api/admin/handover-deposit-folders/{clientId}` (People area admin; empty folder id clears), `DepositFoldersControllerTest`. Left: the admin page that calls it.
- [ ] 1.5 Handover form: offer a filled `environment-login` for the chosen environment (REQ-ELH-002). Verify: the Playwright test replaces the `@e2e exclude` lines.
