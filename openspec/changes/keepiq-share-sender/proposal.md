---
kind: code
---

# Keepiq share sender

## Why

Ruben (14 Dec 2026): handing a client their password is often our first visiting card. The recipient side is specified in `keepiq-share-recipient`. The sender side is drawn on the boards CnKqShareCreate and CnKqShareSent (ConductionNL/design-system main, `screens-src/conduction/`, row rowCnLink): today a staff member creates a bare link share and has no view of what became of it.

## What changes

- **A share dialog on the secret page, "Deel via link met een klant".** A dialog in `src/dialogs/` (never inline, modal-isolation gate). It picks the recipient from pipelinq contacts when pipelinq is installed (name, e-mail, phone; duck-typed, keepiq works without pipelinq and then takes name and e-mail as typed text), an optional environment from stackiq, which fields go along, the expiry (24 hours, 7 days or 30 days; the default comes from app config, 7 days when unset), and a personal note. The view count is fixed at one.
- **The passphrase is always required.** The dialog generates one: four words and a number, from a Dutch word list in app config. The sender chooses how it is passed on: "Ik bel <naam> en lees hem voor" or "<naam> kent hem al". It is never put in the mail. A live preview shows the mail and the page the recipient will see.
- **A "Delen" tab on the secret page.** It lists the item's link shares with their status chain: verstuurd, geopend, getoond, bevestigd, and the end states verlopen and ingetrokken. Actions: herinner (reusing `HandoverReminders`), opnieuw sturen, intrekken (the existing `linkShare#destroy`). A log panel reuses `LinkShareAuditTrail`. The sender can record "wachtwoordzin telefonisch doorgegeven" as an audit entry.
- **Reminder.** A share that is sent but not opened gets one reminder after a delay from app config (48 hours when unset).

## Security

Nothing in keepiq's security model changes. The passphrase is generated in the browser and used there to encrypt the snapshot (Argon2id, as today); the server never receives it, never stores it and never mails it. The status chain is derived from events keepiq already records (created, served, decrypted-confirmed, expired, revoked). Every new endpoint requires a logged-in user who may share the item (route auth, no admin IDOR); the contact picker reads pipelinq through its own access rules.

## Impact

- keepiq only: a share dialog, a "Delen" tab, a status read on link shares, a reminder job using `HandoverReminders`, app config keys (default expiry, word list, reminder delay), l10n.
- Builds on `keepiq-share-recipient` (recipient metadata, the share mail, the opened and confirmed events).
- Feature tier: V1 (sharing).
