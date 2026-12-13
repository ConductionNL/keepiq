# Tasks: handover receipt and status

Starts after `portal-handover` tasks 1 to 3 are built.

## 1. keepiq

- [x] 1.1 `HandoverStatus` transition table used by every write (REQ-HST-001). Verify: `HandoverStatusTest` covering every allowed and one refused transition per state.
- [ ] 1.2 `HandoverService::confirm` and the portal `confirm` endpoint: revealer only, statement required, closes a linked rotation request (REQ-HST-002). Verify: `HandoverServiceTest`, `PortalHandoverControllerTest`.
- [ ] 1.3 Staff notifications for shown and confirmed through `INotificationManager` with a `Notifier` (REQ-HST-003). Verify: `HandoverNotifierTest`.
- [ ] 1.4 `HandoverReminderJob` for the two reminders, each once (REQ-HST-004). Verify: `HandoverReminderJobTest`.
- [ ] 1.5 Item log builder shared by the portal `log` endpoint and the staff view (REQ-HST-005). Verify: `HandoverLogTest` asserting identical lines for both readers and no vault name.
- [ ] 1.6 Staff list endpoint with tabs, search, filters, paging, actions per status, "Wacht op jou", key figures and CSV export (REQ-HST-006, 007). Verify: `HandoverListServiceTest`, `HandoverFiguresTest`.
- [ ] 1.7 The Overdrachten aan klanten page after conduction/CnKqHandovers (CnDataTable). Verify: the Playwright test replaces the `@e2e exclude` lines of REQ-HST-006.

## 2. portaliq (its own lane)

- [ ] 2.1 Confirm step on the reveal page, Done page, item log, environment log merge, status words (`portaliq-contract.md` §3).

## 3. Verify

- [ ] 3.1 Diff check on touched files; `composer check:strict` and `npm run lint` once before the PR.
