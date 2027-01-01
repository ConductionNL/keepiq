# secret-import Specification

## Purpose
TBD - created by archiving change secret-import. Update Purpose after archive.

## Requirements

### Requirement: Client-Side Parsing and E2E Guarantee
The system MUST parse import files entirely in the browser. The plaintext content of an import file MUST NEVER be transmitted to the server. Before any data is persisted, every sensitive field (key, login, additional_fields, totp, passkeys) MUST be encrypted in the browser with the owner's active EncryptionSuite public certificate, using the same WebCrypto encryption path as Create Secret. This preserves the encryption-suites spec guarantees: the server stores and receives only encrypted blobs, and no plaintext secret value ever exists server-side.

An import MUST only be possible while the vault is unlocked (the owner's CryptoKey is in the browser session per the encryption-suites Session Mechanism requirement). Parsed plaintext rows MUST be held only in JavaScript memory — never written to `localStorage`, `sessionStorage`, or IndexedDB — and MUST be discarded when the import wizard closes.

#### Scenario: Plaintext never sent to server
@e2e exclude Request-body check in the import store; covered by tests/store/import.spec.js 'encrypts sensitive fields client-side; the request body has no plaintext' (vitest).
- **WHEN** a user imports a file containing plaintext credentials
- **THEN** every HTTP request issued by the import flow MUST contain only encrypted blobs for key, login, additional_fields, totp, and passkeys
- **AND** the plaintext-permitted fields in any request MUST be limited to name, url, type, and folder path — the same fields the secrets spec stores unencrypted

#### Scenario: Import requires unlocked vault


@e2e exclude Covered by tests/router/guards.spec.js 'redirects %s to the lock screen' (every vault route, SecretList included, redirects to the lock screen while no key is in session) and 'redirects to the lock screen with the current path as returnUrl' (a vault that locks mid-session), and tests/views/SecretList.methods.more.spec.js 'refuses to open the import wizard while locked' (the wizard, the only reader of the file, never opens) (vitest).
- **WHEN** a user opens the import wizard while the vault is locked (no CryptoKey in session)
- **THEN** the system MUST redirect to the lock screen and MUST NOT read the file

#### Scenario: Wizard closed mid-import
@e2e exclude Store state on reset, nothing is committed before confirmation; covered by tests/store/import.spec.js 'reset() releases all plaintext rows' (vitest).
- **WHEN** the user closes the import wizard before committing
- **THEN** no secrets or folders are created
- **AND** the parsed plaintext rows MUST be released from memory

### Requirement: Supported Import Formats
The system MUST support importing from: generic CSV, Bitwarden JSON export, Bitwarden CSV export, and KeePass 2.x XML export. Format selection MUST be explicit (user picks the source tool/format), with file-content validation against the chosen format.

KDBX (`.kdbx` binary KeePass container) import is OUT OF SCOPE for v1: KDBX is an encrypted container, not an interchange format — supporting it would require shipping a second full crypto stack in the browser and prompting users for a foreign master password inside Keepiq. When a KDBX file is detected (magic bytes), the system MUST reject it with guidance to use KeePass's `File → Export → KeePass XML (2.x)` function and import the resulting XML.

#### Scenario: Bitwarden JSON import
@e2e exclude Pure parser mapping; covered by tests/vitest/import-parsers.spec.js 'maps login items incl. TOTP + folder, rejects non-login items' and 'keeps a seed that is no authenticator key as an additional field' (vitest).
- **WHEN** a user selects Bitwarden JSON and provides a valid Bitwarden export file
- **THEN** the system MUST parse login items into rows with name, url, login, key, and additional fields (including notes)
- **AND** a login's TOTP seed and passkeys MUST go on that login's own `totp` and `passkeys` fields, never into separate items; a seed that is not an authenticator key (such as a Steam code) MUST stay an additional field
- **AND** Bitwarden folder/collection names MUST be captured as folder paths

#### Scenario: KeePass XML import
@e2e exclude Pure parser mapping; covered by tests/vitest/import-parsers.spec.js 'parses entries with group hierarchy as folder paths and ignores History', 'puts a KeePass one-time-code seed on the login's totp field' and 'folds KeePass TimeOtp parameters into the seed and consumes them' (vitest).
- **WHEN** a user selects KeePass XML and provides a KeePass 2.x XML export
- **THEN** the system MUST parse entries with their group hierarchy as folder paths
- **AND** an entry's `otp` string, or its `TimeOtp-Secret-Base32` folded with `TimeOtp-Period`, `TimeOtp-Length` and `TimeOtp-Algorithm`, MUST go on that entry's own `totp` field
- **AND** entry `History` elements MUST be ignored (only current values import)

#### Scenario: KDBX file rejected with guidance
@e2e exclude Covered by tests/dialogs/ImportWizardDialog.spec.js 'detects a KDBX file on pick and shows guidance instead of parsing' (nothing is parsed, the KeePass XML export instructions render) and tests/vitest/import-parsers.spec.js 'detects the KDBX magic bytes' (vitest).
- **WHEN** a user provides a `.kdbx` file
- **THEN** the system MUST refuse to parse it
- **AND** MUST display instructions for producing a KeePass XML export instead

#### Scenario: File does not match selected format
@e2e exclude Parser refusal with a format-specific message; covered by tests/vitest/import-parsers.spec.js 'throws when the KeePass root element is missing' and 'throws on a non-Passwords file' (vitest).
- **WHEN** the file content cannot be parsed as the selected format (e.g. invalid JSON, wrong structure)
- **THEN** the system MUST fail at the parse step with a format-specific error message
- **AND** MUST NOT create any secrets or folders

### Requirement: Nextcloud Passwords App Migration
The system MUST provide a dedicated migration path for the Nextcloud Passwords app via its JSON backup export. The parser MUST map the Passwords fields onto Keepiq fields (label→name, url→url, username→login, password→key, notes and custom fields→additional_fields) and MUST preserve the Passwords folder hierarchy as folder paths. The import UI MUST document where the export is produced in the Passwords app (Settings → Backup → Export).

Migration is file-based only: the system MUST NOT read the Passwords app's database or API, because a server-side migration would decrypt credentials on the server, violating the always-E2E architecture (ADR-003).

#### Scenario: Passwords app backup imported with folders
@e2e exclude Pure parser mapping; covered by tests/vitest/import-parsers.spec.js 'maps fields + resolves folder hierarchy + custom fields' (vitest).
- **WHEN** a user imports a Nextcloud Passwords JSON backup containing passwords organised in folders
- **THEN** each password MUST become a Keepiq secret with its custom fields and notes preserved as encrypted additional fields
- **AND** the folder hierarchy MUST be recreated per the folder mapping step

### Requirement: Field Mapping Preview
The system MUST show a field-mapping preview after parsing and before anything is persisted. The preview MUST show which source field maps to which Keepiq field, with a sample of parsed rows; sensitive values MUST be masked by default with per-cell reveal.

For known formats (Bitwarden, KeePass XML, Nextcloud Passwords) the mapping is fixed and shown read-only. For generic CSV the mapping MUST be auto-detected from common header names and MUST be user-adjustable per column (target field, named additional field, or ignore); exactly one column MUST map to name, and at most one column to each of url, login, and key. The import MUST NOT proceed past this step without explicit user confirmation.

#### Scenario: CSV columns adjusted before commit
@e2e tests/e2e/workflows/secret-import.spec.ts
- **WHEN** a user imports a CSV whose password column was auto-detected incorrectly
- **THEN** the user MUST be able to remap the column to the key field in the preview
- **AND** the preview MUST update to reflect the corrected mapping before confirmation

#### Scenario: Nothing persisted before confirmation
- **WHEN** a user reaches the mapping preview and abandons the import
- **THEN** no secrets, folders, or server-side records of the import attempt exist
- @e2e exclude covered by tests/dialogs/ImportWizardDialog.spec.js::abandoning before commit resets the store and creates nothing and tests/store/import.spec.js::never writes secrets to local or session storage (vitest)

### Requirement: Folder and Collection Mapping
The system MUST map source hierarchies (CSV folder column, Bitwarden folders/collections, KeePass groups, Passwords folders) onto Keepiq folders. For each source root folder, the user MUST be able to choose an existing Keepiq folder as the target or have it created (default), and MUST be able to place the entire import under a single new folder. Nested hierarchy MUST be preserved beneath the chosen target. Folders MUST be created idempotently at commit time, and folders whose rows were all rejected or skipped MUST NOT be created.

#### Scenario: Bitwarden collections become folders
@e2e exclude Covered by tests/store/import.spec.js 'places Bitwarden items of collections Work and Work/CI in folders Work and Work/CI' (a parsed Bitwarden export with both collections commits its items under folderPath ['Work'] and ['Work','CI'] and creates both folders) (vitest).
- **WHEN** a user imports a Bitwarden export with collections "Work" and "Work/CI"
- **THEN** committed secrets MUST be placed in Keepiq folders "Work" and "Work/CI" with the same nesting

#### Scenario: Import under a single new folder
@e2e exclude Store payload check; covered by tests/store/import.spec.js 'imports everything beneath one new folder when asked (keepiq#749)' (vitest).
- **WHEN** the user enables "import under one folder"
- **THEN** all imported folders and secrets MUST be created beneath a single new folder

### Requirement: Duplicate Detection
The system MUST detect duplicates client-side before commit by comparing each candidate row against the user's existing vault on normalized name (case-insensitive, trimmed) and normalized url. Detection MUST use only plaintext metadata — it MUST NOT require decrypting existing vault secrets. Detected duplicates MUST be presented as a distinct step with per-row resolution: skip (default) or import as copy (with a distinguishing name suffix), plus bulk-apply controls. The system MUST NOT overwrite an existing secret during import.

#### Scenario: Re-import of the same file
@e2e tests/e2e/workflows/secret-import.spec.ts
- **WHEN** a user imports a file whose rows were all imported previously
- **THEN** every row MUST be flagged as a duplicate
- **AND** with the default resolution, zero secrets are created and the summary reports them as skipped

#### Scenario: Duplicate imported as copy
@e2e exclude Store payload check, the existing secret is never posted; covered by tests/store/import.spec.js 'detects duplicates and honours skip vs import-as-copy' (vitest).
- **WHEN** the user resolves a duplicate row with "import as copy"
- **THEN** a new secret MUST be created with a distinguishing name suffix
- **AND** the existing secret MUST remain unchanged

### Requirement: Chunked Batch Commit
The system MUST provide an authenticated batch endpoint that accepts arrays of already-encrypted secret payloads plus the folder paths to ensure, and creates them on behalf of the session user. The browser MUST submit accepted rows in bounded chunks with progress indication. The endpoint MUST validate each item independently and return per-index results, so one invalid item does not fail the rest of its chunk. The endpoint MUST derive ownership exclusively from the authenticated session user and MUST reject requests when the user has no active EncryptionSuite.

#### Scenario: Partial chunk failure
@e2e exclude API-contract: per-index partial-failure results covered by the ImportController/ImportService PHPUnit + the import-store vitest (failed index lands in rejected list).
- **WHEN** a chunk of 50 items contains one item with a missing name
- **THEN** the other 49 items MUST be created
- **AND** the response MUST identify the failed index and reason
- **AND** the failed row MUST appear in the rejected list of the summary report

#### Scenario: A login's TOTP seed and passkeys are imported with it
@e2e exclude Per-item ciphertext validation of the batch endpoint; covered by PHPUnit (ImportServiceTest).
- **WHEN** an item carries `totp` or `passkeys`
- **THEN** each MUST be stored on the created secret, and `''` or an absent field MUST count as not set
- **AND** each MUST be a ciphertext as `rsaEncrypt` produces it: base64 of a chunk count followed by that many whole RSA blocks of at least 256 bytes, so a plaintext base32 seed or passkey JSON fails the item
- **NOTE** this is the server side only: the web import does not send these fields yet and still splits a seed off into a `totp`-typed secret, which keepiq#1327 changes

#### Scenario: Large vault import shows progress
- **WHEN** a user commits an import of 2,000 accepted rows
- **THEN** the rows MUST be submitted in multiple chunks
- **AND** the wizard MUST show progress as chunks complete
- @e2e exclude covered by tests/store/import.spec.js::chunks at 50 and reports progress and tests/dialogs/ImportWizardDialog.spec.js::shows how many batches have been imported while a large import commits (vitest)

### Requirement: Malformed Row Rejection
A malformed row MUST NOT abort the import. Rows that fail at parse time (unparseable structure, missing required name, oversized field), mapping time, or commit time MUST be collected into a rejected list carrying the source row number and a human-readable reason. The user MUST be able to download the rejected rows as a client-side-generated CSV for correction and re-import; this file MUST be generated in the browser and never uploaded.

#### Scenario: Mixed valid and malformed rows
- **WHEN** a CSV with 100 rows contains 3 rows without a name value
- **THEN** 97 rows MUST proceed through the wizard
- **AND** the 3 rejected rows MUST be listed with their row numbers and reason
- @e2e exclude covered by tests/vitest/import-parsers.spec.js::rejects a row with a missing name but keeps the others and tests/dialogs/ImportWizardDialog.steps.spec.js::lists the rejected rows and downloads them as CSV without uploading (vitest)

#### Scenario: Rejected rows downloadable
@e2e exclude Local CSV blob, no upload; covered by tests/dialogs/ImportWizardDialog.steps.spec.js 'lists the rejected rows and downloads them as CSV without uploading' (vitest).
- **WHEN** the summary reports rejected rows
- **THEN** the user MUST be able to download them as a CSV generated locally in the browser

### Requirement: Import Summary Report
After commit, the system MUST display a summary report: count of secrets imported, duplicates skipped, rows rejected (with reasons), and folders created. The report is transient UI state: it MUST NOT be stored server-side and is not recoverable after the wizard closes.

#### Scenario: Summary after a mixed import
@e2e tests/e2e/workflows/secret-import.spec.ts
- **WHEN** an import completes with 95 created, 2 skipped duplicates, and 3 rejected rows
- **THEN** the summary MUST show all four counts (including folders created) and the per-row rejection reasons
