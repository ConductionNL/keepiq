# Design: keepiq-share-sender

## D1. The passphrase is made and used in the browser
The dialog generates the passphrase (four words from the configured list plus a two-digit number, `crypto.getRandomValues`) and encrypts the snapshot with it before the share is saved, exactly as a hand-typed passphrase is used today. The server sees only the ciphertext. The chosen way of passing it on ("call and read it out" or "already known") is stored as a plain-text field on the share, so the "Delen" tab can show it and the audit can record that it was read out.

## D2. The status chain is derived, not stored
`verstuurd` = created (and mailed when a recipient e-mail is set), `geopend` = the public `about` answer was read, `getoond` = a serve happened, `bevestigd` = the `/confirm` POST, `verlopen` = expiry passed, `ingetrokken` = revoked. Each comes from the share row and `LinkShareAuditTrail`; no second state column that could drift.

## D3. pipelinq and stackiq are optional
The contact and environment pickers are duck-typed on the apps being installed (`IAppManager::isEnabledForUser`) and read through their public APIs. Without them the dialog takes typed text, and nothing else changes.

## D4. Defaults live in app config
`share_default_expiry` (`24h`, `7d`, `30d`; default `7d`), `share_passphrase_words` (the Dutch list; a small built-in list when unset), `share_reminder_hours` (default 48). No customer or company data in code.
