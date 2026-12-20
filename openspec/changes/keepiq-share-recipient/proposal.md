---
kind: code
---

# Keepiq share recipient

## Why

Ruben (14 Dec 2026): "sending users their password is often our first visiting card, so that page should feel very professional." Today the recipient of a link share gets a bare link from a staff member and lands on a plain password form. The design for the recipient side is merged in ConductionNL/design-system main (`screens-src/conduction/`, row rowCnLink, README section "Overdracht via link"). The boards are CnKqShareMail, CnKqLinkOpen, CnKqLinkPassphraseWrong, CnKqLinkReveal, CnKqLinkDone, CnKqLinkExpired, CnKqLinkOpenPhone and CnKqLinkRevealPhone, plus Components block 17. They draw a mail from Conduction, a page that says who sent what and until when, a single reveal, a confirmation and a generic "gone" page.

## What changes

- **The share mail.** keepiq sends a mail (`IEMailTemplate`) when a link share is created for a named recipient. The sender is verified ("Conduction"), with Reply-To set to the staff member. The mail shows the recipient's name, the label, the item type, the environment, the expiry, "one time", one button and the plain link. It says how to check that the mail comes from Conduction, and ends with a signature and a footer. The company data in the footer (KvK number, address, support phone) comes from app config, never from code. The mail never carries the secret, the passphrase or any field value.
- **The passphrase stays required.** Ruben decided on 14 Dec 2026 that a link share always needs its passphrase. The end-to-end client-side Argon2id decrypt stays, with no server-mediated release for link shares. The share dialog only chooses how the passphrase is passed on, and it is never put in the mail.
- **Public metadata.** The public endpoint returns what the page needs to say who sent what: sender name, label, item type, recipient name, environment, expiry and note. It never returns the value. After a wrong passphrase it also returns the attempts left, inside the existing generic 404 design (an unknown, expired, used or revoked token stays one indistinguishable "not found").
- **The link page per the boards.** `LinkShareAccess.vue` gets a band, a title bar with the steps Lezen / Tonen / Bevestigen, the note, a "Eén keer tonen" card with the passphrase field, trust cards, help, and the footer as a plain `div`. It has phone layouts per the 390 boards.
- **One reveal component.** The link page and the portal handover share one component: fields with copy buttons, a countdown, "Verberg nu" and a confirm checkbox. It reuses what portal-handover built.
- **Confirmed, done and gone.** A confirmed state for link shares uses the existing `/confirm` POST. A done page, and a gone page that stays generic for not found, expired, used and revoked. All text is translated.

## Security

Nothing in keepiq's security model changes: the Argon2id snapshot, the usage limit, the five-attempt burn, expiry, revocation, ADR-003 and ADR-008, and the hardening gate stay as they are. The new metadata fields are plain text the creator chose to show (label, type, environment, recipient name, note). They are stored as they are today or as new plain-text columns, never as secret material. No plaintext goes into logs or mail. The new mail is sent only to the recipient address the creator entered.

## Impact

- keepiq only: `LinkShareService`, `LinkShareAccessController` (public metadata, attempts left), a mail service, `LinkShareAccess.vue`, a shared reveal component, l10n.
- No effect on OpenConnector or other secret consumers.
- Feature tier: V1 (sharing).
