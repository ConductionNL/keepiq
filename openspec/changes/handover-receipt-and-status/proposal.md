---
kind: code
---

# Handover receipt and status

## Why

A handover is only done when the client has the credential in their own vault. Today keepiq has no way to know that: link shares and sends count views, but nobody confirms receipt, the sender is not told a link was opened, and there is no list of what went to whom. The boards make the status the centre of both sides: staff see per item whether it is sent, shown, confirmed, expired, revoked or under rotation (conduction/CnKqHandovers), and the client sees the same lines in the portal (conduction/PtCredentials, PtCredentialDone and their commonground twins).

## What changes

- **A status model** for handover items: `sent`, `shown`, `confirmed`, `expired`, `rotation_requested`, `revoked`, with the allowed transitions written down and enforced on the server.
- **Receipt confirmation**: the contact who revealed an item confirms "Ik heb het opgeslagen" with the statement that it is in a password vault of their organisation. Recorded with who and when. It closes an open rotation request the item was the follow-up of.
- **Told when it matters**: the sender is told when an item is shown and when it is confirmed, and reminded when a shown item is not confirmed within 48 hours. The client is reminded two days before an unseen item expires.
- **One log, two readers**: the item log the client reads is the same set of lines staff read.
- **The staff list**: every handover item with its status, counters per status, search, filters per client and type, the action that fits each status, key figures over 90 days including the median time from sent to confirmed, and what waits on staff today.

## Capabilities

### New capabilities

- `handover-status`: status model and transitions, receipt confirmation, notifications and reminders, the shared item log, and the staff list.

### Modified capabilities

None.

## Impact

- **Backend**: `HandoverStatus` (transition table), `HandoverService::confirm`, `PortalHandoverController::confirm` and `log`, `HandoverReminderJob` (`TimedJob`), a staff list endpoint with filters and counters, an export of the handover log (CSV, no values).
- **Frontend (keepiq)**: the Overdrachten aan klanten list after conduction/CnKqHandovers.
- **portaliq**: Done page, confirm step on the reveal page, status words, the item log, the environment log merge (`portaliq-contract.md` in `portal-handover`).
- **Security**: confirmation proves nothing about the secret; it is the client's statement, recorded as such. Only the contact who revealed may confirm.
- **Nextcloud**: `INotificationManager` for staff, `IJobList`, `ITimeFactory`.
- **Depends on**: `portal-handover`, `client-organisation-scope`.
