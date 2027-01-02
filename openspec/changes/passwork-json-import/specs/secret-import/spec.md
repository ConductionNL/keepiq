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
- **WHEN** a Passwork password carries a custom field of type `password` (or a Bitwarden item a hidden custom field)
- **THEN** that additional field MUST carry the `hidden` schema switch, so the detail view shows it masked with reveal and copy

#### Scenario: A slash in a vault or folder name stays in one folder
- **WHEN** a Passwork vault is named `Clients A/B`
- **THEN** its passwords MUST land in one folder named `Clients A-B`, not in `Clients A` / `B`

#### Scenario: Empty vaults and folders are created
- **WHEN** the export holds a vault or folder without passwords
- **THEN** the import MUST create that folder at its place in the tree

### Requirement: Passwork vaults stay separate and can become team folders

The Passwork importer MUST key each vault by its Passwork id, not by its name: two vaults with the same name MUST land in two separate top-level folders, the second and later ones named with a ` (2)`, ` (3)` suffix in export order. The import wizard MUST offer, for a Passwork export, the option "Import each Passwork vault as a team folder", on by default. With the option on, each vault's top-level folder MUST be shared as a team folder (team-folder-sharing) with the importing user as its owner, and the wizard MUST let the user pick Nextcloud users and groups as members per vault before the commit; a vault with no members picked MUST still become a team folder with only its owner. Sharing MUST use the existing team folder fan-out (per-recipient RSA copies, ADR-003), never a shared symmetric key, and MUST happen after the items are created, so a failed share leaves the imported items in the owner's folder. The JSON export carries no vault permissions; when the Passwork sync (passwork-sync) is configured and can read a vault's members, the wizard MAY prefill that vault's members from it, and the user MUST still confirm them. With the option on, each vault MUST be shown as a named row with a destination: the team folder the importer can write to whose name matches the vault's, else a new team folder named after the vault; the importer MUST be able to change any row to another existing team folder, a new team folder with a name of their own, or no team folder, and the wizard MUST NOT let two rows land in one place without the importer confirming it (keepiq#2962). With the option off, the vaults MUST be plain private folders of the importing user, still kept separate.

#### Scenario: Two vaults with the same name stay separate
@e2e exclude Pure parser mapping; covered by tests/vitest/import-passwork-json.spec.js 'keeps two same-named vaults apart' (vitest).
- **GIVEN** a Passwork export with two vaults named `Clients` (ids `v1`, `v2`)
- **WHEN** the export is parsed
- **THEN** the passwords of `v1` MUST be under the folder `Clients`
- **AND** the passwords of `v2` MUST be under the folder `Clients (2)`

#### Scenario: Each vault becomes a team folder with the picked members
- **GIVEN** a Passwork export with the vaults `Ops` and `Finance`, and the option "Import each Passwork vault as a team folder" on
- **WHEN** the user picks the group `ops` as members of `Ops`, picks nobody for `Finance`, and commits
- **THEN** the folder `Ops` MUST be a team folder owned by the user with the group `ops` as member
- **AND** the folder `Finance` MUST be a team folder owned by the user with no other member

#### Scenario: A failed share keeps the imported items
@e2e exclude A refused share cannot be provoked on a live instance without breaking it; covered by tests/store/importVaultTeamFolders.spec.js 'keeps the items and names the vault when its share fails' and 'lists a vault whose sharing fails and goes on with the others' (vitest).
- **WHEN** sharing a vault's folder as a team folder fails after its items were created
- **THEN** the items MUST stay in the user's own folder
- **AND** the wizard summary MUST name the vault whose sharing failed

#### Scenario: The option off imports private folders
- **WHEN** the user switches the option off and commits
- **THEN** every vault MUST be a private folder of the importing user, and same-named vaults MUST still be separate

#### Scenario: Every vault is a named row
- **GIVEN** a Passwork export with the vaults `Algemeen` and `Backoffice`
- **WHEN** the wizard reaches the folders step with "Import each Passwork vault as a team folder" on
- **THEN** the step MUST show a table with one row per vault: the vault name, its number of passwords, the destination and the members
- **AND** no control MUST be shown without the name of the vault it belongs to

#### Scenario: A vault is matched to an existing team folder by name
- **GIVEN** the importer can write to a team folder named `Algemeen`
- **WHEN** the step opens
- **THEN** the row for `Algemeen` MUST propose "Existing: Algemeen" and show that folder's current members, read-only

#### Scenario: A vault without a match proposes a new team folder
- **GIVEN** no team folder is named `Backoffice`
- **WHEN** the step opens
- **THEN** the row for `Backoffice` MUST propose "New: Backoffice", with the name editable and a member picker (users and groups)

#### Scenario: The proposal can be changed
- **GIVEN** any row
- **WHEN** the importer opens its destination
- **THEN** they MUST be able to pick another existing team folder, switch to a new one with a name of their own, or choose not to share the vault (it stays a folder in their own vault)

#### Scenario: Two vaults cannot silently land in one place
- **GIVEN** two rows that point at the same existing team folder, or two new rows with the same name
- **WHEN** the importer goes on
- **THEN** the step MUST say which rows collide and ask to confirm the merge or change one

#### Scenario: Two new team folders with the same name become one
- **GIVEN** two rows whose destination is a new team folder with the same name, and the importer confirmed the merge
- **WHEN** the import commits
- **THEN** the first vault MUST be shared as the team folder with its picked members, and the second vault's items and sub-folders MUST move into that team folder, so no two team folders carry one name
- **AND** the summary MUST count one new team folder and list the second vault as placed in it (keepiq#3000)
- **AND** if the second vault's items cannot move, the summary MUST list that vault as failed and its items stay where they are

#### Scenario: The commit follows the rows
- **GIVEN** the rows as confirmed
- **WHEN** the import commits
- **THEN** the items of a vault matched to an existing team folder MUST be created in that team folder, a new team folder MUST be created and shared with its picked members
- **AND** the summary MUST list per vault where it went and which failed
