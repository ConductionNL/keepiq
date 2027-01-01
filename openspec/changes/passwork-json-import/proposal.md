---
kind: code
---

# Import a Passwork JSON export

## Why

The old passwork.me cloud shuts down on 1 January 2027 and has no API. The main route to Keepiq is Passwork's new cloud plus the `passwork-sync` change. If that route turns out to be a dead end, the passwords still have to reach Keepiq before the shutdown. Passwork can export a vault or folder as JSON, which keeps the vault and folder structure; attachments are not in that export.

### Demand

- Conduction's own move from Passwork, Ruben van der Linde, 20 Dec 2026: both routes, the JSON export now as the fallback.

## What Changes

- A browser-side parser `src/import/parsers/passworkJson.js`, registered in the import wizard as "Passwork (JSON export)". It reads the flat shape (`vaults` with folders, `passwords` with `path` / `folderId` and `fields`) and a nested shape (vaults / folders / children holding their passwords), and keeps every field it does not know as an additional field.
- The vault name becomes the first folder segment; the folder chain follows it.
- A custom field of type `totp` goes on the login's own `totp` field; tags become one `tags` additional field; a password that had attachments gets a note that they are not in the export.
- `docs/importing.md` gains a Passwork row.

No backend change: the rows go through the existing encrypted batch commit.

## Capabilities

### Modified Capabilities

- `secret-import`: adds the Passwork JSON export format.

## Impact

- Frontend only: one parser, its registration, vitest, one Playwright test.
- Out of scope: attachments (not in the export; the `passwork-sync` change carries them), a Passwork CSV variant (flat, no structure; the generic CSV path reads it).
