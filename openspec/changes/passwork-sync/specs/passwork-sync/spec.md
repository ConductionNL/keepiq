## ADDED Requirements

### Requirement: Keepiq declares the Passwork connection (REQ-PWS-001)

The system MUST declare a `passwork` connection in `lib/Settings/connections.json` with `withholdBodies: true`, `passHeaders: ["X-Master-Key-Hash"]`, a `settingsUrl` to the Passwork sync section of the Keepiq admin settings, and an unconfigured message that tells the administrator to link a Passwork source in integriq. The file MUST still validate against integriq's `connections.schema.json`.

#### Scenario: The declaration names the connection and withholds bodies
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** `lib/Settings/connections.json`
- **WHEN** it is validated against integriq's schema
- **THEN** it validates and holds a `passwork` entry with `withholdBodies` set to true

#### Scenario: Without a linked source the sync says so
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** integriq is installed and no source is linked to `passwork`
- **WHEN** a sync owner opens the Passwork sync dialog
- **THEN** the dialog says the connection is not linked yet and links to integriq's Integrations page
- **AND** no call to Passwork is made

### Requirement: Only sync owners reach Passwork, and only on read paths (REQ-PWS-002)

The system MUST offer `POST /api/v1/passwork-sync/call` with a method, a path, a query and the master key hash. It MUST check, before any call, that the caller is a sync owner named in the Keepiq admin settings. It MUST accept only the read paths listed in design D2, and a `POST /api/v1/batch` only when every sub-request is a `GET` on one of them. It MUST pass the call to integriq with `ConnectionCallRequestedEvent` for connection `passwork` and return integriq's status and body. When integriq is not installed, the endpoint MUST answer `not-available` and make no call.

#### Scenario: A sync owner lists the vaults
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** Ruben is a sync owner and `passwork` is linked
- **WHEN** his browser asks for `GET /api/v1/vaults`
- **THEN** integriq calls Passwork with the linked token pair and the given master key hash
- **AND** Ruben's browser receives the vault list

#### Scenario: A user who is not a sync owner is refused
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a Keepiq user who is not a sync owner
- **WHEN** they call the endpoint
- **THEN** the answer is 403 and no event is sent

#### Scenario: A write path is refused
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a sync owner
- **WHEN** the browser asks for `PATCH /api/v1/items/abc`, or a batch holding one `DELETE`
- **THEN** the answer is 400 naming the refused path, and no event is sent

### Requirement: Nothing from Passwork is written outside Keepiq's mapping (REQ-PWS-003)

The system MUST NOT write a Passwork request or response body, a header, an item name, a login, a URL or a folder name to a log, an audit entry, a cache or any table. The call proxy MUST log only the path template and the status. Audit entries for a sync run MUST hold only counts.

#### Scenario: A run leaves no item names in the logs
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a test vault holding an item named `pw-canary-7f3a`
- **WHEN** a full sync run completes
- **THEN** the Nextcloud log, Keepiq's audit trail and integriq's call log, read as text, do not contain `pw-canary-7f3a`

### Requirement: The browser opens Passwork's keys and re-encrypts for Keepiq (REQ-PWS-004)

The system MUST derive the Passwork master key in the browser from the master password and the account's master key options, open the user's Passwork private key, the vault keys and the item keys as design D1 describes, and decrypt the password, custom fields and attachments in the browser. It MUST then store them with Keepiq's own browser encryption. The Passwork master password MUST come from a Keepiq secret the sync owner picks, and MUST be held in memory only for the run. A wrong master password MUST stop the run before any item is fetched.

#### Scenario: A test vault item decrypts to its known values
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** recorded Passwork responses for a test vault whose item `SMTP relay` has password `T3st!pass`
- **WHEN** the reader runs over them with the test master password
- **THEN** it yields `SMTP relay` with key `T3st!pass`, its custom fields and its attachment bytes, and the attachment hash matches

#### Scenario: A wrong master password stops the run
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** the sync owner's master password secret holds an outdated password
- **WHEN** a run starts
- **THEN** the run stops at the key step and says the Passwork master password did not open the account
- **AND** no Keepiq secret is created or changed

### Requirement: Each Passwork vault lands in a Keepiq team folder (REQ-PWS-005)

The system MUST let a sync owner map each Passwork vault to an existing Keepiq team folder, or create one named after the vault (default), and MUST let them leave a vault out. Folders below the vault MUST become folders below the team folder, with the same nesting. Every created secret MUST be shared to the team folder's members through the team folder fan-out.

#### Scenario: A vault becomes a shared team folder
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** Passwork vault `Infra` with folder `Infra/Mail` and the group `infra` in Nextcloud
- **WHEN** the owner maps `Infra` to a new team folder shared with `infra` and runs the sync
- **THEN** the items appear in team folder `Infra`, subfolder `Mail`, for every member of `infra`

### Requirement: Fields, TOTP and attachments map without loss (REQ-PWS-006)

The system MUST map Passwork fields as design D6 lists. A custom of type `totp` MUST go on the secret's own `totp` field. Every other custom MUST become an additional field under its own name, hidden when its Passwork type is `password`. Every attachment MUST become a Keepiq encrypted attachment on that secret, under its original file name. An item with an attachment that fails to decrypt or fails its hash MUST be reported and left out of the run, and MUST NOT be created without it.

#### Scenario: A login with a TOTP seed and a recovery file
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** Passwork item `GitHub admin` with a `totp` custom and attachment `recovery-codes.txt`
- **WHEN** it syncs
- **THEN** the Keepiq secret shows a one-time code from that seed and holds `recovery-codes.txt` with the same bytes

#### Scenario: A broken attachment holds the item back
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** an item whose attachment hash does not match
- **WHEN** it syncs
- **THEN** the run report lists the item and the reason, and no Keepiq secret is created for it

### Requirement: Runs are incremental, and Passwork wins (REQ-PWS-007)

The system MUST keep, per synced item, the Passwork item id, the Keepiq secret id and a fingerprint of the item's Passwork payload, worked out in the browser. A run MUST create a secret for a new item, update the secret when the fingerprint changed, and leave it untouched when it did not. An update MUST overwrite edits made in Keepiq, and the overwritten value MUST stay available as a version. An item that is no longer in its vault MUST go to the Keepiq trash and MUST NOT be purged. A second run over an unchanged vault MUST change nothing.

#### Scenario: An edit in Passwork reaches Keepiq and keeps the old value
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a synced item whose password Robert also changed in Keepiq
- **WHEN** someone changes it in Passwork and the next run completes
- **THEN** the Keepiq secret holds the Passwork password
- **AND** Robert's value is listed in its version history

#### Scenario: An unchanged vault syncs to zero changes
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a vault synced a minute ago
- **WHEN** the owner presses Sync now
- **THEN** the report says 0 created, 0 updated, 0 trashed, and fetches no item bodies

#### Scenario: A deleted item goes to the trash
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a synced item deleted in Passwork
- **WHEN** the next run completes
- **THEN** its Keepiq secret is in the trash and can be restored

### Requirement: The owner sees each run and can resume it (REQ-PWS-008)

The system MUST show, after each run, the counts created, updated, unchanged, trashed and failed, the attachments moved, and each failed item with its reason. It MUST write the item mapping per item, so an interrupted run continues from the last written item. It MUST offer Sync now and Sync while open; the latter runs every 15 minutes while the dialog's tab stays open and the vault stays unlocked.

#### Scenario: A closed tab resumes where it stopped
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a run that synced 400 of 900 items before the tab closed
- **WHEN** the owner presses Sync now again
- **THEN** the 400 synced items count as unchanged and the run continues with the rest

### Requirement: An administrator stops the sync at cutover (REQ-PWS-009)

The system MUST let an administrator stop the sync. Stopping it MUST refuse further proxy calls, keep every synced secret as an ordinary Keepiq secret, and keep the mapping as a record of origin. Each secret MUST show that it came from Passwork and when it last synced.

#### Scenario: After cutover the secrets stay and the sync is gone
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a completed sync
- **WHEN** an administrator stops it
- **THEN** Sync now is no longer offered, the proxy answers 409 `stopped`, and every synced secret is still in its team folder
