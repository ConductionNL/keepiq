# Setup example-set wizard

## Why
Keepiq ships an example set (zuiddrecht: a demo vault) that only `occ openregister:example-set:install` could load. An administrator had no way to load demo data from the app.

## What changes
- The ADR-042 setup contract: `GET /api/setup/status`, `POST /api/setup/action/{actionId}` (`load-example-set`, `skip-example-set`), `POST /api/setup/config`.
- A first-time wizard step in `manifest.setup` that offers the set or "None". A fresh install loads nothing.
- Loading goes through OpenRegister's installer, resolved by name at call time, so Keepiq still runs without OpenRegister (ADR-006).
