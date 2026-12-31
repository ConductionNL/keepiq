---
kind: code
---

# Members table and dialogs

## Why

On the People area of the admin settings, "Revoke suite" and "Offboard" on a member row only wrote an id into a card further down the page. Nothing moved, nothing was announced, so the buttons read as broken. A second click on "Revoke suite" did not even fill the id again. Ruben decided on 29 Dec 2026 that the two cards become dialogs and Members becomes the full-width table of the area.

## What changes

- The People area lists the Members table, and no separate "Encryption suites" or "Team offboarding" card.
- "Revoke suite" on a row opens a dialog with the member and the suite id filled in, the reason, the typed suite id, the account recovery warning and the "compromised" switch. A clean revoke closes the dialog and refreshes the table; a revoke with warnings stays open so they can be read.
- "Offboard" on a row opens the team offboarding form in a dialog with the leaving user filled in.
- A "Revoke or reinstate a suite by ID" action above the table opens the same dialog with an empty id, for application-owned suites and for reinstating a revoked one.
- Closing a dialog returns focus to the action that opened it.
- A refused password confirmation says so in words (done earlier on this branch).
- The member overview store no longer carries the two prefill values.

## Impact

- Frontend only: `MemberOverviewSection`, the two former sections (now also usable `bare`, without the section frame), two new dialogs in `src/dialogs/`, the area list in `adminAreas.js`. The server does not change.
