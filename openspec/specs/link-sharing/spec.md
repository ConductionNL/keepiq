# Link Sharing Specification

**Status**: in-progress

**OpenSpec changes:**
- `implement-link-sharing` (2026-03-31) — Full implementation: link creation, Argon2id snapshot encryption, brute-force protection, access page, usage limits

## Purpose

A user can share a secret with an external party via a one-time or limited-use link. The link recipient enters a password to decrypt the secret. The sharing user sets how many times the link can be used; when the limit is reached, the share is automatically removed.

This allows secrets to be securely handed off to parties without Nextcloud accounts.

## Data Model

### LinkShare

| Field | Type | Encrypted | Notes |
|-------|------|-----------|-------|
| `id` | UUID | No | Primary key |
| `secret_id` | FK | No | The secret being shared |
| `token` | string | No | URL-safe random token with at least 128 bits of entropy (generated via `random_bytes()`), part of the share link |
| `encrypted_secret_snapshot` | text | Yes | Encrypted copy of the secret at share creation time |
| `encryption_suite_id` | FK | No | Suite used to encrypt the snapshot |
| `usage_limit` | int | No | Max number of accesses; minimum 1, maximum 10, default 1; unlimited is not allowed |
| `usage_count` | int | No | Times the link has been accessed and decrypted |
| `created_at` | datetime | No | |
| `expires_at` | datetime | No | Optional expiry (null = no expiry) |

Note: The link password is not stored. The snapshot is re-encrypted with a key derived from the link password using Argon2id. The server cannot decrypt it without the password being supplied.

## Requirements

### Requirement: Create Link Share
The system MUST allow a user to create a link share for a secret they own, or may re-share (see Requirement: Who May Create A Link Share). The system MUST generate a link token and a one-time password for the recipient.

#### Scenario: Create link share
- GIVEN a user owns a secret and has their master password in session
- WHEN they create a link share with a usage limit of N (1-10, default 1)
- THEN the system MUST generate a unique token, encrypt a snapshot of the secret using a key derived from a generated password, and return both the link and the password to the user
- AND the password MUST NOT be stored or recoverable server-side
- @e2e exclude covered by tests/store/linkShare.spec.js::createLinkShare encrypts the snapshot client-side and posts only the blob + salt (never the plaintext) and ::rehydrates the response row into state and records the one-time password + link URL (vitest) and tests/Unit/Service/LinkShareServiceTest.php::testCreateGeneratesTokenAndPersists, ::testCreateRejectsUsageLimitZero, ::testCreateRejectsUsageLimitEleven (PHPUnit)

### Requirement: Who May Create A Link Share
A public link widens the audience beyond what the owner chose, so only the secret's owner, or a recipient whose share permits re-sharing, MUST be able to create a link share for it (keepiq#214). On development a share permits re-sharing when its recipient is an active delegate of the secret (delegation grants share management rights). A use-only recipient MUST NEVER create a link share. A received copy is owned by its recipient, so `LinkShareService::create()` MUST judge a copy by its source secret. A delegate is judged on their own copy whether they name it or the source, and with no copy or two they MUST be refused. Everyone else MUST be refused with `404`, the same answer as a missing secret.

#### Scenario: The owner creates a link share
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- GIVEN user A owns secret S
- WHEN A creates a link share for S
- THEN the link share MUST be created

#### Scenario: A delegate creates a link share from their copy
@e2e exclude Server-side authorization; covered by LinkShareServiceTest::testADelegateMayCreateALinkShareFromTheirCopy (phpunit).
- GIVEN user B holds a copy of A's secret S and an active delegation for S
- WHEN B creates a link share for their copy
- THEN the link share MUST be created

#### Scenario: A plain recipient or a stranger is refused
@e2e exclude API-only refusal; covered by LinkShareServiceTest::testAPlainRecipientIsRefused and ::testAStrangerIsRefused (phpunit).
- GIVEN user C holds a copy of S without a delegation, and user D holds nothing of S
- WHEN C creates a link share for their copy, or D for S
- THEN the request MUST be refused with `404` and no link share MUST be written

### Requirement: Access via Link
The system MUST allow anyone with the link and password to decrypt and retrieve the secret.

#### Scenario: Valid access
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- GIVEN a link share exists and has not reached its usage limit
- WHEN the recipient provides the correct token and password
- THEN the system MUST decrypt and return the secret snapshot
- AND increment the usage count by 1

#### Scenario: Usage limit reached
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- GIVEN the usage count equals the usage limit
- WHEN the token is accessed
- THEN the system MUST return an error and MUST NOT return any secret data
- AND MUST delete the link share

#### Scenario: Wrong password
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- GIVEN a valid token
- WHEN the recipient provides an incorrect password
- THEN decryption fails and the system MUST return an error without exposing any secret data

### Requirement: Auto-deletion
When the usage count reaches the usage limit, the link share and its encrypted snapshot MUST be automatically deleted.

#### Scenario: Link share deleted at usage limit
@e2e exclude Server-side lifecycle contract — auto-deletion at the usage limit is enforced on access; covered by PHPUnit, not browser-observable.
- GIVEN a link share whose usage count has reached its usage limit
- WHEN the next access attempt is processed
- THEN the link share and its encrypted snapshot MUST be deleted

### Requirement: KDF for Snapshot Encryption
The snapshot MUST be encrypted using AES-256 with a key derived from the link password via **Argon2id**. Argon2id is chosen over PBKDF2 for its memory-hardness, which significantly increases the cost of brute-force attacks against a captured snapshot.

#### Scenario: Snapshot encrypted with Argon2id-derived key
@e2e exclude Cryptographic contract — KDF and AES-256 wrapping are server/client-side primitives; covered by PHPUnit and vitest, not browser-observable.
- GIVEN a link share is created for a secret
- WHEN the snapshot is encrypted
- THEN the encryption key MUST be derived from the link password via Argon2id and the snapshot MUST be encrypted with AES-256

### Requirement: Brute-Force Protection
The system MUST rate-limit password attempts by token. After **5 consecutive failed password attempts** on a given token, the link share MUST be permanently deleted (same as reaching the usage limit). This is treated as a hostile access attempt.

#### Scenario: Brute-force attempt
@e2e exclude Server-side counter with no visual surface; covered by LinkShareServiceTest::testRecordFailedAttemptDeletesAtThreshold and ::testGetByTokenThrowsAndDeletesWhenBruteForced (phpunit).
- GIVEN a valid link share token
- WHEN 5 consecutive incorrect passwords are submitted
- THEN the link share MUST be permanently deleted
- AND subsequent requests with the same token MUST return a "not found" error

### Requirement: Snapshot Staleness (by design)
A link share captures a snapshot of the secret at the moment of creation. If the original secret is updated after the link is created, the link MUST continue to serve the snapshot value. This is intentional — the owner must revoke and re-create the link to share an updated value.

#### Scenario: Updated secret does not change the snapshot
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- GIVEN a link share was created from a secret
- WHEN the original secret is subsequently updated
- THEN the link MUST continue to serve the original snapshot value until revoked and re-created

### Requirement: Multiple Concurrent Link Shares
A secret MAY have multiple active link shares simultaneously, and the system MUST treat each link independently. Each link has its own token, password, usage limit, and lifecycle, and the owner MUST be able to revoke any of them independently.

#### Scenario: Concurrent links are independent
- GIVEN a secret has more than one active link share
- WHEN the owner revokes one of the link shares
- THEN that link MUST become unusable
- AND the other link shares MUST remain active with their own tokens, passwords, and usage limits
- @e2e exclude covered by tests/Unit/Service/LinkShareServiceTest.php::testConcurrentLinksAreIndependent (two links on one secret; revoking the first makes its token refuse, the second keeps its token, salt, snapshot and usage limit) (phpunit, run green locally; mutation-checked)

### Requirement: Manual revocation
The secret owner MUST be able to revoke a link share before the usage limit is reached.

#### Scenario: Owner revokes a link before the limit
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- GIVEN an active link share that has not reached its usage limit
- WHEN the owner revokes it
- THEN subsequent requests with that token MUST return a "not found" error

### Requirement: A link share can end on a date

The link share dialog MUST let the owner set an optional end date on a new link share, stored as its `expires_at`, and MUST refuse a date in the past. From the end date on, an access with the token MUST answer the same not found error as a revoked link, without revealing that the link existed, and the link share and its encrypted snapshot MUST be deleted. The server MUST check `expires_at` at access time, so a link is closed on its end date even if no cleanup job has run. The usage limit still applies: the link ends at whichever comes first.

#### Scenario: An owner shares a login until Friday
@e2e exclude Covered by tests/dialogs/SecretShareDialog.untilFriday.spec.js 'sends the limit of 5 and the end date, shows the link and password, and lists the end date' (the POST carries usageLimit 5 and the end of Friday, the link and the one-time password are shown, the password is not in the body, and the list row reads 'Used 0 of 5 Expires <date>') (vitest).

- **GIVEN** an owner in the link share dialog for the secret "Supplier portal"
- **WHEN** the owner creates a password-protected link with a usage limit of 5 and an end date of Friday
- **THEN** the link and its password are shown, and the owner's list of link shares shows the end date

#### Scenario: The link is opened after its end date
@e2e exclude Server-side expiry, the page text is not asserted here; covered by LinkShareServiceTest::testGetByTokenThrowsAndDeletesWhenExpired (phpunit).

- **GIVEN** a link share whose end date has passed and whose usage limit is not reached
- **WHEN** someone opens the link and enters the right password
- **THEN** the page shows that the link is not available and returns no secret data
- **AND** the link share and its snapshot no longer exist

#### Scenario: A past end date is refused

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- **GIVEN** an owner in the link share dialog
- **WHEN** the owner submits an end date in the past
- **THEN** no link share is created and the dialog says the date must be in the future

### Requirement: A staff member shares an item with a client through one dialog (REQ-KSS-001)
The secret page MUST offer "Deel via link met een klant", opening a dialog from `src/dialogs/` (never inline). The dialog MUST take the recipient, an optional environment, which fields go along, the expiry (24 hours, 7 days or 30 days, preselected from app config, 7 days when unset) and a note. The view count MUST be one and not editable. A live preview MUST show the mail and the page without any field value.

#### Scenario: Sharing with a pipelinq contact


@e2e exclude Covered by tests/dialogs/ShareLinkDialog.spec.js 'asks for contact persons after typing and fills the recipient from the pick' (picking Fatima el Idrissi fills her name and e-mail), 'takes the served default expiry and draws a passphrase from the served words' (the configured default expiry), 'sends one view with the choices, and the passphrase is not among what is sent' (one view), and 'reads as the mail: sender, recipient, label, environment and end, never the passphrase' with 'shows what the sent link carries: the chosen field names and the note, never a value' (the preview names her and shows no field value) (vitest).
- **GIVEN** pipelinq is installed and holds the contact "Fatima el Idrissi" with e-mail and phone
- **WHEN** a staff member opens "Deel via link met een klant" on a secret and picks Fatima
- **THEN** the dialog fills her name and e-mail, the expiry shows the configured default and the view count shows one
- **AND** the preview shows the mail and page with Fatima's name and no field value

#### Scenario: The sent dialog shows what the link carries
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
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
- @e2e exclude covered by tests/dialogs/ShareLinkDialog.spec.js::without pipelinq or stackiq asks name and e-mail as text, shows no environment picker and still sends (vitest)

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
@e2e exclude Covered by tests/components/LinkShareStatusPanel.spec.js 'shows sent and opened reached, shown and confirmed not yet' (the sharing tab's status panel for an opened, unrevealed share) (vitest).
- **GIVEN** a link share for Fatima whose page was opened and whose secret was not yet shown
- **WHEN** the staff member opens the "Delen" tab
- **THEN** the share shows verstuurd and geopend reached, getoond and bevestigd not yet

#### Scenario: Another user's item
@e2e exclude Server-side refusal; covered by LinkShareStatusReaderTest::testAUserWhoMayNotShareTheItemGetsNotFound and LinkShareStatusControllerTest::testAnotherUsersItemIsTheSameNotFoundAsAnUnknownOne (phpunit).
- **GIVEN** a user who may not share an item
- **WHEN** that user asks for the item's link shares
- **THEN** the answer is the same not-found as for an unknown item

### Requirement: The sender can remind, resend, revoke and record the read-out (REQ-KSS-004)
Each live share in the "Delen" tab MUST offer herinner (through `HandoverReminders`), opnieuw sturen and intrekken (the existing revoke). The sender MUST be able to record "wachtwoordzin telefonisch doorgegeven", which adds an audit entry. The tab MUST show the share's log through `LinkShareAuditTrail`.

#### Scenario: Revoking a share
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- **GIVEN** a live link share for Fatima
- **WHEN** the staff member chooses intrekken
- **THEN** the share shows ingetrokken and its link answers the generic not-found

#### Scenario: Recording that the passphrase was read out
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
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
@e2e exclude Needs pipelinq installed beside keepiq; covered by tests/dialogs/ShareLinkDialog.spec.js 'hands over through the portal with this item and the chosen client, and invites after sending' (the handover URL carries the item and the chosen client) (vitest).
- **GIVEN** pipelinq keeps the clients and the staff member chose Gemeente Zuiddrecht in the dialog
- **WHEN** they choose "Liever via het portaal"
- **THEN** the portal handover form opens with this item and Gemeente Zuiddrecht filled in

#### Scenario: The portal suggested after sending
@e2e exclude Needs pipelinq installed beside keepiq; covered by tests/dialogs/ShareLinkDialog.spec.js 'hands over through the portal with this item and the chosen client, and invites after sending' (the sent state's invite text, label and client-app URL) (vitest).
- **GIVEN** pipelinq keeps the clients and a link was just sent to Fatima el Idrissi
- **WHEN** the sent dialog shows
- **THEN** it says that with a portal account Fatima sees all access details in one place, without mail or passphrase, and offers "Nodig Fatima uit voor het portaal" in the client app

#### Scenario: No client app
@e2e exclude Needs pipelinq installed beside keepiq; covered by tests/dialogs/ShareLinkDialog.spec.js 'offers no portal when no app keeps the clients' (portalAvailable is false, which gates both the portal choice and the suggestion) (vitest).
- **GIVEN** no app keeps the clients
- **WHEN** a staff member shares a link
- **THEN** the dialog shows neither "Liever via het portaal" nor the suggestion

### Requirement: The recipient gets a mail from Conduction without the secret (REQ-KSR-001)
When a link share is created with a recipient address, keepiq MUST send that address one mail (`IMailer`, `IEMailTemplate`) from the instance's verified sender named "Conduction", with Reply-To the staff member who created it. The mail MUST name the recipient, label, item type, environment and expiry, say the link works once, and carry one button and the plain link. It MUST NOT contain the secret, the passphrase or any field value, and nothing of it is logged in plain text.

#### Scenario: A share mail names the share and not the secret
@e2e exclude a server-side mail with no screen of its own; covered by PHPUnit on the rendered template
- **GIVEN** a staff member creates a link share for "Fatima el Idrissi" at fatima@zuiddrecht.example with label "Beheeraccount Nextcloud"
- **WHEN** the share is saved
- **THEN** one mail goes to fatima@zuiddrecht.example from the verified sender named "Conduction", with Reply-To the staff member
- **AND** it names Fatima, the label, the type, the environment and the expiry, and says the link works once
- **AND** it contains neither the passphrase nor any field value

### Requirement: The share mail tells how to check it and takes its company data from configuration (REQ-KSR-005)
The share mail MUST explain how to check that it comes from Conduction and end with a signature and a footer. The footer's KvK number, address and support phone MUST come from app config; a line whose value is empty MUST be left out.

#### Scenario: The footer comes from configuration
@e2e exclude a server-side mail with no screen of its own; covered by PHPUnit on the rendered template
- **GIVEN** app config holds the KvK number 76741850 and no support phone
- **WHEN** a share mail is rendered
- **THEN** its footer shows the KvK number and has no support phone line

### Requirement: The link page says who sent what before it asks for the passphrase (REQ-KSR-002)
The public endpoint for a live link share token MUST return the sender's display name, the label, the item type, the recipient's name, the environment, the expiry and the note. It MUST NOT return the value or any decrypted field. A token that is unknown, expired, used up or revoked MUST answer the same generic "not found" as today, and the page MUST then show one generic gone page that does not say which of these it was.

#### Scenario: The recipient sees the share before typing
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- **GIVEN** a live link share from Noor de Vries labelled "Beheeraccount Nextcloud" for environment "Zuiddrecht productie"
- **WHEN** the recipient opens the link
- **THEN** the page shows Noor de Vries, the label, the type, the environment, the expiry and the note
- **AND** a "Eén keer tonen" card asks for the passphrase
- **AND** no field value is in the page or in the answer

#### Scenario: A dead link is one generic page
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- **GIVEN** a token that has expired, been used, been revoked or never existed
- **WHEN** the recipient opens the link
- **THEN** the endpoint answers the generic "not found"
- **AND** the page shows the same gone page in each case

### Requirement: A wrong passphrase says how many more times the link can be opened (REQ-KSR-003)
The public answer for a live token MUST include `attemptsLeft`: how many more serves remain before the share is burnt (every serve counts one attempt until a confirmed decrypt; a wrong passphrase is retried in the browser and costs none). After a wrong passphrase the page MUST say how many more times the link can be opened. The five-serve limit and the deletion stay as they are; a burnt token answers the generic "not found".

#### Scenario: A wrong passphrase on the second opening
- **GIVEN** a live link share opened twice without a confirmed decrypt
- **WHEN** the recipient enters a wrong passphrase
- **THEN** the page says the passphrase is wrong and that the link can be opened 3 more times
- **AND** nothing of the secret is shown
- @e2e exclude covered by tests/views/LinkShareAccess.form.spec.js 'after a wrong passphrase with 3 openings left says Invalid password. Please try again. You can open this link %n more times.' (the unlock error carries the plural for attemptsLeft 3, no confirm is sent, the snapshot stays null) (vitest, run green locally)

### Requirement: One reveal, then confirm (REQ-KSR-004)
After the passphrase decrypts the snapshot in the browser, the page MUST show the fields in the shared reveal component, each with a copy button, with a countdown and a "Verberg nu" button that hides the values. A confirm checkbox MUST lead to the existing confirm request, and the page MUST then show the done state. The same component MUST serve the portal handover reveal.

#### Scenario: The recipient reveals, copies and confirms
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- **GIVEN** a live link share and its passphrase
- **WHEN** the recipient enters the passphrase, copies the password, ticks that they saved it and confirms
- **THEN** the confirm request is sent once
- **AND** the page shows the done state and no longer shows the values

### Requirement: A used-up link waits briefly for the confirm (REQ-KSR-006)
When the serve that reaches a link share's usage limit or its attempt cap has been read, the server MUST wipe the encrypted snapshot and the salt at once and MUST keep the share's row for at most 24 hours (or until its own expiry, whichever is sooner), so the recipient's confirm still records the `bevestigd` step of the sender's status chain. A burnt share MUST answer every read, about and serve request with the generic 404, MUST be deleted when its confirm or a failed decrypt arrives, and MUST be deleted on any access after its window. It MUST NOT appear in the sender's list of link shares.

#### Scenario: The recipient confirms a one-use link
@e2e tests/e2e/workflows/link-share-sender-recipient.spec.ts
- **GIVEN** a link share with a usage limit of 1
- **WHEN** the recipient opens it, decrypts the snapshot and confirms that they saved it
- **THEN** the confirm request answers 200 and the `bevestigd` step is recorded
- **AND** the share no longer exists

#### Scenario: A burnt link holds no secret
@e2e exclude the stored row is not visible in a browser; covered by tests/Unit/Service/LinkShareServiceTest.php testServeBurnsAtTheUsageLimitWithoutAConfirm and testGetByTokenRefusesABurntShareWithoutDeletingIt (phpunit); the generic 404 on a used link is also in link-share-sender-recipient.spec.ts
- **GIVEN** a link share whose last use was just served
- **WHEN** anyone requests it again
- **THEN** the answer is the generic 404
- **AND** the stored row carries no snapshot and no salt

## User Stories

- As a user, I want to share a password with an external party via a link so that they can access it without having a Nextcloud account
- As a user, I want to set how many times the link can be used so that the share self-destructs after the recipient has accessed it
- As a user, I want to revoke a link share if I sent it to the wrong person

## Acceptance Criteria

- [ ] A link share generates a unique URL token and a password
- [ ] The password is shown to the user exactly once and not stored server-side
- [ ] The secret snapshot is encrypted such that only the password can decrypt it
- [ ] The usage limit is configurable (minimum 1, maximum 10, default 1); unlimited is not allowed
- [ ] Each access increments the usage count
- [ ] When the usage limit is reached, the share is automatically deleted
- [ ] The owner can revoke a link share at any time
- [ ] An invalid or expired token returns an error with no secret data
- [ ] Snapshot is encrypted using AES-256 with a key derived from the link password via Argon2id
- [ ] Link token has at least 128 bits of entropy, generated via `random_bytes()`
- [ ] After 5 consecutive failed password attempts, the link share is permanently deleted
- [ ] The link snapshot is a point-in-time copy; updates to the original secret do not affect active link shares
- [ ] A secret may have multiple active link shares simultaneously

## Notes

- The password used to encrypt the snapshot must not be stored. The snapshot AES key is derived from the link password using Argon2id — never stored. This is distinct from RSA encryption used for regular secret storage.
- The document specifies this as a password the user "enters" — in practice, the UX should show the generated password prominently once, with a copy button.
- Related ADRs: ADR-003 (encryption architecture)
