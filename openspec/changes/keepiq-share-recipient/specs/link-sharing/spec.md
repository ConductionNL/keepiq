## ADDED Requirements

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
- **GIVEN** a live link share from Noor de Vries labelled "Beheeraccount Nextcloud" for environment "Zuiddrecht productie"
- **WHEN** the recipient opens the link
- **THEN** the page shows Noor de Vries, the label, the type, the environment, the expiry and the note
- **AND** a "Eén keer tonen" card asks for the passphrase
- **AND** no field value is in the page or in the answer

#### Scenario: A dead link is one generic page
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
- **GIVEN** a live link share and its passphrase
- **WHEN** the recipient enters the passphrase, copies the password, ticks that they saved it and confirms
- **THEN** the confirm request is sent once
- **AND** the page shows the done state and no longer shows the values

### Requirement: A used-up link waits briefly for the confirm (REQ-KSR-006)
When the serve that reaches a link share's usage limit or its attempt cap has been read, the server MUST wipe the encrypted snapshot and the salt at once and MUST keep the share's row for at most 24 hours (or until its own expiry, whichever is sooner), so the recipient's confirm still records the `bevestigd` step of the sender's status chain. A burnt share MUST answer every read, about and serve request with the generic 404, MUST be deleted when its confirm or a failed decrypt arrives, and MUST be deleted on any access after its window. It MUST NOT appear in the sender's list of link shares.

#### Scenario: The recipient confirms a one-use link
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
