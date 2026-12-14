# Design: client rotation request

## Context

- `rotation-expiry-policies`: rotation flags with reasons `user_flagged`, `policy_expiry`, `suite_compromise`, `lease_revoked`, `lease_expired`; a flag resolves to `rotated` only when the secret's `key` ciphertext changed after the flag (proven mark-rotated).
- `secret-audit-trail`: risky events alert at once.
- `portal-handover`: items, recipients, follow-up handovers via `resend_of`.
- portaliq `client-support-contract` (spec only): pipelinq lacks priority, SLA targets and paused clocks (CSP Q1).

## D1. Data

`keepiq_rotation_requests`

| Field | Type | Notes |
| --- | --- | --- |
| `id` | UUID | |
| `reference` | string | `RV-<year>-<seq>`, shown to both sides |
| `item_id` | FK | the handover item the client received |
| `secret_id` | FK | from the item; never sent to the portal |
| `client_organisation_id` | string | |
| `requested_by` / `requested_by_name` | string | portal subject |
| `reason` | enum | `suspected_misuse`, `person_left`, `lost`, `periodic`, `viewed_too_late`, `other` |
| `urgency` | enum | `today`, `maintenance_window` |
| `note` | text | the client's words; never a secret |
| `notify` | JSON | subject refs of administrators who are told and who receive the follow-up |
| `deadline_at` | datetime | null when no agreement answers |
| `state` | enum | `open`, `in_progress`, `handed_over`, `closed`, `declined` |
| `step_vault_at`, `step_target_at`, `step_handover_at` | datetime | the three approval steps |
| `follow_up_handover_id` | FK | |
| `decline_reason` | text | read by the client |

## D2. Deadline

keepiq dispatches `ClientSupportTermsRequestedEvent` with the client organisation id, reason and urgency, and takes `deadlineAt` and an agreement label (for example "SLA Plus: 4 kantooruren") from the answer. With urgency `maintenance_window` the deadline is the end of the next window, also taken from the answer. Without an answer the request has no deadline and says so; it never shows an invented number.

## D3. The three steps

1. **New secret in the vault.** Staff write a new version in the vault (generator, E2E as always). keepiq records the step when the secret's `key_updated_at` passes the request time, the same proof the rotation flag uses.
2. **Replace on the target system.** Staff confirm that the old value no longer works and the test passed. This is a statement, recorded with who and when. keepiq cannot check a remote system.
3. **Hand over.** A follow-up handover to the `notify` contacts, from the new version, with staff's message as the note. The request moves to `handed_over`; it closes when a recipient confirms the follow-up item.

The old version stays readable in the vault until step 3, as the board says.

## D4. Suspected misuse

Reason `suspected_misuse` raises the risky-event alert (secret-audit-trail) for the secret's owner and the handover's creator at once, and the request is marked as an incident in its log. The portal tells the client to also call the incident line.

## D5. Who may request

A current administrator of the client (client-organisation-scope) who is a recipient of the item, at portal trust `substantial`, on an item in `shown` or `confirmed` whose handover allowed rotation, or with reason `viewed_too_late` on an item in `shown` (from the reveal page) or `expired` ("Vraag opnieuw aan"). For an expired item the old value was never seen, so steps 1 and 2 may be skipped: staff record that, and step 3 hands over the current version. One open request per item; a second one adds to the open one's log instead.

## Open questions (for Ruben)

- Q1. Which app owns the support agreement and the maintenance windows that set the deadline (portaliq CSP Q1)?

## Decisions (Ruben, 12 Dec 2026)

- An expired item's "Vraag opnieuw aan" is a rotation request with reason `viewed_too_late` ("Te laat bekeken of verlopen"), not a portal ticket (D5). The board's link to PtTicket is to be pointed at PtCredentialRotate.
- The gate is the client administrator role, at portal trust `substantial`.
