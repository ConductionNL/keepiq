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

### Requirement: A wrong passphrase says how many attempts are left (REQ-KSR-003)
After a wrong passphrase on a live token, the answer MUST include how many attempts are left before the share is burnt. The existing limit of five consecutive failures, and the deletion that follows, MUST stay as they are. A burnt token MUST answer the generic "not found".

#### Scenario: Two wrong passphrases
- **GIVEN** a live link share with no failed attempts
- **WHEN** the recipient enters a wrong passphrase twice
- **THEN** the page says the passphrase is wrong and that 3 attempts are left
- **AND** nothing of the secret is shown

### Requirement: One reveal, then confirm (REQ-KSR-004)
After the passphrase decrypts the snapshot in the browser, the page MUST show the fields in the shared reveal component, each with a copy button, with a countdown and a "Verberg nu" button that hides the values. A confirm checkbox MUST lead to the existing confirm request, and the page MUST then show the done state. The same component MUST serve the portal handover reveal.

#### Scenario: The recipient reveals, copies and confirms
- **GIVEN** a live link share and its passphrase
- **WHEN** the recipient enters the passphrase, copies the password, ticks that they saved it and confirms
- **THEN** the confirm request is sent once
- **AND** the page shows the done state and no longer shows the values
