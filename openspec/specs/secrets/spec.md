# Secrets Specification

**Status**: in-progress

**OpenSpec changes:**
- `implement-secrets` (2026-03-31) — Full implementation: Secret/Folder/SecretType CRUD, search, unified search, list/pagination, favicon, clipboard
- `application-secret-delete` (2026-07-06) — In-process-only application-vault seam for same-instance trusted consumers (OpenRegister `credential-keepiq-leaf`): `SecretService::deleteByApplication` (own-vault scoped, idempotent silent no-op, `secret.deleted` audit with application actor) + `SecretService::getByNameForApplication` (own-vault read-by-name, ciphertext intact, null on absent/cross-vault/ambiguous with no existence oracle, `application.secret_retrieved` audit parity with the machine read path); machine HTTP surface keeps its no-DELETE stance (canonical home is this spec, not `secret-store-api`, because it owns the SecretService lifecycle while store-api owns only the HTTP contract)
- `request-first-secret-requests` (2026-08-18) — States the keyless exception the secret-requests capability depends on: a Secret MAY have an empty `key` ONLY while a pending SecretRequest targets it, as an explicit creation-time opt-in that is never the default, so the placeholder that spec mandates stops contradicting the key requirement here

## Purpose

Secrets are the core data entity in Keepiq. A secret holds sensitive information (passwords, API keys, tokens, etc.) for a user or application. All sensitive fields are encrypted at rest using the owner's EncryptionSuite public certificate. Only the secret's name and URL are stored in plain text to allow listing and searching without decryption. Secrets can be organised into a folder hierarchy per user.

## Data Model

### SecretType

Defines the type of a secret. Type is a UI hint only — it drives how the UI labels and presents fields, but does not affect server-side validation or the underlying data model.

| Field | Type | Encrypted | Notes |
|-------|------|-----------|-------|
| `id` | UUID | No | Primary key |
| `name` | string | No | Slug identifier (e.g. `api_key`, `wifi_password`) — unique |
| `label` | string | No | Human-readable display name (e.g. "API Key", "WiFi Password") |
| `scope` | enum | No | `system` (built-in), `user` (created by a specific user), `global` (created by admin, visible to all) |
| `owner_id` | string | No | Nextcloud user ID for `user` scope; null for `system` and `global` |
| `created_at` | datetime | No | |

System types are seeded on install and cannot be modified or deleted:

| Name | Label |
|------|-------|
| `login` | Login |
| `api_key` | API Key |
| `ssh_key` | SSH Key |
| `certificate` | Certificate |
| `note` | Secure Note |
| `database` | Database |

### Folder

Folders are owned per user or application and form a tree via `parent_id`. Folders have no path string — the full path is derived by traversing parents. Folder names are stored unencrypted as they are organisational metadata, not sensitive.

| Field | Type | Encrypted | Notes |
|-------|------|-----------|-------|
| `id` | UUID | No | Primary key |
| `name` | string | No | Folder name — single path segment, no slashes |
| `parent_id` | FK | No | Parent Folder; null = root level |
| `owner_type` | enum | No | `user` or `application` |
| `owner_id` | string | No | Nextcloud user ID or Application ID |
| `created_at` | datetime | No | |
| `updated_at` | datetime | No | |

### Secret

| Field | Type | Encrypted | Notes |
|-------|------|-----------|-------|
| `id` | UUID | No | Primary key |
| `name` | string | No | Human-readable label — safe to display in lists and search results |
| `url` | string | No | The URL this secret is intended for — stored unencrypted to enable search |
| `type_id` | FK | No | The SecretType; defaults to the `login` system type |
| `folder_id` | FK | No | The Folder this secret belongs to; null = root level |
| `key` | text | Yes | The actual secret value (password, API key, token, etc.) |
| `login` | string | Yes | Optional username, client ID, or equivalent |
| `additional_fields` | text | Yes | JSON blob of extra key-value pairs |
| `encryption_suite_id` | FK | No | Which EncryptionSuite was used to encrypt this secret |
| `owner_type` | enum | No | `user` or `application` |
| `owner_id` | string | No | Nextcloud user ID or Application ID |
| `possibly_compromised_at` | datetime | No | Set during compromise recovery migration; null if not compromised. Signals the user should rotate this secret's value. |
| `migration_error` | text | No | Set when re-encryption fails during compromise recovery; null on success. Cleared on successful retry. |
| `created_at` | datetime | No | |
| `updated_at` | datetime | No | |

## Requirements

### Requirement: Create Secret
The system MUST allow an authenticated user to create a secret with at minimum a name and a key value.

#### Scenario: Create with required fields
@e2e tests/e2e/workflows/secret-crud-encryption.spec.ts
- GIVEN a user has an active EncryptionSuite and their master password is in session
- WHEN they submit a new secret with a name and key value
- THEN the system MUST encrypt the key with their public certificate and store it

#### Scenario: Create with all fields
- GIVEN a user has an active EncryptionSuite and their master password is in session
- WHEN they submit a secret with name, url, folder, key, login, additional fields, a TOTP seed, and passkeys
- THEN all fields except name, url, and folder_id MUST be stored encrypted
- @e2e exclude covered by tests/store/secret-additional-fields.spec.js::create with all fields: only name, url and folder stay plain (vitest)

#### Scenario: Create in a folder
@e2e tests/e2e/workflows/secret-crud-encryption.spec.ts
- GIVEN a user has a folder in their vault
- WHEN they create a secret with that folder's id as folder_id
- THEN the secret MUST appear under that folder

### Requirement: Read Secret
The system MUST decrypt and return secret fields when the user has their master password in session. The Keepiq app UI requires the master password to be in session before any secrets are accessible — the lock screen gates all app routes.

#### Scenario: Read own secret
@e2e tests/e2e/workflows/secret-crud-encryption.spec.ts
- GIVEN a user has the master password in session
- WHEN they request a secret they own
- THEN the system MUST return all decrypted fields

#### Scenario: API list without master password

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a user does NOT have their master password in session
- WHEN they call the list secrets API directly
- THEN the system MUST return only name, url, and folder_id (no decrypted values)
- NOTE: the app UI prevents reaching this state — this is an API-level contract only

#### Scenario: Vault route gated by lock

- GIVEN the vault is locked in this browser
- WHEN the user opens the vault list route
- THEN the app MUST send them to the lock screen, keeping the requested route as the return address
- @e2e exclude the redirect is the router guard, asserted without a browser — covered by tests/router/guards.spec.js "a locked vault sends every vault route to the lock screen, keeping the address" > "gates the vault list" (vitest)

#### Scenario: Secret detail route gated by lock

- GIVEN the vault is locked in this browser
- WHEN the user opens a secret detail route, for any secret id
- THEN the app MUST send them to the lock screen, keeping the requested route as the return address
- @e2e exclude the redirect is the router guard, asserted without a browser — covered by tests/router/guards.spec.js "a locked vault sends every vault route to the lock screen, keeping the address" > "gates the secret detail" for a numeric and a UUID id (vitest)

#### Scenario: Folder route gated by lock

- GIVEN the vault is locked in this browser
- WHEN the user opens a folder route, for any folder id
- THEN the app MUST send them to the lock screen, keeping the requested route as the return address
- @e2e exclude the redirect is the router guard, asserted without a browser — covered by tests/router/guards.spec.js "a locked vault sends every vault route to the lock screen, keeping the address" > "gates the folder route" with and without a secret id (vitest)

### Requirement: Update Secret
The system MUST allow a user to update any field of a secret they own, including moving it to a different folder. Updated encrypted fields MUST be re-encrypted before storage. On a copy shared with the user to view only (user-sharing, "View-Only Copies"), `PUT /api/v1/secrets/{id}` MUST refuse a change of `key`, `login` or `additionalFields` with HTTP 428 and `error` `view_only`, and change nothing; a field sent with the value already stored is not a change, and an update that changes only other fields MUST still save.

#### Scenario: Owner updates a secret
- GIVEN a user owns a secret
- WHEN they update one of its fields
- THEN the system MUST persist the change
- AND any updated encrypted fields MUST be re-encrypted before storage

#### Scenario: A new value for a view-only copy is refused

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a copy shared with Bob to view only
- WHEN Bob sends `PUT /api/v1/secrets/{id}` with a new `key` and a new `folderId`
- THEN the system MUST answer 428 with `code` and `error` `view_only` and the message "Shared with you to view only. Ask its owner for edit rights to change it."
- AND neither the value nor the folder MUST change

### Requirement: Delete Secret
The system MUST allow a user to delete a secret they own. Deletion MUST cascade to any SecretShares derived from this secret and any SecretRequests linked to it.

#### Scenario: Owner deletes a secret
@e2e tests/e2e/workflows/secret-delete-search-totp.spec.ts
- GIVEN a user owns a secret that has derived shares or linked requests
- WHEN they delete the secret
- THEN the secret MUST be removed
- AND deletion MUST cascade to its SecretShares and linked SecretRequests

### Requirement: Encryption Suite Link
Each secret MUST record which EncryptionSuite was used to encrypt it, so that the correct private key can be identified for decryption (relevant when multiple encryption suites exist).

#### Scenario: Secret records its encryption suite
@e2e exclude Server-side data-model contract — the encryption_suite_id linkage is set on encryption; covered by PHPUnit, not browser-observable.
- GIVEN a secret is created or re-encrypted
- WHEN it is stored
- THEN it MUST record the EncryptionSuite used, so the correct private key can be identified for decryption

### Requirement: Revoked Suite Access Block
The system MUST refuse to decrypt any secret whose `encryption_suite_id` points to a suite with status `revoked` or `compromised`. This applies regardless of whether the user has their master password in session.

Secrets associated with a revoked suite MUST still appear in list and search results (name and url are visible) but their encrypted fields MUST NOT be returned. The response MUST indicate that the secret is inaccessible due to a revoked suite.

Secrets associated with a revoked suite become accessible again automatically once the suite is reinstated — no user action or migration is required.

#### Scenario: Read secret with revoked suite
@e2e exclude API-only refusal; covered by SecretServiceTest::testGetRevokedSuiteBlocked and SecretControllerTest::testShowRevokedSuiteForbidden (phpunit).
- GIVEN a secret's encryption_suite_id points to a suite with status `revoked`
- WHEN the user requests the secret
- THEN the system MUST return a 403 response indicating the suite is revoked
- AND MUST NOT return any decrypted fields

#### Scenario: Secret accessible after reinstatement


@e2e exclude API-only; covered by tests/Unit/Service/SecretServiceTest.php::testASecretReadsAgainOnceItsSuiteIsReinstated (phpunit): blocked while the suite is revoked, then, after the reinstatement writes the suite active again, the same secret reads with key, login and additional fields exactly as stored for the browser to decrypt, with no migration in between.
- GIVEN a secret's suite was revoked and has now been reinstated
- WHEN the user requests the secret with their master password in session
- THEN the system MUST decrypt and return all fields normally

### Requirement: Possibly-Compromised Flag Lifecycle

The system MUST raise, render and clear the `possibly_compromised_at` flag as set out below. The field is already defined in this spec's data model as "Set during compromise recovery migration; null if not compromised. Signals the user should rotate this secret's value.", and exists on `keepiq_secrets` only; what follows fixes its behaviour, which is currently unspecified and unimplemented — nothing in the system ever sets the flag, leaving every consumer of it permanently inert.

**Raise.** The system MUST set `possibly_compromised_at` on every secret migrated by a compromise-recovery migration, at the moment that secret's re-encrypted value is committed. The flag MUST be raised for the migrated row regardless of whether other rows in the same migration failed, and MUST NOT be raised for rows the migration did not touch. Raising it MUST be idempotent: a re-run or a retry MUST NOT overwrite an already-set timestamp.

**Render.** A secret carrying `possibly_compromised_at` MUST be surfaced as a warning that is hard to ignore — visible on the secret itself and in the vault-wide health surface, not only in a report the user must go looking for. The warning MUST say that the stored value should be considered exposed and replaced at its source, and MUST NOT be dismissible in a way that hides it while the flag is still set. The flag is plaintext metadata, not ciphertext, so rendering it requires no decryption and MUST work whether or not the vault is unlocked.

**Clear.** A secret can hold three credentials: `key`, `totp` and `passkeys`, and a compromise exposes all three. The flag MUST be cleared exactly when a write changes one of them and leaves none of the three exposed: each is empty, changed in that write, or changed after the flag was raised, whoever writes it. The server tracks when `totp` and `passkeys` last changed (`totp_updated_at`, `passkeys_updated_at`) as it does `key_updated_at`, so the credentials may be replaced in one save or one after the other. A change of `totp` or `passkeys` does not touch `key_updated_at`, which stays the password's age; only a `suite_compromise` rotation flag resolves on the change of a `totp` or `passkeys`, and then by this same rule (see the rotation-expiry-policies spec, which also lists the known limitations). Restoring a version writes back old ciphertext, by either route: a `key`, `totp` or `passkeys` the restore changes replaces no exposed value, and on a flagged row (its warning set, or its `suite_compromise` rotation flag still open, which outlives the warning until the owner marks it rotated) its change time is cleared, so it reads as exposed until a later write replaces it. A `totp` or `passkeys` change time is read by this rule alone and is cleared on any row; a changed `key` on a row that is not flagged gets the time of the restore, as an edit's does, because the key's age also feeds expiry, health and the compliance report. A restore therefore never clears the warning, and never advances what a `suite_compromise` rotation flag is proven by. Binding the rule to the write rather than to the writer is deliberate: any future path that replaces a value inherits the clearing without needing its own rule, and no path can replace the last exposed value while leaving the warning standing.

It MUST NOT be cleared by a rename, a folder move, a type change, a metadata edit, a share operation, or by the migration itself. It MUST NOT be cleared by a write that re-submits the ciphertext already stored — a client that echoes the whole record back on every save must not silence the warning without the value having changed. Clearing a source secret's flag MUST propagate to shared copies through the existing sync-on-update path.

Note for implementers: secret-request **fulfilment** is expected to be such a write, but currently is not one. `SecretRequestService::fill()` flips the request to `fulfilled` and notifies the requester without ever writing the submitted blobs to the linked Secret row, so there is no key write to clear the flag on — and, more seriously, the filled-in values are discarded. That is a defect in the secret-requests capability rather than in this requirement; the rule above applies unchanged the moment fulfilment writes the value.

#### Scenario: Every migrated secret is flagged

@e2e exclude Flag-raising is asserted on the persisted row at the moment of the re-encryption write; covered by PHPUnit on the re-encryption endpoint and unit tests of the migration driver.
- **GIVEN** a compromise-recovery migration processing a user's secrets
- **WHEN** a secret's re-encrypted value is committed
- **THEN** that secret's `possibly_compromised_at` MUST be set
- **AND** a secret whose re-encryption failed MUST NOT be flagged

#### Scenario: Flag raising is idempotent

@e2e exclude Idempotency of a timestamp write has no DOM surface; covered by PHPUnit on the re-encryption endpoint.
- **GIVEN** a secret already carrying a `possibly_compromised_at` timestamp
- **WHEN** it is processed again by a retry or a subsequent migration
- **THEN** the existing timestamp MUST be preserved rather than overwritten

#### Scenario: A flagged secret warns the user prominently

- **GIVEN** a secret carrying `possibly_compromised_at`
- **WHEN** the user views their vault and opens that secret
- **THEN** a warning MUST be shown on the secret and reflected in the vault health surface, stating that the value should be considered exposed and replaced at its source
- **AND** the warning MUST NOT be dismissible while the flag is still set
- @e2e exclude covered by tests/components/SecretDetailSidebar.compromise.spec.js 'says the value is exposed and must be replaced at its source, with nothing to dismiss it' (error card on the secret, no dismiss control) and tests/vitest/health-engine.spec.js 'counts possibly-compromised secrets' (the health surface) (vitest).

#### Scenario: Metadata edits do not clear the flag

@e2e exclude Distinguishing a metadata write from a value write is a service-layer assertion on the persisted row; covered by PHPUnit on the secret-update path.
- **GIVEN** a secret carrying `possibly_compromised_at`
- **WHEN** the owner renames it, moves it to another folder, or shares it
- **THEN** `possibly_compromised_at` MUST remain set

#### Scenario: Replacing the value clears the flag

@e2e exclude Clearing is asserted on the persisted row and on shared copies after sync-on-update; covered by PHPUnit on the secret-update and share-sync paths.
- **GIVEN** a secret carrying `possibly_compromised_at` that holds no `totp` or `passkeys`
- **WHEN** any path writes a `key` ciphertext different from the stored one
- **THEN** `possibly_compromised_at` MUST be cleared on that secret and on every shared copy of it
- **WHEN** a write re-submits the ciphertext already stored, alongside a rename
- **THEN** `possibly_compromised_at` MUST remain set

#### Scenario: A password change leaves the flag while the TOTP seed stays exposed

@e2e exclude Asserted on the persisted row; covered by PHPUnit (SecretServiceTest, ShareSyncServiceTest).
- **GIVEN** a secret carrying `possibly_compromised_at` that holds a `totp` or `passkeys` value set before the flag
- **WHEN** a write changes only its `key`
- **THEN** `possibly_compromised_at` MUST remain set
- **WHEN** a later write replaces or clears the `totp` and `passkeys` it holds
- **THEN** `possibly_compromised_at` MUST be cleared

### Requirement: Secret Types
Every secret MUST have a type. The type is a UI hint only — it drives how the UI labels and presents fields but does not affect server-side validation or the underlying data model. If no type is specified at creation, the `login` system type MUST be used as default.

There are **seven** built-in system types: `login`, `api_key`, `ssh_key`, `certificate`, `note`, `database`, and `totp` (labelled "Authenticator (TOTP)"). The `totp` type marks a secret whose encrypted `key` field holds a TOTP seed — an `otpauth://totp/...` URI (RFC 6238 / Key Uri Format) or a bare base32 secret — stored as ciphertext exactly like any other secret value; it drives the UI to render a client-side one-time-code generator (see the "Client-Side TOTP Code Generation" requirement). Introducing the `totp` type MUST NOT add a database column or migration: the seed lives in the existing `key` blob, so a `totp` secret is indistinguishable from any other secret to the server.

System types are built-in and cannot be modified or deleted. Users may create their own types (visible only to them). Administrators may create global types visible to all users on the instance.

#### Scenario: Create secret with type
@e2e tests/e2e/workflows/secret-create-type.spec.ts
- GIVEN a user creates a secret and specifies a type
- WHEN the secret is stored
- THEN the secret MUST reference the specified SecretType

#### Scenario: Create secret without type
@e2e tests/e2e/workflows/secret-create-type.spec.ts
- GIVEN a user creates a secret without specifying a type
- WHEN the secret is stored
- THEN the secret MUST default to the `login` system type

#### Scenario: TOTP is a seeded system type

@e2e exclude pure data rule: what the register stores (schema, seed, import, version), no screen of its own

- GIVEN the app's secret-type seeding has run
- WHEN the system secret types are listed
- THEN `totp` ("Authenticator (TOTP)") MUST be present as a system type alongside the other six
- AND it MUST be a system type that cannot be modified or deleted

#### Scenario: TOTP secret stores its seed as ciphertext in the existing key field

@e2e exclude pure data rule: what the register stores (schema, seed, import, version), no screen of its own

- GIVEN a user creates a secret of type `totp` with an `otpauth://totp` seed
- WHEN the secret is stored
- THEN the seed MUST be persisted in the existing encrypted `key` field as ciphertext
- AND no new database column MUST be introduced for the seed
- AND the server MUST NOT be able to distinguish the `totp` secret's ciphertext from any other secret's `key`

#### Scenario: User creates custom type
@e2e tests/e2e/workflows/secret-type-scopes.spec.ts
- GIVEN a user creates a SecretType with scope `user`
- THEN the type MUST be available only to that user when creating or filtering secrets

#### Scenario: Admin creates global type
@e2e tests/e2e/workflows/secret-type-scopes.spec.ts
- GIVEN an admin creates a SecretType with scope `global`
- THEN the type MUST be available to all users on the instance

#### Scenario: Delete system type blocked
@e2e tests/e2e/workflows/secret-type-scopes.spec.ts
- GIVEN a system SecretType (scope `system`)
- WHEN a user or admin attempts to delete or modify it
- THEN the system MUST return an error

#### Scenario: Delete custom type with secrets assigned
@e2e tests/e2e/workflows/secret-type-scopes.spec.ts
- GIVEN a user-scoped SecretType has secrets assigned to it
- WHEN the user deletes the type
- THEN all secrets of that type MUST fall back to the `login` system type

### Requirement: Folder Management
The system MUST allow users to create, rename, move, and delete folders to organise their secrets.

Folders use slash-separated path notation for display purposes (`personal/email/work`) but are stored as a tree via `parent_id` — path strings are derived by traversing parents and are never stored directly.

Each user's folder tree is independent. A received share is placed in the recipient's own folder structure — the owner's folder organisation is not visible to or imposed on the recipient.

#### Scenario: Create folder
@e2e tests/e2e/workflows/folder-management.spec.ts
- GIVEN a user is authenticated
- WHEN they create a folder with a name and optional parent
- THEN the folder MUST be created under the specified parent, or at root if no parent is given

#### Scenario: Rename folder
@e2e tests/e2e/workflows/vault-rename-and-delete.spec.ts
- GIVEN a user owns a folder
- WHEN they rename it
- THEN the folder name MUST be updated and all contained secrets are unaffected

#### Scenario: Move folder
@e2e exclude Server-side parent update; covered by FolderTreeServiceTest::testAFolderMovesUnderAnotherOwnedFolder and ::testAnEmptyNewParentMovesToTheRoot (phpunit).
- GIVEN a user owns a folder
- WHEN they move it to a different parent (or to root)
- THEN the folder's `parent_id` MUST be updated
- AND all secrets and subfolders within it MUST move with it implicitly

#### Scenario: Delete empty folder
@e2e tests/e2e/workflows/vault-rename-and-delete.spec.ts
- GIVEN a folder contains no secrets and no subfolders
- WHEN the user deletes it
- THEN the folder MUST be removed

#### Scenario: Delete non-empty folder — default
@e2e exclude API-only conflict; covered by FolderServiceTest::testDeleteNonEmptyWithoutCascadeConflict (phpunit).
- GIVEN a folder contains secrets or subfolders
- WHEN the user deletes it without a cascade parameter
- THEN the system MUST return a 409 Conflict error: "Folder is not empty"

#### Scenario: Delete folder without subfolders — cascade=delete
@e2e exclude covered by tests/Unit/Service/FolderServiceTest.php::testDeleteCascadeDelete (the folder is deleted and its direct secrets are deleted by folder id) (phpunit)
- GIVEN a folder contains secrets but NO subfolders
- WHEN the user deletes it with `?cascade=delete`
- THEN the folder and all its direct secrets MUST be deleted
- @e2e exclude covered by tests/Unit/Service/FolderDeletionGoldenTest.php::testDeletes (the `leaf cascade delete` case: the direct secrets are deleted, then the folder, in one transaction, and the audit entry holds the secret count) (phpunit, run green locally)

#### Scenario: Delete folder without subfolders — cascade=move
@e2e exclude covered by tests/Unit/Service/FolderServiceTest.php::testDeleteCascadeMove (secrets move to the folder's parent and the folder is deleted) and ::testDeleteCascadeMoveOfARootFolderMovesSecretsToTheRoot (a root folder's secrets move to the root) (phpunit)
- GIVEN a folder contains secrets but NO subfolders
- WHEN the user deletes it with `?cascade=move`
- THEN all direct secrets MUST be moved to the folder's parent, or to root if the folder has no parent
- AND the folder MUST be deleted
- @e2e exclude covered in part by tests/Unit/Service/FolderDeletionGoldenTest.php::testDeletes (the `leaf cascade move` case: the secrets are moved, then the folder is deleted, in one transaction). In that case the folder's parent id is `root`, an ordinary folder id, so the secrets move to the folder's parent; a folder with no parent (null), whose secrets go to root, is not asserted there (phpunit, run green locally)

#### Scenario: Delete folder with subfolders — user-directed resolution
@e2e tests/e2e/workflows/folder-management.spec.ts
- GIVEN a folder contains subfolders (with or without direct secrets)
- WHEN the user requests deletion
- THEN the frontend MUST first call `GET /folders/{id}/children` to retrieve the direct subfolders with their secret and subfolder counts
- AND the frontend MUST present a resolution dialog where the user chooses:
  - For direct secrets: `delete` or `move` (to the deleted folder's parent)
  - For each direct subfolder, one of three actions: `delete`, `move`, or `keep`
- AND the frontend MUST send the resolution plan in the DELETE request body

The three subfolder actions have recursive semantics:
- **`delete`** — recursively delete the subfolder, all its secrets, and all nested subfolders (depth-first)
- **`move`** — recursively collect all secrets from the subfolder's entire subtree, move them to the deleted folder's parent (or root), then delete the subfolder and all nested subfolders
- **`keep`** — re-parent the subfolder to the deleted folder's parent (or root); all contents remain inside it unchanged

#### Scenario: Delete folder with subfolders — API contract

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a folder has subfolders
- WHEN the user sends `DELETE /folders/{id}` with a JSON body
- THEN the body MUST have this shape:
  ```json
  {
    "directSecrets": "delete" | "move",
    "subfolders": {
      "<subfolder-id>": "delete" | "move" | "keep",
      "<subfolder-id>": "delete" | "move" | "keep"
    }
  }
  ```
- AND the `subfolders` map MUST include an entry for every direct subfolder
- AND if any direct subfolder is missing from the map, the system MUST return 400 Bad Request
- AND each subfolder action applies recursively to that subfolder's entire subtree

#### Scenario: Delete folder — all or nothing
@e2e tests/e2e/workflows/folder-management.spec.ts
- GIVEN a folder delete with a cascade parameter or a resolution plan
- WHEN any part of it is refused, such as an unknown action or a kept subfolder whose name a folder one level up already has (409)
- THEN the system MUST refuse before it moves or deletes any secret or folder
- AND the writes of an accepted delete MUST commit in one transaction, so a failed write leaves the folder, its secrets and its subfolders as they were, except attachment files already purged, which a rollback cannot restore

#### Scenario: Keep a subfolder named like the deleted folder
@e2e tests/e2e/workflows/folder-management.spec.ts
- GIVEN a folder "Work" with a subfolder also named "Work"
- WHEN the user deletes the outer "Work" and keeps the subfolder
- THEN the subfolder MUST move to the deleted folder's parent without a 409, because the only folder there with its name is the one being deleted

#### Scenario: Delete folder with subfolders — no body provided
@e2e exclude API-only conflict; covered by FolderServiceTest::testDeleteWithSubfoldersRequiresResolution (phpunit).
- GIVEN a folder has subfolders
- WHEN the user sends `DELETE /folders/{id}` with only `?cascade=delete` or `?cascade=move` (no body)
- THEN the system MUST return a 409 Conflict error: "Folder contains subfolders — resolution required"
- NOTE: the query-parameter shorthand only works for folders without subfolders

### Requirement: List Folder Children
The system MUST provide an endpoint to list a folder's direct children (subfolders and secret counts) so the frontend can build the subfolder resolution dialog.

`GET /folders/{id}/children` MUST return:
- `directSecretCount` — number of secrets directly in this folder
- `subfolders` — array of direct child folders, each with:
  - `id` — folder UUID
  - `name` — folder name
  - `secretCount` — total number of secrets in this subfolder (recursive count, all descendants)
  - `subfolderCount` — number of direct child subfolders within this subfolder

#### Scenario: List children of a folder
@e2e tests/e2e/workflows/folder-management.spec.ts
- GIVEN a user owns a folder with 2 secrets and 1 subfolder (containing 3 secrets and 1 nested subfolder)
- WHEN they call `GET /folders/{id}/children`
- THEN the system MUST return `directSecretCount: 2` and a subfolders array with one entry showing `secretCount: 3, subfolderCount: 1`

#### Scenario: List children of a leaf folder
@e2e tests/e2e/workflows/folder-management.spec.ts
- GIVEN a folder has no subfolders and 5 secrets
- WHEN the user calls `GET /folders/{id}/children`
- THEN the system MUST return `directSecretCount: 5` and an empty subfolders array

### Requirement: List and Pagination
The system MUST return secrets in a paginated list. The list MUST include secrets owned by the user and secrets shared with the user (received shares), treated identically. The list MAY be filtered by folder.

The list MUST support sorting by:
- `name` (alphabetical, default)
- `url` (alphabetical)
- `created_at`
- `updated_at`

Each list response MUST include the total count of matching records to support pagination controls.

#### Scenario: List own and received secrets


@e2e exclude An API/DB scenario with no visual surface; covered by tests/Unit/Db/SecretListOwnAndReceivedTest.php::testTheListHoldsOwnAndReceivedSecrets (phpunit, database-backed): the owner query behind GET /api/v1/secrets returns Bob's own secret and the copy Alice shared with him in one list and count, never Alice's source.
- GIVEN a user has their master password in session
- WHEN they request their secrets list
- THEN the system MUST return both owned secrets and received shares in the same list

#### Scenario: List secrets in a folder
@e2e tests/e2e/workflows/secret-folder-list-and-note.spec.ts
- GIVEN a user has their master password in session
- WHEN they request secrets filtered by a specific folder
- THEN the system MUST return only secrets with that folder_id

### Requirement: Search
The system MUST allow users to search their secrets by `name` and `url` using fuzzy matching. Search MUST tolerate typos up to a reasonable degree (e.g. Levenshtein distance ≤ 1 for strings up to 5 characters, ≤ 2 for longer strings) but MUST NOT return results with no meaningful similarity to the query.

Received shares MUST be included in search results and treated identically to owned secrets.

Search requires the master password to be in session (the user must be inside the app).

The fuzzy-match scan (SQL substring pre-filter plus in-memory Levenshtein post-filter) MUST be bounded per request — it MUST NOT load or Levenshtein-compare a user's entire secret set regardless of vault size. The scan MUST stop once either the requested result page is filled with enough margin to sort correctly, or a documented candidate ceiling is reached, whichever comes first.

#### Scenario: Search by name
- GIVEN a user has their master password in session
- WHEN they search for "Githb"
- THEN the system MUST return secrets whose name matches "GitHub" (typo tolerance)

#### Scenario: Search by url
@e2e tests/e2e/workflows/secret-search.spec.ts
- GIVEN a user has their master password in session
- WHEN they search for "github.com"
- THEN the system MUST return secrets whose url contains or fuzzy-matches "github.com"

#### Scenario: No meaningful match
- GIVEN a user searches for a string with no similarity to any name or url
- WHEN the query is processed
- THEN the system MUST return an empty result set

#### Scenario: Search scan is bounded regardless of vault size
@e2e exclude A query-size guarantee with no visual surface; covered by SecretServiceTest::testFuzzyScanIsBoundedByCandidateCeiling (phpunit).
- GIVEN a user's vault contains more secrets than the documented candidate ceiling
- WHEN they perform a search
- THEN the system MUST NOT issue a mapper query whose limit equals the user's total secret count
- AND the system MUST still return matches found within the bounded scan without a request timeout or unbounded memory growth

### Requirement: Nextcloud Unified Search Integration
The system MUST register a Nextcloud search provider (`OCP\Search\IProvider`) so that secrets are discoverable via the Nextcloud unified search (Ctrl+F / search bar).

The search provider MUST query `name` and `url` directly from the database without requiring the Keepiq AES key to be in session. Results MUST be scoped to the authenticated Nextcloud user's secrets (owned and received shares).

Clicking a search result MUST deep-link into Keepiq:
- If the user has an active Keepiq session: navigate directly to the secret
- If the user does not have an active Keepiq session: redirect to the Keepiq lock screen; after successful unlock, redirect to the intended secret

The lock screen MUST support a return URL parameter so the post-unlock redirect works correctly.

#### Scenario: Search result clicked with active session
@e2e exclude covered by tests/Unit/Search/SecretSearchProviderTest.php::testEntriesCarryNameSublineAndDeepLink (the result links to /apps/keepiq/secrets/<id>; phpunit) and tests/router/guards.spec.js::when the vault is unlocked allows SecretList (vitest).
- GIVEN a user has an active Keepiq session
- WHEN they click a secret in the Nextcloud unified search results
- THEN they MUST be taken directly to that secret in Keepiq

#### Scenario: Search result clicked without active session
@e2e exclude covered by tests/router/guards.spec.js::preserves the attempted path as returnUrl so unlock resumes it (lock screen with the secret's path) and tests/views/LockScreen.handleUnlock.spec.js::online: unlocks the session, enrols, and goes to the return URL (vitest).
- GIVEN a user does NOT have an active Keepiq session
- WHEN they click a secret in the Nextcloud unified search results
- THEN they MUST be redirected to the Keepiq lock screen
- AND after entering their master password they MUST be redirected to the intended secret

### Requirement: Client-Side TOTP Code Generation
The system MUST generate the current TOTP one-time code for a secret of type `totp` entirely in the browser, from the decrypted seed, while the vault is unlocked (the owner's `CryptoKey` is in session per the encryption-suites Session Mechanism requirement). The plaintext seed, any HMAC key derived from it, and the generated code MUST NEVER be transmitted to the server or persisted in `localStorage`, `sessionStorage`, IndexedDB, or any other storage. When the vault locks (manual lock, session timeout, all tabs closed), all TOTP state (seeds, derived keys, codes, timers) MUST be discarded — matching the password-health no-leak contract.

The generator MUST parse an `otpauth://totp/...` URI to obtain the base32 secret, `algorithm` (SHA1 default, SHA256, or SHA512), `digits` (6 default or 8), and `period` (30 seconds default), and MUST also accept a bare base32 secret treated with those defaults. It MUST compute the code per RFC 6238 (HMAC over the time counter, RFC 4226 dynamic truncation) using WebCrypto, display the code with a live countdown to the next time window, and offer copy-to-clipboard.

A `totp` secret whose decrypted `key` is not a parseable `otpauth://totp` URI or bare base32 secret MUST display an explicit invalid-seed state and MUST NOT display a code — the system MUST NEVER show a fabricated or best-guess code.

TOTP seeds MUST be excluded from password-health strength, reuse, and breach analysis (high-entropy machine material, not a password).

#### Scenario: Current code is generated in the browser
@e2e tests/e2e/workflows/secret-totp-code.spec.ts
- **GIVEN** the vault is unlocked and a `totp` secret holds a known `otpauth://totp` seed
- **WHEN** the TOTP generator computes the code for a fixed timestamp matching an RFC 6238 test vector
- **THEN** it MUST produce the vector's expected code
- **AND** no HTTP request and no browser-storage write issued by the generator MUST contain the seed, a derived HMAC key, or the code

#### Scenario: Locking the vault discards TOTP state
@e2e exclude Memory/timer-lifecycle contract — asserting seeds, derived keys, codes, and countdown timers are dropped is not DOM-observable; covered by vitest (TOTP store reset on lock hook).
- **GIVEN** a `totp` secret's code is being displayed with a running countdown
- **WHEN** the user locks the vault
- **THEN** all seeds, derived keys, generated codes, and countdown timers MUST be discarded from memory

#### Scenario: Invalid seed shows an error, never a fabricated code
@e2e tests/e2e/workflows/secret-delete-search-totp.spec.ts
- **GIVEN** a `totp` secret whose decrypted `key` is not a valid `otpauth://totp` URI or base32 secret
- **WHEN** the secret is viewed with the vault unlocked
- **THEN** the UI MUST show an explicit "not a valid authenticator secret" state
- **AND** it MUST NOT display any one-time code

#### Scenario: TOTP seed is excluded from password-health analysis
@e2e exclude Engine-guard contract — asserting `totp`-typed secrets are skipped by strength/reuse/breach analysis is covered by vitest (health engine excludes totp type).
- **GIVEN** the vault contains a `totp` secret and the password-health analysis runs
- **WHEN** the health engine processes the vault
- **THEN** the `totp` secret's seed MUST NOT be scored for strength, counted for reuse, or breach-checked

### Requirement: Unfilled Request Placeholder

A Secret MUST normally carry a value: creating one with an empty `key` MUST be refused. A Secret with neither a value nor a reason to be empty is litter, and the requirement exists so that stays true.

The single exception is the placeholder a secret request writes into. A Secret MAY have an empty `key` only while a pending `SecretRequest` targets it. The secret-requests capability requires the system to create exactly such a placeholder for a fresh request (`a placeholder with no key value`), so without this exception stated here, that requirement and this one contradict each other — which is how the implementation came to refuse the placeholder the other spec mandates.

The exception MUST be an explicit opt-in at creation, asserted by the caller creating the placeholder, and MUST NOT be the default. A caller that does not ask for it MUST still be refused an empty `key`. The system MUST NOT infer the exception by looking for a pending request at creation time: the caller already knows its own intent, and the lookup would couple secret creation to the request store.

Cleanup is the other half of the invariant and is already required by the secret-requests capability: revoking a request MUST delete the unfilled Secret it created.

Known limitation, stated rather than implied: an EXPIRED request remains `pending` — expiry stops submissions but does not revoke — so its placeholder persists as a permanently empty Secret until the request is revoked. Whether expiry should auto-revoke is a change to the Optional Expiry requirement and is out of scope here.

#### Scenario: An ordinary secret still requires a value
@e2e exclude Server-side refusal; covered by SecretServiceCreateRowTest::testCreateRefusalsInOrder (no key refused) and SecretServiceMachineWriteTest::testCreateByApplicationStillRefusesAnEmptyKeyByDefault (phpunit).
- **WHEN** a Secret is created without a `key` and without asserting the placeholder exception
- **THEN** the system MUST refuse it

#### Scenario: A request placeholder may be created without a value
@e2e tests/e2e/workflows/secret-request-fill-link.spec.ts
- **GIVEN** a fresh secret request is being created
- **WHEN** the system creates the Secret the request will write into, asserting the placeholder exception
- **THEN** the Secret MUST be created with an empty `key`
- **AND** it MUST be owned by the requester and linked to their active EncryptionSuite

#### Scenario: A name is still required for a placeholder
@e2e exclude Server-side refusal; covered by SecretServiceTest::testUnfilledPlaceholderStillRequiresAName (phpunit).
- **WHEN** a placeholder is created with an empty `key` and no name
- **THEN** the system MUST refuse it, because a nameless empty Secret cannot be identified in a vault

#### Scenario: Revoking the request removes the placeholder
@e2e tests/e2e/workflows/secret-request-fill-link.spec.ts
- **GIVEN** a pending request that created its own unfilled Secret
- **WHEN** the request is revoked
- **THEN** the unfilled Secret MUST be deleted, so no keyless Secret outlives the request that justified it

### Requirement: A secure note holds text without a login

A vault user MUST be able to store a secure note: a secret of the system type `note` whose value is free text. When the user picks Secure note in the new secret dialog, the dialog MUST label the value field Note. Username and website address MUST stay optional. The note text MUST be encrypted in the browser like any other secret value. The detail sidebar MUST show the value under the label Note.

#### Scenario: A vault user keeps the alarm codes as a secure note

@e2e tests/e2e/workflows/secret-folder-list-and-note.spec.ts
- **GIVEN** a vault user in the new secret dialog on /secrets
- **WHEN** the user picks the type Secure note, enters a name and the codes as text, and saves without a username or address
- **THEN** the secret is stored with type `note` and its text encrypted
- **AND** the detail sidebar shows the text under Note

## User Stories

- As a user, I want to store a password with a name so that I can retrieve it later without remembering it
- As a user, I want to store a username alongside a password so that I have the full credential in one place
- As a user, I want to store the URL a secret belongs to so that I can find it when I need to log in to a site
- As a user, I want to add additional fields to a secret so that I can store any relevant metadata (e.g., notes)
- As a user, I want to assign a type to a secret so that the UI presents the right fields with the right labels
- As a user, I want to create my own secret types so that I can model secrets that don't fit the built-in types
- As an admin, I want to create global secret types so that all users on the instance can use them
- As a user, I want to organise my secrets into folders so that I can keep work and personal secrets separate
- As a user, I want to move a secret to a different folder so that I can reorganise my vault
- As a user, I want to place a received share in my own folder structure independently of the sender's organisation
- As a user, I want to search my secrets by name or URL so that I can quickly find what I need
- As a user, I want typo-tolerant search so that a small spelling mistake does not prevent me from finding a secret
- As a user, I want to find my secrets from the Nextcloud search bar so that I do not have to open Keepiq first
- As a user, I want to sort my secrets by name, URL, or date so that I can browse them in a useful order
- As a user, I want to delete a secret I no longer need
- As a user, I want to delete a folder and choose what happens to each subfolder (delete, move contents up, or keep) so that I don't accidentally lose secrets
- As a user, I want to see how many secrets each subfolder contains before deciding what to do with it

## Acceptance Criteria

- [ ] Secrets can be created with name + key (minimum)
- [ ] Every secret has a type; defaults to `login` if not specified
- [ ] Six system types are seeded on install and cannot be modified or deleted
- [ ] Users can create, rename, and delete their own (user-scoped) types
- [ ] Admins can create, rename, and delete global types
- [ ] Deleting a custom type reassigns its secrets to the `login` system type
- [ ] URL, folder, login, additional fields, TOTP seed, and passkeys are optional
- [ ] Name, url, and folder_id are stored and returned in plain text
- [ ] Key, login, additional fields, TOTP seed, and passkeys are stored encrypted and returned decrypted when master password is in session
- [ ] The app UI requires the master password to be in session before any secrets are accessible
- [ ] The API returns only name, url, and folder_id when no AES key is in session (API-level contract)
- [ ] Folders can be created, renamed, moved, and deleted
- [ ] Folder paths are displayed using slash notation derived from the folder tree
- [ ] Each user's folder structure is independent — received shares are placed in the recipient's own folders
- [ ] Deleting a non-empty folder without a cascade parameter returns 409 Conflict
- [ ] `?cascade=delete` deletes the folder and its direct secrets (when folder has no subfolders)
- [ ] `?cascade=move` moves direct secrets to the parent folder or root (when folder has no subfolders)
- [ ] Deleting a folder with subfolders using only `?cascade=` (no body) returns 409 with "resolution required"
- [ ] `GET /folders/{id}/children` returns direct secret count and subfolder list with recursive secret counts
- [ ] DELETE with a resolution body is accepted: each subfolder mapped to `delete`, `move`, or `keep`
- [ ] Missing subfolder entries in the resolution body return 400 Bad Request
- [ ] Subfolder action `delete` recursively removes the subfolder and all descendants
- [ ] Subfolder action `move` recursively collects all secrets from the subtree and moves them to the parent
- [ ] Subfolder action `keep` re-parents the subfolder to the deleted folder's parent
- [ ] Received shares appear in the secrets list alongside owned secrets
- [ ] The list is paginated and includes a total count
- [ ] The list can be filtered by folder
- [ ] The list can be sorted by name, url, created_at, or updated_at
- [ ] Search queries name and url with fuzzy matching and typo tolerance
- [ ] Typo tolerance is bounded — queries with no meaningful similarity return empty results
- [ ] Received shares are included in search results
- [ ] Keepiq registers a Nextcloud unified search provider
- [ ] The unified search provider queries name and url without requiring an active Keepiq session
- [ ] Clicking a unified search result deep-links to the secret, via the lock screen if the session is not active
- [ ] The lock screen supports a return URL for post-unlock redirect
- [ ] Deleting a secret cascades to all derived shares and requests
- [ ] Each secret records the `encryption_suite_id` used for encryption
- [ ] Secrets with a revoked or compromised suite appear in lists but cannot be decrypted
- [ ] Decryption requests for secrets on a revoked suite return 403
- [ ] Secrets become accessible again automatically when their suite is reinstated
- [ ] Secrets are isolated per owner — a user cannot read another user's secrets directly

## Open Questions

- **Pagination approach**: **Resolved.** Classic pagination with 50 items per page. Team preference — straightforward, consistent with other Conduction apps.
- **Subfolder cascade**: **Resolved.** User-directed resolution — when a folder has subfolders, the frontend presents a dialog where the user chooses per subfolder: `delete` (recursive), `move` (flatten subtree to parent), or `keep` (re-parent). Folders without subfolders use the simple `?cascade=delete` / `?cascade=move` query parameters. See "Delete folder with subfolders" scenarios above.

## Notes

- **Secret visibility beyond own vault** (to be addressed in sharing and application-mgmt changes): By default, users can only see and search their own secrets (and received shares). However, two future cases require broader visibility of secret *metadata* (names/URLs only, never decrypted values): (1) When sharing a secret, users may need to see that a target user or application has a vault, but they do NOT browse the target's secrets — sharing is initiated from the sender's own secret. (2) Users who manage an application should be able to browse that application's vault metadata to write new secrets or manage existing ones. The visibility model for these cases should be defined in the `implement-sharing` and `implement-application-mgmt` changes respectively.
- `url` is stored unencrypted by design — it enables search and Nextcloud unified search integration without requiring the master password. Users should be aware that URLs are visible in the database.
- Folder names are stored unencrypted — they are organisational metadata, not sensitive values.
- Folder paths are never stored as strings; they are derived at query time by traversing `parent_id` links.
- Additional fields are encrypted as a JSON blob. Chunking must be implemented before large additional values are supported (see ADR-003 on RSA chunk limits).
- The key generator feature integrates with secret creation to auto-generate the key value.
- **Access log** (V1, for dashboard "recently accessed" widget): A `keepiq_access_log` table tracks secret access events (secret_id, user_id, accessed_at). Populated by SecretService on each read. Used by the dashboard to show the 5 most recently accessed secrets. The migration for this table should be added when implementing the V1 dashboard features.
- Related ADRs: ADR-001 (own DB tables), ADR-003 (encryption architecture)
