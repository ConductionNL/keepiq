---
kind: code
---

# Sync Passwork vaults into Keepiq until cutover

## Why

Conduction keeps its company passwords in Passwork (passwork.me, version 7) and is moving them to Keepiq on cloud.conduction.nl. The team uses many vaults and attaches files to many items.

A file import cannot carry that move. Passwork's CSV and JSON exports leave out every attachment, as both of its export pages say. A one-off import also goes stale the moment someone edits an item in Passwork during the move.

Passwork encrypts on the client, the same as Keepiq. Its public API (REST v1) and its MIT-licensed Python connector (github.com/passwork-europe/passwork-python) show the whole key chain, so a browser can open Passwork items without Passwork's own client.

The same sync lets any organisation that runs Passwork move to Keepiq.

### Demand

- Conduction's own move from Passwork, Ruben van der Linde, 12 Dec 2026. Decisions taken then: decrypt in the browser, one-way until cutover, Passwork wins on conflict.

## What Changes

- Keepiq declares a `passwork` connection in `lib/Settings/connections.json`. An administrator links it in integriq to a Passwork source with the sync account's API token pair.
- A new backend endpoint lets a sync owner ask for a fixed list of read-only Passwork API paths. Keepiq passes each call to integriq through `ConnectionCallRequestedEvent`, and integriq keeps no request or response body.
- New browser code opens Passwork's key chain with the sync account's Passwork master password, then re-encrypts every item for Keepiq. The Passwork master password lives as an ordinary Keepiq secret of the sync owner.
- A sync maps each Passwork vault to a Keepiq team folder, and each Passwork item to one Keepiq secret. Attachments go across as Keepiq encrypted attachments, and TOTP seeds land on the login's own `totp` field.
- Each run is incremental. A changed item updates its Keepiq secret, and Keepiq keeps the old value as a version. An item gone from Passwork goes to the Keepiq trash.
- An administrator stops the sync at cutover. The mapping stays as a record of where every secret came from.

## Capabilities

### New Capabilities

- `passwork-sync`

### Modified Capabilities

- `integration-boundary`: adds the rule that an inbound sync through integriq leaves no vault data in integriq's stores.

## Impact

- **Backend**: `PassworkSyncController` (call proxy, mapping and run endpoints), two own tables (`keepiq_passwork_vault_map`, `keepiq_passwork_item_map`), a `passwork` entry in `connections.json`, admin settings for sync owners.
- **Frontend**: `src/sync/passwork/` (crypto, client, mapper, runner), a sync dialog and an admin settings section.
- **Dependencies**: Web Crypto has no MD5 and no RSA PKCS#1 v1.5 decryption, and Passwork's legacy key format needs both. The candidates are `spark-md5` 3.0.2 (MIT) and `node-forge` 1.4.4 (BSD-3-Clause), both checked on the npm registry on 12 Dec 2026. Only the Passwork reader imports them.
- **integriq**: needs the companion change `passwork-source` (rotating Passwork session tokens, a Passwork source template, and a connection-level `withholdBodies`). Until it lands, the sync reports `not-linked` and changes nothing.
- **Security**: Passwork passwords, custom fields and attachments reach the server only as Passwork ciphertext and leave it only as Keepiq ciphertext. Passwork stores item names, logins and URLs unencrypted, and these pass through the server in memory on their way to the browser. Neither Keepiq nor integriq writes them anywhere.
- **Risk**: Passwork does not publish its JSON shapes. The first task records real responses from a test vault and builds the fixtures from them.
