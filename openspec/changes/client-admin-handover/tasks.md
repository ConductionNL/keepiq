# Tasks: client admin handover

## 0. Decisions on paper

- [ ] 0.1 Amend ADR-008: the exception excludes the platform `admin`, not the named client admin (REQ-ELH-001). Verify: ADR text and this change agree.
- [ ] 0.2 Reword REQ-PHO-002 in `portal-handover` (REQ-ELH-001). Verify: `openspec validate --changes --strict`.

## 1. keepiq

- [ ] 1.1 Item type `environment-login` with fields username, password, url; refuse username `admin`, expiry above 7 days and confirmation off (REQ-ELH-001, REQ-ELH-002). Verify: `HandoverServiceTest`.
- [ ] 1.2 The reveal screen's change-password advice for this type (REQ-ELH-002). Verify: vitest on the reveal component.
- [ ] 1.3 Secret request with the three fields per environment, created by customer service or by stackiq's machine client (REQ-ELH-003). Verify: `SecretRequestServiceTest`.
- [ ] 1.4 Default team folder per client for deposits (REQ-ELH-004). Verify: `SecretRequestServiceTest` placement case.
- [ ] 1.5 Handover form: offer a filled `environment-login` for the chosen environment (REQ-ELH-002). Verify: the Playwright test replaces the `@e2e exclude` lines.
