# Encrypted Attachments Specification

**Status**: done

**OpenSpec changes:**
- `encrypted-attachments` (2026-07-16) — Client-side encrypted file attachments on secrets: AES-256-GCM blob encrypted once under a random file key, RSA-wrapped per recipient (envelope model, no blob duplication); ciphertext blobs at rest in Nextcloud app data, metadata + wrapped keys in own DB tables; admin-configurable per-attachment size limit and per-user quota; inclusion in sharing, GDPR export, and suite-independent encrypted backup; deletion cascade and typed audit events

## Purpose

Secrets frequently arrive with an accompanying file — license keys, TLS certificates and key material, 2FA recovery-code sheets — that belongs with the credential. Encrypted attachments let a user store those files against a secret under Keepiq's zero-knowledge model: the bytes and filename are encrypted in the browser before upload, the server stores only ciphertext it cannot read, and an attachment follows a shared secret to its recipients by re-wrapping a single file key per recipient rather than duplicating the blob. This closes a durable competitive gap — Vaultwarden and Psono ship attachments while Nextcloud Passwords has lacked them since 2019 — without introducing any new cryptographic primitive beyond the existing RSA/AES suite (ADR-003).

## Requirements

### Requirement: Client-side encrypted attachment upload
The system MUST allow the owner of a secret to attach a file whose bytes, filename, and content-type are encrypted in the browser before upload, storing only ciphertext and non-content metadata server-side.

#### Scenario: Upload stores ciphertext only
@e2e exclude Client-side encryption in the store the upload control calls; covered by tests/vitest/attachment-crypto.spec.js 'uploads only ciphertext — no plaintext bytes, filename, or raw key in the request' (vitest).
- GIVEN an owner with an unlocked vault viewing a secret they own
- WHEN they upload a file as an attachment
- THEN the browser MUST encrypt the bytes and metadata under a random AES-256-GCM file key, RSA-wrap that key under the owner's public certificate, and POST only ciphertext
- AND no HTTP request MUST contain the plaintext bytes, plaintext filename, or unwrapped file key

### Requirement: Single-blob envelope with per-recipient key wrapping
The system MUST encrypt an attachment's bytes exactly once under a random file key and store one shared ciphertext blob, representing each party's access as a per-copy grant carrying the file key wrapped under that copy's public certificate. The blob MUST NOT be duplicated per recipient.

#### Scenario: Sharing re-wraps the key, not the blob
@e2e exclude Server-side grant; covered by AttachmentServiceWriteTest::testAddGrantWritesInOrder (one grant row on the existing attachment with the re-wrapped key, no blob write) and AttachmentServiceWriteTest::testAddGrantIsIdempotentPerCopy (phpunit).
- GIVEN an owner shares a secret with an attachment to a recipient with an active EncryptionSuite
- WHEN the share is created
- THEN the browser MUST re-wrap the file key under the recipient's certificate and create a grant referencing the existing blob
- AND the blob MUST NOT be re-uploaded or duplicated

### Requirement: Blob addressing survives relocation
A blob's address has two halves that live in different stores: the AppData
namespace naming the folder, and the `blob_ref` column naming the file inside
it. The system MUST keep them consistent. Changing the namespace without moving
the files, or moving the files without updating the namespace, MUST NOT be
possible as a partial change — the failure is silent, because uploads keep
working, every existing download 404s, and no error is logged.

Relocating blobs MUST go through the storage API rather than the filesystem, so
the file cache moves with the files; a filesystem move leaves the cache naming
paths that no longer exist, which reproduces the same silent 404 one layer down.

A relocation MUST verify each copy before removing its source and MUST NOT
abort the surrounding upgrade on a single failure. Attachment bytes are AES-GCM
ciphertext whose file key is RSA-wrapped per recipient, so a blob orphaned by a
half-finished move cannot be reconstructed from anything the server holds.

BECAUSE a relocation may therefore leave blobs behind, reads MUST resolve the
new location first and fall back to the old one. Preserving a source that
nothing reads protects the bytes and still makes the attachment unavailable,
which is indistinguishable from losing it; availability MUST NOT depend on a
relocation having completed.

Where the destination already holds that name, the system MUST compare the two
before treating either as canonical. Equal size means the relocation already
ran and the source is redundant. Different size means two distinct blobs share
a reference: both MUST be left in place and reported, since reads resolve the
new location first and choosing between two ciphertexts is a decision about
data, not a rename.

#### Scenario: Relocation verifies before deleting
@e2e exclude Storage-layer relocation with no UI surface; covered by MoveAttachmentBlobsTest.
- GIVEN a blob exists under the old namespace
- WHEN it is relocated and the copy does not match the source's byte count
- THEN the source MUST be left in place and the mismatch reported

#### Scenario: A blob left behind stays readable
@e2e exclude Storage-layer relocation with no UI surface; covered by AttachmentServiceTest.
- GIVEN a blob the relocation declined to move, still under the old namespace
- WHEN it is downloaded
- THEN the bytes MUST be returned from the old namespace

#### Scenario: An equal-sized destination is already-relocated
@e2e exclude Storage-layer relocation with no UI surface; covered by MoveAttachmentBlobsTest.
- GIVEN the destination holds that name at the same size
- WHEN relocation runs
- THEN the source MUST be removed and nothing reported

#### Scenario: Relocation refuses to overwrite
@e2e exclude Storage-layer relocation with no UI surface; covered by MoveAttachmentBlobsTest.
- GIVEN the destination holds that name at a DIFFERENT size
- WHEN relocation runs
- THEN both copies MUST be left untouched and the conflict reported

#### Scenario: Nothing to relocate is not an error
@e2e exclude Storage-layer relocation with no UI surface; covered by MoveAttachmentBlobsTest.
- GIVEN an install with no blobs under the old namespace
- WHEN relocation runs
- THEN it MUST complete without error and without touching storage

### Requirement: Per-attachment size limit and per-user quota
The system MUST enforce an admin-configurable per-attachment maximum size (default 25 MiB) and per-user storage quota (default 100 MiB) in stored ciphertext bytes, server-side at upload time.

#### Scenario: Quota exhaustion rejected
@e2e exclude API-only refusal; covered by AttachmentServiceTest::testUploadEnforcesQuota (phpunit).
- GIVEN a user at or near their attachment quota
- WHEN an upload would exceed the quota
- THEN the server MUST reject it and persist nothing
- AND deleting an attachment MUST reclaim the freed bytes

### Requirement: Attachments included in export and backup
The system MUST include attachments in the GDPR personal-data export and in the suite-independent encrypted backup, with metadata and wrapped keys server-side and decrypted content assembled client-side.

#### Scenario: Encrypted backup restores attachments
@e2e exclude Server-side restore with no screen of its own; covered by tests/Unit/Backup/ArchiveTest.php::testWriteThenVerifyRoundTrip (the attachment blob is archived as the stored ciphertext) and tests/Unit/Backup/RestoreCommandTest.php::testRestoreWarnsConfirmsAndReplacesEveryTable (the attachment rows and blobs come back as archived) (phpunit)

- GIVEN a backup produced from a vault containing attachments
- WHEN it is restored with the correct passphrase
- THEN each secret's attachments MUST be reproduced, decryptable from the passphrase alone

### Requirement: Attachment deletion cascade
The system MUST delete a secret's attachments (grants and reference-counted blobs) when the secret is deleted, when a containing folder is cascade-deleted, and when a user's account data is deleted; revoking a recipient's share or suite MUST remove only that recipient's grants.

#### Scenario: Deleting a secret removes its attachments
@e2e exclude Server-side cascade with no visual surface; covered by AttachmentServiceTest::testDeleteForSecretGcsBlobsIdempotently and ::testBlobSurvivesWhileGrantsRemain (phpunit).
- GIVEN a secret with attachments
- WHEN the owner deletes it
- THEN all grants MUST be deleted, every blob whose last grant was removed MUST be unlinked, and quota MUST be reclaimed

### Requirement: Attachment operations are auditable
The system MUST dispatch typed events for attachment upload, download, and deletion carrying only non-sensitive identifiers — never the plaintext filename, file key, or content.

#### Scenario: Upload dispatches a content-free event
@e2e exclude covered by tests/Unit/Service/AttachmentServiceWriteTest.php::testUploadWritesInOrder (the completed upload dispatches one attachment.uploaded audit event whose metadata is only secretId and sizeBytes, no filename or key; phpunit, run green locally, a mutant adding a filename key to the metadata is caught)
- GIVEN an attachment is uploaded
- WHEN the upload completes
- THEN an `AttachmentUploadedEvent` MUST be dispatched carrying only attachment id, secret id, ciphertext size, and timestamp

### Requirement: Add attachments from the create and edit secret dialogs

The create and edit secret dialogs MUST offer a drop zone with an Add file button at the bottom of the form, where the user can drop or pick one or more files. The files MUST wait in the dialog and MUST NOT be uploaded before Create or Save succeeds. After the secret is saved, each file MUST be encrypted in the browser and uploaded exactly as an upload from the secret detail sidebar, under the same per-attachment size limit and per-user quota. When an upload is refused, the secret MUST stay saved, the dialog MUST stay open and show the refused file with the server's reason and Retry and Remove actions, and retrying MUST NOT create the secret again. Files MUST only be added where the sidebar allows uploads: the user owns the secret and the vault is not offline read-only. Files already listed when that stops being true MUST stay listed with the reason, and the save MUST wait until they are removed. The edit dialog MUST report the secret saved to its caller once, when it closes.

#### Scenario: A vault user creates a login with a recovery-codes file
@e2e exclude Covered by tests/dialogs/SecretCreateDialog.attachments.spec.js 'uploads the files to the created secret and closes' and tests/vitest/attachment-crypto.spec.js 'uploads only ciphertext — no plaintext bytes, filename, or raw key in the request' (secret created, dropped file uploaded to it as ciphertext, dialog closes) (vitest).

- **GIVEN** a vault user with an unlocked vault in the New secret dialog on /secrets
- **WHEN** the user fills in a login, drops "recovery-codes.png" on the drop zone and chooses Create secret
- **THEN** the login is created and "recovery-codes.png" is uploaded as its attachment, encrypted in the browser
- **AND** the dialog closes

#### Scenario: Cancel uploads nothing
@e2e exclude Covered by tests/dialogs/SecretEditDialog.attachments.spec.js 'uploads nothing on Cancel' (a waiting file is not uploaded after Cancel) (vitest).

- **GIVEN** a vault user in the Edit secret dialog with a file waiting in the drop zone
- **WHEN** the user chooses Cancel
- **THEN** no attachment is uploaded

#### Scenario: A file over the size limit is refused after the save
@e2e exclude Covered by tests/dialogs/SecretCreateDialog.attachments.spec.js 'stays open on a refused file and only retries the upload' and 'closes when the refused file is removed' (secret created once, dialog stays open with the server reason, retry re-uploads only, removing the file closes without a second create) (vitest).

- **GIVEN** a vault user in the New secret dialog with a file larger than the per-attachment limit waiting
- **WHEN** the user chooses Create secret
- **THEN** the secret is created
- **AND** the dialog stays open and shows the file with the server's reason, Retry and Remove
- **AND** removing the file closes the dialog without creating a second secret

#### Scenario: Files stay listed when the destination changes
@e2e exclude Covered by tests/dialogs/SecretCreateDialog.attachments.spec.js 'keeps added files when switching to a team folder and blocks the save until they are removed' (file stays listed with an unavailable reason, save blocked until removed) (vitest).

- **GIVEN** a vault user in the New secret dialog with "codes.png" waiting in the drop zone
- **WHEN** the user picks a team folder they can write to but do not own
- **THEN** "codes.png" stays listed with the reason it cannot be added
- **AND** Create secret is unavailable until the file is removed

#### Scenario: No drop zone on a shared copy
@e2e exclude Covered by tests/dialogs/SecretEditDialog.attachments.spec.js 'offers no drop zone on a shared copy' (no AttachmentDropZone on a shared copy) (vitest).

- **GIVEN** a vault user editing a secret that was shared with them
- **WHEN** the Edit secret dialog opens
- **THEN** no drop zone is shown

## User Stories

- As a user, I want to attach a license file to its secret so that the key and its file stay together
- As a user, I want my attachments encrypted client-side so that the server can never read them
- As a user, I want an attachment to follow a secret I share so that my colleague gets the file too
- As a user, I want my attachments in my GDPR export and encrypted backup so that nothing is left behind or lost
- As an admin, I want to cap attachment size and per-user storage so that the instance stays within budget

## Acceptance Criteria

- [ ] Attachment bytes, filename, and content-type are encrypted client-side; server stores only ciphertext + non-content metadata
- [ ] One physical blob per file, deduplicated across owner and recipients; only the wrapped file key is per-recipient
- [ ] Sharing re-wraps the file key without re-uploading the blob; the blob is removed only when its last grant is deleted
- [ ] Per-attachment size limit and per-user quota are admin-configurable and enforced server-side
- [ ] Attachments appear in GDPR export and the suite-independent encrypted backup, and restore from it
- [ ] Deleting a secret, cascading a folder, or deleting an account removes attachments and reclaims quota
- [ ] Revoking a recipient's share/suite removes only their grants; the owner's attachment survives
- [ ] Upload/download/delete dispatch typed audit events carrying no filename, key, or content

## Notes

- Storage backend (provisional): ciphertext blobs in Nextcloud app data (`IAppData`); metadata + wrapped keys in own DB tables (`keepiq_attachments`, `keepiq_attachment_grants`). See the change's design "Decisions made under uncertainty".
- Out of scope for v1: server-side preview/thumbnailing/scanning (impossible under ADR-003), and attachments on link shares / secret requests (deferred).
- Related ADRs: ADR-001 (own DB tables), ADR-003 (RSA/AES encryption architecture).
