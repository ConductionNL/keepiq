# Design: handover receipt and status

## Context

`portal-handover` creates items with status `sent` and moves them to `shown`, `revoked` or `expired`. This change completes the model and puts it in front of both readers.

## D1. Transitions

| From | To | By | When |
| --- | --- | --- | --- |
| `sent` | `shown` | recipient | reveal (portal-handover) |
| `sent` | `revoked` | staff | revoke (portal-handover) |
| `sent` | `expired` | system | expiry passed (portal-handover) |
| `shown` | `confirmed` | the recipient who revealed | confirm |
| `shown`, `confirmed` | `rotation_requested` | recipient | rotation request (client-rotation-request), when the handover allowed rotation |
| `shown` | `rotation_requested` | recipient | "Het lukte niet": a rotation request with reason `viewed_too_late` |
| `expired` | `rotation_requested` | recipient | "Vraag opnieuw aan": a rotation request with reason `viewed_too_late` |
| `rotation_requested` | `confirmed` | system | the follow-up item was confirmed, or staff declined the request (the item returns to the status it had) |

Any other transition is refused. When confirmation is not required, `shown` is the end state and the confirm step is not offered.

`rotation_requested` belongs to the item whose secret is being rotated. The follow-up item has its own life. When it is confirmed the request closes and the old item reads "vervangen op <date>".

## D2. Who may confirm

Only the contact who revealed the item. Another recipient did not see the value and cannot say it is stored. The statement text is fixed by the board ("Ik heb de sleutel opgeslagen in een wachtwoordkluis van <client>, niet in mail, chat of een document.") and its checkbox must be ticked; the server records that it was.

## D3. Reminders

- Client: when an item is `sent` and two days remain before expiry, once. With the default of 7 days that is day 5, as the board says. With 24 hours there is no reminder.
- Staff: when an item with confirmation required is `shown` for 48 hours without confirmation, once, to the creator. 48 hours is the default for every client; making it configurable (per client or per SLA) is a later change.
- Staff are notified at once when an item is shown (the "opened" notification keepiq lacks today) and when it is confirmed.

## D4. One log

The item log is built from the audit entries of the item and of its handover, plus one line for the vault version it was sealed from ("Sleutel aangemaakt in de kluis", date). It uses the client-facing label, never the vault name. Staff and client get the same lines in the same words; staff additionally see the vault and version in the secret's own audit view, which is not the item log.

## D5. Key figures

Over the last 90 days, per staff member's visible handovers: count per status, the number of clients, and the median time from `sent` to `confirmed`. Items without confirmation do not count toward the median.

## Decisions (Ruben, 12 Dec 2026)

- Only the contact who revealed an item confirms it (D2).
- The staff reminder after 48 hours is the default for every client, configurable later (D3).
- An expired item's "Vraag opnieuw aan" is a rotation request with reason `viewed_too_late` (D1).
