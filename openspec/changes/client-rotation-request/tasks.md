# Tasks: client rotation request

Starts after `handover-receipt-and-status` is built. Q1 in design.md (owner of the support agreement) is still open; without an answer requests have no deadline.

## 1. keepiq

- [x] 1.1 Migration for `keepiq_rotation_requests` (design D1). Verify: migration test.
- [x] 1.2 `RotationRequestService::create` from the portal endpoint: eligibility, one open request per item, `notify` limited to administrators, item to `rotation_requested` (REQ-CRR-001, 002). Verify: `RotationRequestServiceTest`, `PortalHandoverControllerTest`.
- [x] 1.3 `ClientSupportTermsRequestedEvent` and deadline handling without an answer (REQ-CRR-003). Verify: `RotationRequestServiceTest`.
- [x] 1.4 Approval steps with the step-1 proof, step-2 statement, step-3 follow-up handover; decline with reason (REQ-CRR-004). Verify: `RotationRequestServiceTest`.
- [x] 1.5 Close on the follow-up's confirmation and mark the original replaced (REQ-CRR-005). Verify: `HandoverServiceTest`.
- [x] 1.6 `client_requested` flag reason in `RotationPolicyService` (rotation-expiry-policies delta). Verify: `RotationPolicyServiceTest`.
- [x] 1.7 Risky-event alert for `suspected_misuse` (REQ-CRR-006). Verify: `RotationRequestServiceTest`.
- [x] 1.8 The rotation request page after conduction/CnKqRotationRequest. Verify: the Playwright test replaces the `@e2e exclude` lines of REQ-CRR-004.

## 2. Other apps (their own lanes)

- [ ] 2.1 portaliq: the Rotate page and the request's progress in the list (`portaliq-contract.md`).
- [ ] 2.2 Owner of the support agreement (after Q1): listener for `ClientSupportTermsRequestedEvent`.

## 3. Verify

- [ ] 3.1 Diff check on touched files; `composer check:strict` and `npm run lint` once before the PR.

## Build notes (feat/client-credential-handover, 13 Dec 2026)

Ticked tasks are built. Their tests are under `tests/Unit/Service/Handover`, `tests/Unit/Portal`, `tests/Unit/Controller/PortalHandoverControllerTest.php` and `tests/vitest/handover`; some test names differ from the names above. The staff page's Playwright test is `tests/e2e/workflows/handover-rotation-request.spec.ts` (REQ-CRR-003 and REQ-CRR-004 on conduction/CnKqRotationRequest). The client-side scenarios are drawn by the portal, so their browser tests belong to portaliq (2.1); their `@e2e exclude` lines name the unit tests that cover keepiq's side. Still open: the warning under the note (REQ-CRR-002) is not declared in keepiq's rotation field configs.
