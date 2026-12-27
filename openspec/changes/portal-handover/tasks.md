# Tasks: portal handover

Ruben accepted design D1 on 12 Dec 2026 (ADR-008). Building starts after `client-organisation-scope` is built. `handover-hardening` must pass before real client secrets go in.

## 0. Before building

- [x] 0.1 Write the ADR-003 amendment (`openspec/architecture/adr-008-server-mediated-handover-release.md`): the one exception to always end to end, its limits (chosen fields, one reveal, at most 30 days, ICrypto-wrapped while pending, deleted on every end), the trade-off of design D1 and the planned device-key upgrade. ADR-003 and the ADR index link to it.
- [ ] 0.2 Agree the contract in `portaliq-contract.md` with the portaliq lane; note any change in both repos.

## 1. Storage and sealing

- [x] 1.1 Migration for `keepiq_handovers` and `keepiq_handover_items` with `ISchemaWrapper` (design D2). Verify: migration test.
- [x] 1.2 `HandoverSealer`: wrap with `ICrypto`, unwrap, open AES-256-GCM with the item's additional data, `sodium_memzero`, `#[\SensitiveParameter]` (REQ-PHO-003). Verify: `HandoverSealerTest` and a WebCrypto to PHP round-trip test.
- [x] 1.3 Browser sealing in the handover form, reusing ephemeral send's AES-GCM code; field picker; the note check against the item values (REQ-PHO-003, 011). Verify: vitest.

## 2. Staff side

- [x] 2.1 `HandoverService::create` with recipient and permission checks from `client-organisation-scope`, fixed reveal count, expiry choices, V1 item types only (REQ-PHO-001, 002, 012). Verify: `HandoverServiceTest`.
- [x] 2.2 Revoke, resend, remind with the 24-hour limit (REQ-PHO-007, 009). Verify: `HandoverServiceTest`.
- [x] 2.3 Handover form after conduction/CnKqHandover (CnDetailPage layout, NcSelect with `inputLabel`), entry from the vault item and from a Klanten menu entry. Verify: the Playwright test for REQ-PHO-001 replaces its `@e2e exclude` line.

## 3. Portal side in keepiq

- [x] 3.1 `PortalAssertionVerifier` (HS256, portaliq secret, issuer, use, lifetime, `jti` once for reveals) (REQ-PHO-005). Verify: `PortalAssertionVerifierTest`.
- [x] 3.2 `PortalHandoverController` list, reveal, log, all 404 on any failure, `IThrottler` per subject and IP, `Cache-Control: no-store` (REQ-PHO-004, 005, 006). Verify: `PortalHandoverControllerTest` including two parallel reveals.
- [x] 3.3 `ExpireHandoversJob` hourly and expiry at access (REQ-PHO-008). Verify: `ExpireHandoversJobTest`.
- [x] 3.4 `PortalHandoverNoticeEvent` and staff notifications (REQ-PHO-010). Verify: `HandoverServiceTest` payload assertion.
- [x] 3.5 Audit event classes and the `portal_subject` actor type (secret-audit-trail delta). Verify: `AuditServiceTest`.
- [x] 3.6 Guard test that the portal endpoints write no OpenRegister object (integration-boundary delta).
- [x] 3.7 `PortalContributionProvider` declaring the actions of `portaliq-contract.md` §1.

## 4. portaliq (its own lane, from `portaliq-contract.md`)

- [x] 4.1 Endpoint-read collection, sensitive relay, one-time reveal block, tab count, notice listener, `ClientContactsRequestedEvent` listener.
- [x] 4.2 Manifest pages for both portals after the boards in §3 of the contract.

Built in portaliq under portaliq#5082 (closed 27 Dec 2026); the menu count came in keepiq#2527.

## 5. Elsewhere

- [ ] 5.1 openwoo-app-config: retire `webgui/burnstore.py` and its reveal flow once the commonground Start flow creates the admin account (own repo, own PR).

## 6. Verify

- [ ] 6.1 Diff check on touched files; `composer check:strict` and `npm run lint` once before the PR.

## Build notes (feat/client-credential-handover, 13 Dec 2026)

Ticked tasks are built. Their tests are under `tests/Unit/Service/Handover`, `tests/Unit/Portal`, `tests/Unit/Controller/PortalHandoverControllerTest.php` and `tests/vitest/handover`; some test names differ from the names above. The Playwright tests that replace the `@e2e exclude` lines are not written yet: they need a running Nextcloud with listeners for the directory events.

The Playwright test `tests/e2e/workflows/handover-form.spec.ts` (27 Dec 2026) drives the staff form in a real browser. It answers the three client-directory reads in the browser, because a test stack has no app that keeps clients. It covers the fixed reveal count, the admin-account line and the administrator-only recipients. The full create with a sealed secret, and the portal-side scenarios, still carry their `@e2e exclude` lines.
