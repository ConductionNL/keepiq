## ADDED Requirements

### Requirement: Passwork JSON Export Import

The system MUST import a Passwork JSON export (Passwork's "Export data" in JSON format) in the browser, offered in the import wizard as "Passwork (JSON export)". The parser MUST map each Passwork password onto a Keepiq secret: name→name, login→login, password→key, url→url, note and description→notes. The Passwork vault name MUST be the first folder segment and the Passwork folder chain MUST follow it; each vault and folder name MUST stay one folder, also when it contains a `/` (which becomes `-`, since a folder name may not hold a slash, as for the root folder), and a vault or folder without passwords MUST still be created. A custom field of type `totp` that is an authenticator key MUST go on the login's own `totp` field; a custom field of type `password` MUST be kept as an additional field that starts masked (the `hidden` schema switch); tags MUST become the secret's Keepiq tags; every other custom or unrecognised field MUST be kept as an additional field, never dropped, except the redundant `folderName`, which the folder path already carries. A password that had attachments MUST get a note that the attachment is not included in the Passwork export. As with every format, parsing MUST stay client-side (ADR-003).

#### Scenario: Passwork JSON export imported through the wizard
- **GIVEN** an unlocked vault
- **WHEN** a user picks "Passwork (JSON export)" and uploads a Passwork JSON export
- **THEN** each password MUST become a Keepiq secret under the folder path vault/folder/subfolder
- **AND** the secret MUST appear in the vault after the commit

#### Scenario: Passwork fields mapped without loss
@e2e exclude Pure parser mapping; covered by tests/vitest/import-passwork-json.spec.js 'maps fields, vault + folder path, TOTP, custom fields and tags', 'keeps unknown fields as additional fields instead of dropping them' and 'notes attachments the export left out' (vitest).
- **WHEN** a Passwork password carries a `totp` custom field, other custom fields, tags, a field the parser does not know, and attachments
- **THEN** the TOTP seed MUST be on the login's `totp` field
- **AND** the other custom fields and the unknown field MUST be additional fields
- **AND** the tags MUST be the secret's Keepiq tags
- **AND** the notes MUST say the attachment is not included in the Passwork export

#### Scenario: Not a Passwork export
@e2e exclude Parser refusal; covered by tests/vitest/import-passwork-json.spec.js 'throws on a file that is not a Passwork export' (vitest).
- **WHEN** the file holds no vaults, folders or passwords
- **THEN** the wizard MUST fail at the parse step with a Passwork-specific message and create nothing

#### Scenario: A password custom field starts masked
@e2e exclude Parser mapping onto the existing hidden-field schema; covered by tests/vitest/import-passwork-json.spec.js 'masks a password-type custom field' and tests/vitest/bitwarden-json.golden.spec.js 'masks a hidden custom field (type 1)' (vitest). The masked view itself is covered by vault-custom-fields.
- **WHEN** a Passwork password carries a custom field of type `password` (or a Bitwarden item a hidden custom field)
- **THEN** that additional field MUST carry the `hidden` schema switch, so the detail view shows it masked with reveal and copy

#### Scenario: A slash in a vault or folder name stays in one folder
@e2e exclude Folder path assembly; covered by tests/vitest/import-passwork-json.spec.js 'keeps a slash inside a vault or folder name in one folder' and tests/store/import.spec.js 'keeps a parser's verbatim folder segments' (vitest).
- **WHEN** a Passwork vault is named `Clients A/B`
- **THEN** its passwords MUST land in one folder named `Clients A-B`, not in `Clients A` / `B`

#### Scenario: Empty vaults and folders are created
@e2e exclude Commit-step folder creation against the folders API; covered by tests/vitest/import-passwork-json.spec.js 'lists every vault and folder path, also the empty ones' and tests/store/import.spec.js 'creates the source folders no item lands in' (vitest).
- **WHEN** the export holds a vault or folder without passwords
- **THEN** the import MUST create that folder at its place in the tree
