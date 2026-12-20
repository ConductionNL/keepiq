## ADDED Requirements

### Requirement: Passwork JSON Export Import

The system MUST import a Passwork JSON export (Passwork's "Export data" in JSON format) in the browser, offered in the import wizard as "Passwork (JSON export)". The parser MUST map each Passwork password onto a Keepiq secret: name→name, login→login, password→key, url→url, note and description→notes. The Passwork vault name MUST be the first folder segment and the Passwork folder chain MUST follow it. A custom field of type `totp` that is an authenticator key MUST go on the login's own `totp` field; tags and every other custom or unrecognised field MUST be kept as additional fields, never dropped. A password that had attachments MUST get a note that the attachment is not included in the Passwork export. As with every format, parsing MUST stay client-side (ADR-003).

#### Scenario: Passwork JSON export imported through the wizard
- **GIVEN** an unlocked vault
- **WHEN** a user picks "Passwork (JSON export)" and uploads a Passwork JSON export
- **THEN** each password MUST become a Keepiq secret under the folder path vault/folder/subfolder
- **AND** the secret MUST appear in the vault after the commit

#### Scenario: Passwork fields mapped without loss
@e2e exclude Pure parser mapping; covered by tests/vitest/import-passwork-json.spec.js 'maps fields, vault + folder path, TOTP, custom fields and tags', 'keeps unknown fields as additional fields instead of dropping them' and 'notes attachments the export left out' (vitest).
- **WHEN** a Passwork password carries a `totp` custom field, other custom fields, tags, a field the parser does not know, and attachments
- **THEN** the TOTP seed MUST be on the login's `totp` field
- **AND** the other custom fields, the tags and the unknown field MUST be additional fields
- **AND** the notes MUST say the attachment is not included in the Passwork export

#### Scenario: Not a Passwork export
@e2e exclude Parser refusal; covered by tests/vitest/import-passwork-json.spec.js 'throws on a file that is not a Passwork export' (vitest).
- **WHEN** the file holds no vaults, folders or passwords
- **THEN** the wizard MUST fail at the parse step with a Passwork-specific message and create nothing
