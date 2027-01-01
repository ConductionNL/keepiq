## ADDED Requirements

### Requirement: Staff hand over secrets to a client organisation through the portal (REQ-PHO-001)

The system MUST let handover staff create a handover for one client organisation and one environment, holding one item per secret, with recipients, an expiry of 24 hours, 7 days or 30 days (default 7 days), confirmation required as a choice, rotation allowed as a choice, and a note for the client. Reveals MUST be fixed at one per item and MUST NOT be configurable. Board: conduction/CnKqHandover.

#### Scenario: Noor hands three secrets to Gemeente Zuiddrecht (conduction/CnKqHandover)
@e2e tests/e2e/workflows/handover-form.spec.ts
- **GIVEN** Noor de Vries is handover staff and holds "API-sleutel OpenRegister", "Client secret Entra ID" and "SMTP-wachtwoord mail.zuiddrecht.nl" in the vault "Omgevingen klanten"
- **WHEN** she chooses Gemeente Zuiddrecht, `zuiddrecht.conduction.cloud`, Fatima el Idrissi and Joris Smit, the three secrets, 7 days, confirmation and rotation on, writes a note and presses "Overdragen via het portaal"
- **THEN** one handover with three items is created, each with status `sent` and an expiry 7 days out
- **AND** the form shows "Keer te bekijken: 1" as fixed

#### Scenario: A reveal count above one is refused (conduction/CnKqHandover)
@e2e exclude covered by tests/Unit/Service/Handover/HandoverDraftTest.php::testARevealCountAboveOneIsRefused (phpunit: a draft with revealCount 2 is refused with 422 and check reveal_count while the request is read, before anything is written). An API-level refusal the form never sends, so there is no browser path
- **GIVEN** a create request with a reveal count of 2
- **WHEN** keepiq validates it
- **THEN** it is refused with 422 and nothing is written

### Requirement: The environment's platform admin account is never handed over (REQ-PHO-002)

The system MUST NOT offer the environment's platform administrator account (`admin`) as a handover item and MUST state on the handover form that the client has its own administrator account. A named client administrator made for the client is handed over only as an `environment-login` item (REQ-ELH-001). Board: conduction/CnKqHandover ("Beheerdersaccount van de omgeving: niet nodig"), conduction/PtCredentials and commonground/PtCredentials ("Je beheerdersaccount is van jou").

#### Scenario: The form says the admin account is not needed (conduction/CnKqHandover)
@e2e tests/e2e/workflows/handover-form.spec.ts
- **GIVEN** Gemeente Zuiddrecht created its own administrator on 14 March 2024
- **WHEN** Noor opens the handover form for Zuiddrecht
- **THEN** a line says the administrator account is not needed and the bootstrap password was never shared

#### Scenario: The client reads that the admin account is theirs (commonground/PtCredentials)
@e2e exclude covered by tests/Unit/Portal/PortalContributionProviderTest.php::testThePageSaysTheAdministratorAccountIsTheClients (phpunit): the line leads the contributed page as a richText block, in the portal's language; portaliq renders a contributed richText block like any other, and keepiq is not on portaliq's test instance
- **GIVEN** Sanne de Vries is signed in on mijn.commonground.nu
- **WHEN** she opens Toegangsgegevens
- **THEN** she reads that the administrator account is hers and that the platform never had its password

### Requirement: The payload is sealed in the staff browser and wrapped with ICrypto (REQ-PHO-003)

The staff browser MUST encrypt the chosen fields of the vault item version with AES-256-GCM under a fresh 256-bit key and a 96-bit nonce, with additional data binding the item id and the client organisation id, and the server MUST wrap that key with `OCP\Security\ICrypto` before storing it and MUST NOT store, log or audit the unwrapped key or any plaintext. The server MUST refuse a payload over 16 KiB. Board: conduction/CnKqHandover ("Wat wij wel en niet zien").

#### Scenario: Only ciphertext and a wrapped key are stored (conduction/CnKqHandover)
@e2e exclude covered by tests/Unit/Service/Handover/HandoverStoredMaterialTest.php (the written item row holds ciphertext, nonce and a wrapped key, and no raw key or value), tests/Unit/Service/Handover/HandoverSealerTest.php::testOnlyAWrappedKeyIsStored and tests/Unit/Service/Handover/HandoverRevealLogScanTest.php::testTheSealersExceptionTraceHoldsNoKey (phpunit: the stored item holds a wrapped key that contains neither the key nor its hex, and a failed open's exception trace holds neither the key nor the value). Not asserted: a read of the real database row and the audit entries after a handover, which needs the stack
- **GIVEN** Noor hands over "API-sleutel OpenRegister"
- **WHEN** the item row is read from the database
- **THEN** it holds ciphertext, nonce and a wrapped key, and no column, log line or audit entry holds the key or the value

#### Scenario: A ciphertext moved to another item does not open (conduction/PtCredentialReveal)
@e2e exclude covered by tests/Unit/Service/Handover/HandoverSealerTest.php::testACiphertextMovedToAnotherItemDoesNotOpen and tests/Unit/Service/Handover/HandoverRevealLogScanTest.php::testAFailedOpenWritesOnlyTheIdAndTheCheck (phpunit: a ciphertext stored on another item's row is refused with open_failed and returns nothing, and the failed open is logged with only the item id and the check). A crypto contract with no browser path
- **GIVEN** the ciphertext of one item copied onto another item's row
- **WHEN** the other item is revealed
- **THEN** opening fails on the additional data, nothing is returned and the item is marked as failed in the audit

### Requirement: A recipient reveals an item once, in the portal, without a vault (REQ-PHO-004)

The system MUST return an item's fields exactly once, to the first recipient who reveals it through a verified portal assertion, and MUST in the same database transaction record who revealed it and when, set the status to `shown`, and delete the ciphertext and the wrapped key. Every later reveal of that item MUST answer 404. The answer MUST carry `Cache-Control: no-store` and a hide-after time of 60 seconds. Board: conduction/PtCredentialReveal, commonground/PtCredentialReveal.

#### Scenario: Fatima shows the API key once (conduction/PtCredentialReveal)
@e2e exclude covered by ConductionNL/portaliq tests/e2e/keepiq-handover-reveal-once.spec.ts (Playwright, portaliq#5675): the reveal is drawn by the portal, so its browser test lives there and answers in the shapes keepiq sends; that the item turns `shown` and loses its ciphertext is covered in tests/Unit/Service/Handover/PortalHandoverServiceTest.php::testARevealClaimsTheItemAndTellsTheCreator (phpunit)
- **GIVEN** Fatima el Idrissi, administrator of Gemeente Zuiddrecht, signed in on Mijn Conduction, and the item "API-sleutel OpenRegister" with status `sent`
- **WHEN** she reads Noor's note and presses Tonen at 09:48:12
- **THEN** she sees the key and its base URL in a monospace face with a copy button each and a countdown from 60 seconds
- **AND** the item's status is `shown` by Fatima at 09:48:12 and its ciphertext is gone

#### Scenario: Joris opens it after Fatima (conduction/PtCredentials)
@e2e exclude covered in part by tests/Unit/Portal/PortalContributionProviderTest.php::testEachRowActionIsOfferedOnlyWhereTheListAllowsIt (phpunit: reveal carries `rowWhen` canReveal, so a revealed row offers no reveal) and ::testARevealedItemSaysWhoViewedItAndWhen (phpunit: a shown item reads "Bekeken, nog niet bevestigd" with the revealer's name and time, and every place in those sentences is a field the list answers); that the portal draws the line in the browser waits on the portal's handover page, which adds the e2e test and drops this line
- **GIVEN** Fatima revealed "API-sleutel OpenRegister"
- **WHEN** Joris Smit opens Toegangsgegevens
- **THEN** the item reads "Bekeken, nog niet bevestigd" with Fatima's name and time, and offers no reveal

#### Scenario: Two reveals at the same moment (commonground/PtCredentialReveal)
@e2e exclude covered by tests/Unit/Service/Handover/PortalHandoverServiceTest.php::testTwoRevealsAtOnceGiveOneAnswer (phpunit: the first reveal gets the fields, the second finds the item already claimed and is refused with 404 and check race). A race between two browsers cannot be timed reliably in Playwright
- **GIVEN** Sanne de Vries and Tom Bakker press Tonen on the same item within the same second
- **WHEN** both requests reach keepiq
- **THEN** exactly one gets the fields and the other gets 404

### Requirement: The portal endpoints accept only a verified portal assertion (REQ-PHO-005)

The system MUST serve the portal endpoints only to a request carrying an `X-Portal-Subject` assertion that verifies (HS256 with portaliq's signing secret, issuer `portaliq`, use `assertion`, unexpired, lifetime at most 60 seconds), MUST take a reveal assertion's `jti` only once, and MUST answer every failure with the same 404. Board: conduction/PtCredentialReveal.

#### Scenario: An assertion presented twice reveals nothing the second time (conduction/PtCredentialReveal)
@e2e exclude spec first: a replay; covered in PortalRequestGateTest::testAReplayedAssertion
- **GIVEN** a reveal assertion that was used once
- **WHEN** it is presented again within its 60 seconds
- **THEN** keepiq answers 404

### Requirement: A portal request reaches only items of its own client and recipient (REQ-PHO-005b)

The system MUST answer a portal request only for items of a handover to the client organisation in the `clientOrganisation` claim that name the subject as recipient, and MUST answer any other item with the same 404 as an id that does not exist. Board: conduction/PtCredentials ("Alleen contactpersonen met de rol beheer").

#### Scenario: Another client's item is not found (conduction/PtCredentials)
@e2e exclude spec first: an API-level guess; covered in PortalForeignItemIsNotFoundTest (the refusal equals a missing id's and names nothing) and PortalHandoverControllerTest
- **GIVEN** Fatima acts for Gemeente Zuiddrecht
- **WHEN** a forward asks to reveal an item of Gemeente Westerhaven by its id
- **THEN** the answer is the same 404 as for an id that does not exist, and nothing is logged that names Westerhaven to her

### Requirement: Reveal, confirm and rotation need portal trust substantial (REQ-PHO-005c)

The system MUST refuse a reveal, receipt confirmation or rotation request whose assertion carries trust below `substantial`, and the admin setting `handover_min_trust` MAY raise this floor to `high` but MUST NOT lower it. Board: conduction/PtCredentialReveal.

#### Scenario: A password-only session cannot reveal (conduction/PtCredentialReveal)
@e2e exclude spec first: depends on portaliq's trust mapping; covered in PortalRequestGateTest::testTrustLowCannotReveal (the refusal is the 404 'trust' check) and PortalHandoverControllerTest::testARefusedRevealIsAudited
- **GIVEN** Fatima signed in with a password only, at trust `low`
- **WHEN** she presses Tonen
- **THEN** keepiq answers 404 and the item stays `sent`

### Requirement: The client lists the items of their environment (REQ-PHO-006)

The system MUST answer the portal list with, per item of the subject's client and environment where the subject is a recipient: the item id, the client-facing label, the type, the status, who sent it and when, the expiry, the recipients' names, and who revealed and confirmed it and when. Board: conduction/PtCredentials, commonground/PtCredentials, conduction/PtEnvironment and commonground/PtEnvironment (tab Toegangsgegevens with a count).

#### Scenario: Fatima sees what waits (conduction/PtCredentials)
@e2e exclude covered by ConductionNL/portaliq tests/conduction-access-details.spec.mjs "Mijn Conduction counts what waits, rotates and expired above the access details, nl and en" (node --test, portaliq#5232): the counts line is drawn by the portal, so its test lives there; the per-item line is covered by tests/Unit/Portal/PortalContributionProviderTest.php::testAWaitingItemSaysItsTypeSenderAndExpiry (phpunit), and the label and status by the rows display keepiq contributes
- **GIVEN** two items `sent` on 12 December 09:12 by Noor, one with an open rotation request and one expired
- **WHEN** Fatima opens Toegangsgegevens for `zuiddrecht.conduction.cloud`
- **THEN** she reads "Staat klaar: 2 · Rotatie loopt: 1 · Verlopen: 1" and each item with its label, type, sender, status and expiry

#### Scenario: The environment tab counts what waits (commonground/PtEnvironment)
@e2e exclude covered by ConductionNL/portaliq tests/page-heads.spec.mjs "Mijn Commonground counts the open handovers on the Toegangsgegevens tab of every environment head" (node --test, portaliq#5774): two sent items and an expired one put 2 on the Toegangsgegevens tab; and by ConductionNL/portaliq tests/commonground-environment-handover-note.spec.mjs (node --test, portaliq#6247): the side column card says keys and passwords only come here, in Dutch and English, and links to the access details. Both are drawn by the portal, so their tests live there
- **GIVEN** two items `sent` for `noorderwaard.commonground.nu`
- **WHEN** Sanne opens the environment page
- **THEN** the tab reads "Toegangsgegevens 2" and the side column card says keys and passwords only come here

### Requirement: The client list never carries a value or vault structure (REQ-PHO-006b)

The system MUST NOT answer in the portal list a value, a field value, the vault name, a folder, the secret id or the version of an item. Board: conduction/PtCredentials, commonground/PtCredentials.

#### Scenario: The list holds labels, not values (commonground/PtCredentials)
@e2e exclude spec first: an answer-shape assertion; covered in PortalHandoverListLabelsOnlyTest (the portal row) and PortalHandoverControllerTest
- **GIVEN** an API key handed over from the vault "Omgevingen klanten", version 3
- **WHEN** Sanne's list is answered
- **THEN** the row holds the label "API-sleutel OpenRegister" and its status, and no key, vault name, secret id or version

### Requirement: Staff revoke before the reveal, and only then (REQ-PHO-007)

The system MUST let handover staff revoke an item while its status is `sent`, MUST then delete its ciphertext and wrapped key in the same statement that sets the status to `revoked`, and MUST refuse a revoke of an item in any other status with a message that only rotation helps now. Board: conduction/CnKqHandovers ("Intrekken kan tot het moment van tonen").

#### Scenario: Noor revokes an item sent to the wrong environment (conduction/CnKqHandovers)
@e2e tests/e2e/workflows/handover-staff-list.spec.ts
- **GIVEN** "API-sleutel OpenCatalogi" sent to Gemeente De Delta, not yet shown
- **WHEN** Noor revokes it with the reason "verkeerde omgeving"
- **THEN** its status is `revoked`, the reason shows in the list, and a reveal by the client answers 404

#### Scenario: A shown item cannot be revoked (conduction/CnKqHandovers)
@e2e tests/e2e/workflows/handover-staff-list.spec.ts
- **GIVEN** an item shown by Ruben Vermeulen yesterday at 17:05
- **WHEN** staff look at its actions
- **THEN** no revoke is offered and the list says that only rotation helps now

### Requirement: An item expires unseen and leaves nothing behind (REQ-PHO-008)

The system MUST treat an item whose `expires_at` has passed while `sent` as expired at access time, MUST set it to `expired` and delete its ciphertext and wrapped key at the first access or by an hourly background job, whichever comes first, and MUST answer a reveal of it with 404. Board: conduction/CnKqHandovers ("Verlopen"), conduction/PtCredentials ("Verlopen", "niet bekeken binnen 7 dagen").

#### Scenario: The test login for Waterschap Rijnmonden expires (conduction/CnKqHandovers)
@e2e exclude spec first: needs time to pass; covered in HandoverUnseenExpiryResendTest (the job expires it, the list offers a resend) and ExpireHandoversJobTest
- **GIVEN** "Inlog testaccount portaal" sent on 4 December with 7 days, never shown
- **WHEN** the job runs on 11 December
- **THEN** the item is `expired`, its ciphertext is gone, and the staff list offers Opnieuw

### Requirement: Staff resend from the vault and remind (REQ-PHO-009)

The system MUST let handover staff resend an item as a new handover sealed again from the vault, pointing at the item it replaces, while the old item keeps its status and log, and MUST let staff send a reminder for an item that is `sent` or `shown` at most once per 24 hours. Board: conduction/CnKqHandovers ("Herinner", "Opnieuw", "Opnieuw sturen maakt een nieuwe overdracht uit de kluis").

#### Scenario: Noor resends an expired test login (conduction/CnKqHandovers)
@e2e tests/e2e/workflows/handover-staff-list.spec.ts
- **GIVEN** an expired item for Waterschap Rijnmonden
- **WHEN** Noor presses Opnieuw, which opens the handover form filled from that item
- **THEN** a new handover is created from the vault and the old item stays `expired` in the log

#### Scenario: A second reminder on the same day is refused (conduction/CnKqHandovers)
@e2e tests/e2e/workflows/handover-staff-list.spec.ts
- **GIVEN** Sam sent a reminder for "API-sleutel koppeling GEO" this morning
- **WHEN** Sam presses Herinner again
- **THEN** the list says when the next reminder is possible and no notice is sent

### Requirement: Notices say that something waits, never what (REQ-PHO-010)

The system MUST notify recipients of a new handover, a reminder and rotation progress by dispatching `PortalHandoverNoticeEvent` carrying only the kind, the client organisation id, the environment label, the recipients' subject refs, the count of waiting items and the portal path, and MUST NOT put a value, a field label or an item label in it. Board: conduction/CnKqHandover ("De e-mail zegt alleen dat er iets klaarstaat"), conduction/PtCredentials ("nooit via mail").

#### Scenario: Fatima gets a mail without the key (conduction/CnKqHandover)
@e2e exclude covered by tests/Unit/Service/Handover/HandoverNoticesTest.php::testTheWaitingNoticeSaysThatSomethingWaitsNeverWhat and tests/Unit/Service/Handover/HandoverServiceTest.php::testCreateWritesAuditsAndNotifies (phpunit: creating a handover dispatches one waiting notice; it names Fatima's and Joris's portal refs, the environment and the count 3, and its only getters are kind, client, environment label, recipients, count and portal path, so no label or value can travel on it). The mail itself is portaliq's
- **GIVEN** Noor hands three items to Fatima and Joris
- **WHEN** the notice event is dispatched
- **THEN** it names Fatima and Joris, the environment and the count 3, and holds no label and no value

### Requirement: The note never carries a secret (REQ-PHO-011)

The system MUST show the staff note to the client before the reveal as plain text, MUST tell staff on the form never to put a secret or part of one in it, and the staff browser MUST refuse to hand over while the note contains a value of the items being handed over (the server cannot check this, it never sees the values). Board: conduction/CnKqHandover ("Zet er nooit een geheim of een deel ervan in"), conduction/PtCredentialReveal ("Notitie van Noor de Vries").

#### Scenario: Noor pastes the SMTP password into the note (conduction/CnKqHandover)
@e2e tests/e2e/workflows/handover-form.spec.ts
- **GIVEN** the SMTP password is one of the items
- **WHEN** Noor's note contains that password
- **THEN** the form refuses to hand over until the note no longer contains it

### Requirement: V1 hands over only API keys, client secrets, passwords and logins (REQ-PHO-012)

The system MUST accept a handover item only of type `api_key`, `client_secret`, `password` or `login`, MUST refuse a private key, a recovery code or an environment's administrator account, and the handover form MUST offer no other type. Board: conduction/CnKqHandover ("Soort"), conduction/CnKqHandovers (API-sleutel, Client secret, Wachtwoord, Inlog).

#### Scenario: A private key is refused (conduction/CnKqHandover)
@e2e exclude covered by tests/Unit/Service/Handover/HandoverDraftTest.php::testAPrivateKeyIsRefused (phpunit: an item of type private_key, and one of type recovery_code, is refused with 422 and check type while the request is read, before anything is written). An API-level refusal the form never sends, so there is no browser path
- **GIVEN** a create request with an item of type private key
- **WHEN** keepiq validates it
- **THEN** it is refused with 422 and nothing is written

#### Scenario: The form offers the four types (conduction/CnKqHandover)
@e2e tests/e2e/workflows/handover-form.spec.ts
- **GIVEN** Noor adds a secret to a handover
- **WHEN** she opens "Voeg een geheim toe"
- **THEN** she can pick only secrets whose type is API-sleutel, Client secret, Wachtwoord or Inlog
