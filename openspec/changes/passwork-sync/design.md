# Design: sync Passwork vaults into Keepiq until cutover

## Context

At main `d4b6b4b8c`:

- `src/store/modules/secret.js:1256` `createSecret` and `:1318` `updateSecret` take plaintext fields, `totp` included, and encrypt them in the browser.
- `src/store/modules/attachment.js:406` `upload` encrypts a file in the browser and stores the blob.
- `src/store/modules/teamFolder.js:424` `shareFolder` fans a folder out to a group.
- `lib/Settings/connections.json` declares `hibp` and `siem`. `lib/Service/Connection/ConnectionReporter.php` sends integriq's events by class name, guarded by `class_exists`.
- integriq offers `OCA\Integriq\Event\ConnectionCallRequestedEvent` (REQ-CC-001): an app names a declared connection, a method, a path and a query, and integriq calls the linked source with its credential. integriq's call engine honours `withholdBodies` (REQ-OCD-013), which logs a call without any body or header.

Passwork 7, read from `passwork-europe/passwork-python` (`crypto.py`, `utils.py`, `modules/*.py`):

1. `GET /api/v1/users/master-key/options` gives `masterKeyOptions` as `pbkdf:<digest>:<iterations>:<bytes>:<salt>`. PBKDF2 over the master password gives the master key, base64 encoded.
2. Every call carries `Authorization: Bearer <accessToken>` and `X-Master-Key-Hash: sha256hex(masterKey)`. An expired token is renewed with `POST /api/v1/sessions/refresh`, which returns a new pair.
3. `GET /api/v1/users/keys` gives `privateEncrypted`. AES-256-CBC with an OpenSSL `EVP_BytesToKey` (MD5) key over the master key opens it. The ciphertext is base32 of base64 of `Salted__` plus salt plus data.
4. The vault's `masterKeyEncrypted` is RSA encrypted to the user: OAEP with SHA-256, falling back to PKCS#1 v1.5.
5. The item's `keyEncrypted` opens with the vault key. The item key opens `passwordEncrypted`, each `customs` entry (`name`, `type`, `value`) and each attachment's `encryptedKey`. That key opens `encryptedData`, which is checked against `hash`.
6. A custom of type `totp` holds the TOTP seed or `otpauth://` URI.

## Goals / Non-Goals

**Goals**
- Move every Passwork vault, item, custom field, TOTP seed and attachment into Keepiq team folders.
- Keep Keepiq current while people still work in Passwork, until an administrator stops the sync.
- Keep Keepiq's promise: no password, custom field or attachment exists in plaintext on the server.

**Non-Goals**
- Writing back into Passwork.
- A sync that runs with nobody signed in. It needs the Passwork master password, and that never leaves a browser.
- Passwork item history (snapshots), inbox items, shortcuts and share links.

## Decisions

### D1: The browser decrypts, integriq only carries ciphertext

The sync owner's browser runs the whole Passwork key chain. The Passwork master password is an ordinary Keepiq secret of the sync owner. The sync reads it after unlock, so the owner does not type it every run.

integriq holds the Passwork API token pair and calls Passwork. It never holds the master password or the master key.

Rejected: a server-side job in integriq that holds the master key. It would run with nobody signed in, but it puts plaintext and the key on cloud.conduction.nl. That breaks ADR-003.

### D2: A narrow call proxy, not a general one

`POST /api/v1/passwork-sync/call` takes `method`, `path` and `query`. It accepts only these read paths:

- `GET /api/v1/users/master-key/options`
- `GET /api/v1/users/keys`
- `GET /api/v1/vaults`, `GET /api/v1/vaults/{id}`
- `GET /api/v1/folders`
- `GET /api/v1/items/search`, `GET /api/v1/items/{id}`
- `GET /api/v1/items/{id}/attachment/{attachmentId}`
- `POST /api/v1/batch`, only when every sub-request is a `GET` on a path above

The `X-Master-Key-Hash` header comes from the browser as a request field, and integriq sends it as a header. The hash proves the master key to Passwork but does not reveal it. The proxy refuses any other path, and any caller who is not a sync owner.

### D3: Nothing about the vault is logged on the way through

Keepiq declares the `passwork` connection with `withholdBodies: true`, so integriq keeps a call record without bodies or headers for every call on it. Keepiq's controller logs only the path template and the status. Passwork sends item names, logins and URLs unencrypted. These pass through server memory and are written nowhere.

The runner writes through Keepiq's ordinary secret and attachment routes, and those record an audit entry with the secret's name. So the run marks its own writes with the `X-Keepiq-Sync: passwork` header (an axios interceptor that lives only while a run goes), and `AuditService` records a marked write by a sync owner without an object name (`PassworkSyncWriteScope`). The entry keeps its actor, event type and object id. The mark counts for sync owners only, so nobody else can use it to keep a name out of the audit trail. Decided 19 Dec 2026 (option a of the REQ-PWS-003 question): the sync records no name rather than the scenario reading fewer entries.

### D4: Mapping lives in Keepiq's own tables

- `keepiq_passwork_vault_map`: Passwork vault id, Keepiq team folder id, the sync owner, `enabled`.
- `keepiq_passwork_item_map`: Passwork item id, Keepiq secret id, a fingerprint, the attachment id pairs, and the last run.

The fingerprint is SHA-256 over the item's Passwork ciphertext and plain fields, worked out in the browser. Passwork re-encrypts an item only when it changes, so an equal fingerprint means the item did not change. Nothing in these tables is a secret value. They hold no names, so the vault's structure does not leak here.

### D5: Passwork wins, and Keepiq keeps what it overwrote

A changed fingerprint updates the Keepiq secret through `updateSecret`, which keeps the prior value as a version (secret-version-history). An edit made in Keepiq is overwritten and stays restorable. An item missing from a full listing goes to the Keepiq trash. It is never purged.

### D6: Field mapping

| Passwork | Keepiq |
|---|---|
| `name` | name |
| `url` | url |
| `login` | login |
| password | key |
| `description` | additional field `Notes` |
| custom `totp` | `totp` |
| other customs | additional fields, under their own name, with a hidden flag for `password` customs |
| `tags` | additional field `Tags` |
| attachments | encrypted attachments |
| folder path below the vault | Keepiq folder path below the vault's team folder |

### D7: Runs are owner-driven and resumable

The sync owner presses Sync now, or turns on Sync while open, which runs every 15 minutes while the tab is open. A run lists vaults, folders and items, then fetches changed items in `POST /api/v1/batch` groups of 50. The item map is written per item, so an interrupted run resumes where it stopped.

### D8: Two small dependencies, only in the reader

`spark-md5` gives `EVP_BytesToKey`, and `node-forge` gives PKCS#1 v1.5 decryption for older Passwork keys. Everything else uses Web Crypto. Only `src/sync/passwork/crypto.js` imports either package, so the rest of Keepiq's crypto stays Web Crypto.

## Risks / Trade-offs

- **Undocumented shapes.** Passwork does not publish its response JSON. Task 1.1 records real responses from a test vault and builds the fixtures from them.
- **Owner absence.** No browser open means no sync. A cutover is a short window, so this was accepted on 12 Dec 2026.
- **Sync account reach.** The sync sees only the vaults its Passwork account can open. The admin guide says to use an account with access to every vault.
- **Token rotation.** Passwork rotates the refresh token on every refresh. The integriq companion change stores the new pair, or the next run reports `error`.
