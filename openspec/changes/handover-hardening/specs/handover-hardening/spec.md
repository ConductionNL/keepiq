## ADDED Requirements

### Requirement: Handovers stay off until the release gate has evidence (REQ-HHD-001)

The system MUST keep the admin setting `client_handover_enabled` off by default, MUST refuse to turn it on while any gate item of design D2 has no recorded evidence or Ruben's acceptance of the gate is not recorded, and MUST stop every reveal at once when it is turned off, leaving pending items sealed until they expire. Board: conduction/CnKqHandover ("Overdragen via het portaal").

#### Scenario: The switch refuses without evidence (conduction/CnKqHandover)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** an admin on the keepiq admin settings with the penetration test item still open
- **WHEN** they try to turn on client handovers
- **THEN** the setting stays off and the page names the open item

#### Scenario: Turning off stops reveals (conduction/PtCredentialReveal)
@e2e exclude spec first: an API-level effect; covered in PortalHandoverControllerTest
- **GIVEN** a pending item and client handovers turned off
- **WHEN** Fatima presses Tonen
- **THEN** keepiq answers 404 and the item stays sealed

### Requirement: A reviewed threat model covers the portal reveal (REQ-HHD-002)

The project MUST keep `docs/security/handover-threat-model.md` covering at least the threats in design D1, MUST state in it that the server serving the portal's JavaScript can defeat any browser crypto, and MUST record a review by someone other than its author before the gate passes. Board: conduction/PtCredentialReveal ("Zo blijft het veilig").

#### Scenario: The model names the server that serves the page (conduction/PtCredentialReveal)
@e2e exclude spec first: a document review; checked at gate time
- **GIVEN** the threat model
- **WHEN** the reviewer reads it
- **THEN** it states what an instance admin or code execution on the server can do to a pending and to a revealed item

### Requirement: Reveal pages run only the portal's own script (REQ-HHD-003)

The portal pages that render a reveal MUST be served with a content security policy that allows no inline script, no `eval` and no script from another origin, MUST render the staff note and every label as text, and MUST load no analytics or third-party resource; the gate MUST hold evidence of the policy on both portals. Board: conduction/PtCredentialReveal, commonground/PtCredentialReveal.

#### Scenario: A note with markup is shown as text (commonground/PtCredentialReveal)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** a staff note containing `<img src=x onerror=alert(1)>`
- **WHEN** Sanne opens the reveal page
- **THEN** she sees the characters as text and no script runs

### Requirement: The content key is handled so no copy outlives the item (REQ-HHD-004)

The system MUST mark the content key and the plaintext as sensitive parameters, MUST clear them from memory after use, MUST never write them to a log, exception, audit entry or response other than the one reveal, and MUST mark an item `expired` with reason `key_unavailable` and tell its creator to resend when its wrapped key cannot be unwrapped. Board: conduction/CnKqHandovers ("Opnieuw").

#### Scenario: The instance secret changed (conduction/CnKqHandovers)
@e2e exclude spec first: needs a changed instance secret; covered in HandoverSealerTest
- **GIVEN** a pending item wrapped under the old instance secret
- **WHEN** a recipient reveals it after the secret changed
- **THEN** nothing is returned, the item is `expired` with reason `key_unavailable`, and Noor gets a notification to resend

#### Scenario: An exception during opening carries no key (conduction/PtCredentialReveal)
@e2e exclude spec first: a log assertion; covered in HandoverSealerTest
- **GIVEN** opening fails on the additional data
- **WHEN** the error is logged
- **THEN** the log line names the item id and the failed check and holds no key, ciphertext or value

### Requirement: Every handover endpoint is rate limited (REQ-HHD-005)

The system MUST apply the limits of design D3 to the portal reveal, list, log, confirm and rotation request endpoints and to staff handover creation, MUST answer 429 over a limit, and MUST alert the item's creator after three throttled reveal attempts on the same item. Board: conduction/PtCredentialReveal.

#### Scenario: Repeated reveal attempts are throttled (conduction/PtCredentialReveal)
@e2e exclude spec first: a throttling contract; covered in PortalHandoverControllerTest
- **GIVEN** a subject who made 10 reveal attempts this hour
- **WHEN** an eleventh arrives
- **THEN** keepiq answers 429 and writes `handover_item.reveal_throttled`

### Requirement: The audit is checked against the handover states every night (REQ-HHD-006)

The system MUST compare every handover item's recorded state changes with its audit entries every night, and MUST alert the administrators with the item ids when an entry is missing. Board: conduction/CnKqHandover ("Vastgelegd in het logboek"), conduction/PtCredentials ("Dit logboek is hetzelfde als wat Conduction ziet").

#### Scenario: A missing reveal entry is found (conduction/CnKqHandovers)
@e2e exclude spec first: a background job; covered in HandoverAuditReconcileJobTest
- **GIVEN** an item `shown` at 09:48 whose `handover_item.revealed` entry was not written because the audit listener failed
- **WHEN** the nightly reconciliation runs
- **THEN** the administrators get a notification naming the item

### Requirement: Handover data is kept no longer than stated (REQ-HHD-007)

The system MUST delete sealed material at reveal, revoke or expiry, MUST purge handover and item rows after the audit retention window, MUST anonymise recipient and revealer names when their portal account is deleted, and the gate MUST hold a written statement per platform that runs handovers of its backup retention and of the fact that pending items stay readable in backups for that retention. Board: conduction/PtCredentialDone ("De sleutel staat niet meer in het portaal").

#### Scenario: A year-old handover is purged (conduction/CnKqHandovers)
@e2e exclude spec first: needs time to pass; covered in HandoverRetentionJobTest
- **GIVEN** an audit retention of 365 days and a handover confirmed 366 days ago
- **WHEN** the purge job runs
- **THEN** the handover and its items are deleted, and the audit entries follow their own retention

### Requirement: No value appears in a transit log (REQ-HHD-008)

The project MUST keep a test that performs a handover and a reveal through portaliq on a test instance at debug log level and scans the Nextcloud log, the web server access and error logs and portaliq's relay log for the revealed value and the content key, and the gate MUST hold that test green. Board: conduction/PtCredentialReveal ("Het stond versleuteld in de kluis").

#### Scenario: The scan finds nothing (conduction/PtCredentialReveal)
@e2e exclude spec first: an environment test run at gate time
- **GIVEN** a reveal of a known test value at debug log level
- **WHEN** the logs are scanned
- **THEN** the value and the key are found nowhere

### Requirement: The sealing and release code is reviewed from outside (REQ-HHD-009)

The project MUST have the sealing, wrapping, release and assertion verification code reviewed and the reveal path penetration tested by an external party before the gate passes, and MUST record each finding as fixed or as accepted by Ruben with a reason. Board: conduction/CnKqHandover.

#### Scenario: An open finding blocks the gate (conduction/CnKqHandover)
@e2e exclude spec first: a process gate; checked at gate time
- **GIVEN** a penetration test finding that is neither fixed nor accepted
- **WHEN** an admin tries to turn on client handovers
- **THEN** the switch refuses and names the finding's gate item
