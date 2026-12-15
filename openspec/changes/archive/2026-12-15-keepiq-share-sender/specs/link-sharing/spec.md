## ADDED Requirements

### Requirement: A staff member shares an item with a client through one dialog (REQ-KSS-001)
The secret page MUST offer "Deel via link met een klant", opening a dialog from `src/dialogs/` (never inline). The dialog MUST take the recipient, an optional environment, which fields go along, the expiry (24 hours, 7 days or 30 days, preselected from app config, 7 days when unset) and a note. The view count MUST be one and not editable. A live preview MUST show the mail and the page without any field value.

#### Scenario: Sharing with a pipelinq contact
- **GIVEN** pipelinq is installed and holds the contact "Fatima el Idrissi" with e-mail and phone
- **WHEN** a staff member opens "Deel via link met een klant" on a secret and picks Fatima
- **THEN** the dialog fills her name and e-mail, the expiry shows the configured default and the view count shows one
- **AND** the preview shows the mail and page with Fatima's name and no field value

#### Scenario: The sent dialog shows what the link carries
- **GIVEN** a staff member shares the fields "Login" and "API key" with a note
- **WHEN** the link is sent
- **THEN** the sent dialog shows "Wat de link toont" with the two field names and the note
- **AND** the field names come from the plaintext in the sender's browser and are not stored in clear on the server

### Requirement: The recipient comes from pipelinq when it is installed (REQ-KSS-006)
When pipelinq is installed the dialog MUST offer its contacts (name, e-mail, phone), and when stackiq is installed its environments. Without them it MUST take the recipient's name and e-mail as text and leave the environment out.

#### Scenario: Sharing without pipelinq or stackiq
- **GIVEN** neither pipelinq nor stackiq is installed
- **WHEN** a staff member opens the dialog
- **THEN** it asks for the recipient's name and e-mail as text, shows no environment picker, and every other part works

#### Scenario: Contact persons come through an event pipelinq answers as the sender
@e2e exclude the event round trip is asserted by PHPUnit on LinkShareContactsController and pipelinq's listener
- **GIVEN** pipelinq is installed and answers `LinkShareContactsRequestedEvent`
- **WHEN** the sender types two or more characters of a name, e-mail address or organisation
- **THEN** keepiq offers at most 20 contact persons with name, e-mail and phone, read with the sender's own rights, and refuses a row without a name or a valid e-mail address
- **AND** when nobody answers or the answer fails the dialog keeps the text fields

### Requirement: The passphrase is generated, always required and passed on outside the mail (REQ-KSS-002)
The dialog MUST generate a passphrase of four words from the configured word list and a number, in the browser, and MUST NOT let the share be saved without one. The sender MUST choose how it is passed on: "Ik bel <naam> en lees hem voor" or "<naam> kent hem al". The passphrase MUST NOT be sent to the server, stored, logged or put in the mail.

#### Scenario: The passphrase never leaves the browser
@e2e exclude the absence of a value in requests is asserted by vitest on the request payloads and PHPUnit on the stored row
- **GIVEN** a staff member saves a share with the generated passphrase and "Ik bel Fatima en lees hem voor"
- **WHEN** the share is created
- **THEN** no request carries the passphrase and the stored share holds only the ciphertext and the chosen way of passing it on
- **AND** the mail to Fatima does not contain it

### Requirement: The "Delen" tab shows what became of each link share (REQ-KSS-003)
The secret page MUST have a "Delen" tab listing the item's link shares with recipient, expiry and status: verstuurd, geopend, getoond, bevestigd, or the end states verlopen and ingetrokken, derived from the share and its audit trail. Only a user who may share the item MUST be able to read it.

#### Scenario: A share that was opened but not yet revealed
- **GIVEN** a link share for Fatima whose page was opened and whose secret was not yet shown
- **WHEN** the staff member opens the "Delen" tab
- **THEN** the share shows verstuurd and geopend reached, getoond and bevestigd not yet

#### Scenario: Another user's item
- **GIVEN** a user who may not share an item
- **WHEN** that user asks for the item's link shares
- **THEN** the answer is the same not-found as for an unknown item

### Requirement: The sender can remind, resend, revoke and record the read-out (REQ-KSS-004)
Each live share in the "Delen" tab MUST offer herinner (through `HandoverReminders`), opnieuw sturen and intrekken (the existing revoke). The sender MUST be able to record "wachtwoordzin telefonisch doorgegeven", which adds an audit entry. The tab MUST show the share's log through `LinkShareAuditTrail`.

#### Scenario: Revoking a share
- **GIVEN** a live link share for Fatima
- **WHEN** the staff member chooses intrekken
- **THEN** the share shows ingetrokken and its link answers the generic not-found

#### Scenario: Recording that the passphrase was read out
- **WHEN** the staff member records "wachtwoordzin telefonisch doorgegeven"
- **THEN** the log shows that entry with the staff member and the time, and no passphrase

### Requirement: An unopened share gets one reminder (REQ-KSS-005)
A link share that is sent and not opened after the configured delay (48 hours when unset) MUST get one reminder to the recipient, without the secret or the passphrase. A share that is opened, expired or revoked MUST NOT be reminded.

#### Scenario: No opening in 48 hours
@e2e exclude a background job; covered by PHPUnit with a fixed clock
- **GIVEN** a share sent 49 hours ago and never opened, with no reminder delay configured
- **WHEN** the reminder job runs
- **THEN** the recipient gets one reminder and a second run sends none

### Requirement: The portal is offered where a client app keeps the clients (REQ-KSS-007)
When a client app keeps the clients and the user may hand over to them, the dialog MUST offer "Liever via het portaal", which opens the portal handover form for the same item and the chosen client. After sending, the dialog MUST suggest the portal for next time, naming the recipient, with a link to the client app to invite them. Without such an app neither MUST appear.

#### Scenario: Preferring the portal
- **GIVEN** pipelinq keeps the clients and the staff member chose Gemeente Zuiddrecht in the dialog
- **WHEN** they choose "Liever via het portaal"
- **THEN** the portal handover form opens with this item and Gemeente Zuiddrecht filled in

#### Scenario: The portal suggested after sending
- **GIVEN** pipelinq keeps the clients and a link was just sent to Fatima el Idrissi
- **WHEN** the sent dialog shows
- **THEN** it says that with a portal account Fatima sees all access details in one place, without mail or passphrase, and offers "Nodig Fatima uit voor het portaal" in the client app

#### Scenario: No client app
- **GIVEN** no app keeps the clients
- **WHEN** a staff member shares a link
- **THEN** the dialog shows neither "Liever via het portaal" nor the suggestion
