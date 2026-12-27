# Tasks: handover hardening

Runs beside `portal-handover`. The gate passes before the first real client secret is handed over.

## 1. Documents

- [ ] 1.1 Write `docs/security/handover-threat-model.md` from design D1; have it reviewed by someone other than the author (REQ-HHD-002).
  - Written: `docs/security/handover-threat-model.md`. Open: the review by someone other than the author, recorded in its Review table and on the gate.
- [x] 1.2 Write `docs/security/handover-release-gate.md` with one section per gate item and its evidence (REQ-HHD-001).
- [ ] 1.3 Backup retention statement for cloud.conduction.nl (AIO) and the Argo platform (REQ-HHD-007): pending items stay in backups for the normal retention, as decided on 12 Dec 2026.

## 2. keepiq

- [x] 2.1 Admin setting `client_handover_enabled` with the gate check and immediate stop (REQ-HHD-001). Verify: `AdminSettingsServiceTest`, `PortalHandoverControllerTest`.
- [x] 2.2 Sensitive parameters, memory clearing, `key_unavailable` handling (REQ-HHD-004). Verify: `HandoverSealerTest`.
- [x] 2.3 Limits of design D3 and the throttled-reveal alert (REQ-HHD-005). Verify: `PortalHandoverControllerTest`, `HandoverServiceTest`.
- [x] 2.4 `HandoverAuditReconcileJob` (REQ-HHD-006). Verify: `HandoverAuditReconcileJobTest`.
- [x] 2.5 Retention purge and anonymisation on portal account deletion (REQ-HHD-007). Verify: `HandoverRetentionJobTest`.
- [ ] 2.6 Log scan test on a test instance (REQ-HHD-008).
  - keepiq's part runs in the unit suite: `tests/Unit/Service/Handover/HandoverRevealLogScanTest.php` sends a reveal, a lost race, a failed open and an unavailable key through the real controller, service and sealer at debug level, with exception arguments kept, and scans every log line, audit entry, notice, row change and exception trace for the value and the key. Open: the run on a test instance that also scans the web server logs and portaliq's relay log (needs portaliq task 3.2).

## 3. portaliq (its own lane)

- [ ] 3.1 CSP on reveal pages for both portals, note as text, no third-party resources; evidence in the gate (REQ-HHD-003).
- [ ] 3.2 Sensitive relay without body logging (REQ-HHD-008).

## 4. Outside review

- [ ] 4.1 External code review of sealing, release and assertion verification; penetration test of the reveal path; findings closed or accepted (REQ-HHD-009).

## 5. Verify

- [ ] 5.1 Diff check on touched files; `composer check:strict` once before the PR.

## Build notes (feat/client-credential-handover, 13 Dec 2026)

Ticked tasks are built. Their tests are under `tests/Unit/Service/Handover`, `tests/Unit/Portal`, `tests/Unit/Controller/PortalHandoverControllerTest.php` and `tests/vitest/handover`; some test names differ from the names above. The Playwright tests that replace the `@e2e exclude` lines are not written yet: they need a running Nextcloud with listeners for the directory events.
