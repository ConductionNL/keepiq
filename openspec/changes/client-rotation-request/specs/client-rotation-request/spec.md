## ADDED Requirements

### Requirement: A client administrator requests rotation of a received item (REQ-CRR-001)

The system MUST let a current administrator who is a recipient of an item in `shown` or `confirmed`, whose handover allowed rotation, request its rotation through the portal with a reason (`suspected_misuse`, `person_left`, `lost`, `periodic`, `viewed_too_late`, `other`), an urgency (`today` or `maintenance_window`), a note and the administrators to notify, and MUST set the item to `rotation_requested`. Board: conduction/PtCredentialRotate, commonground/PtCredentialRotate.

#### Scenario: Fatima asks for a new SMTP password because a colleague left (conduction/PtCredentialRotate)
@e2e exclude the form is drawn by the portal (portaliq's Rotate page, tasks.md 2.1), so its browser test belongs there; the request itself (status rotation_requested, the notified administrators told) is covered by tests/Unit/Service/Handover/RotationRequestServiceTest.php::testCreateOpensAnIncidentRequest (phpunit)
- **GIVEN** the SMTP password for `mail.zuiddrecht.nl` was confirmed by Fatima on 3 November and its handover allowed rotation
- **WHEN** she chooses "Iemand is vertrokken", "Vandaag, een korte onderbreking is goed", writes her note, keeps Joris Smit checked and presses "Vraag rotatie aan" on 10 December 09:41
- **THEN** request RV-2026-018 is open, the item reads "Rotatie aangevraagd", and Fatima and Joris are told

#### Scenario: Only administrators can be notified (commonground/PtCredentialRotate)
@e2e exclude the form is drawn by the portal (portaliq's Rotate page, tasks.md 2.1), so its browser test belongs there; a crafted request naming someone who is not a current client administrator is refused with check notify in tests/Unit/Service/Handover/RotationRequestServiceTest.php::testCreateRefusesUnknownNotifyAndLostRace (phpunit)
- **GIVEN** a colleague whose account was switched off on 1 December
- **WHEN** Sanne opens the rotation form
- **THEN** that colleague is not in "Wie krijgt bericht" and a crafted request naming him is refused

#### Scenario: A handover without rotation offers none (conduction/PtCredentials)
@e2e exclude the form is drawn by the portal (portaliq's Rotate page, tasks.md 2.1), so its browser test belongs there; the row offers rotation only where the list says canRequestRotation (lib/Portal/PortalContribution.php rowWhen), and an ineligible item is refused with check eligibility in tests/Unit/Service/Handover/RotationRequestServiceTest.php::testCreateRefusesBadChoicesAndIneligibleItems (phpunit)
- **GIVEN** an item whose handover had rotation switched off
- **WHEN** Fatima opens Toegangsgegevens
- **THEN** that item offers no rotation request

### Requirement: A recipient asks again for an item seen too late or expired (REQ-CRR-001b)

The system MUST let a current administrator who is a recipient request rotation with reason `viewed_too_late` on an item in `shown` or `expired`, whether or not its handover allowed rotation. Board: conduction/PtCredentials ("Vraag opnieuw aan"), conduction/PtCredentialReveal ("Vraag een nieuwe sleutel").

#### Scenario: Fatima asks again for an expired test login (conduction/PtCredentials)
@e2e exclude the form is drawn by the portal (portaliq's Rotate page, tasks.md 2.1), so its browser test belongs there; the reason viewed_too_late is among the options the action declares, pinned to the service in tests/Unit/Portal/PortalContributionTest.php::testRotationFormOffersWhatTheServiceAccepts (phpunit)
- **GIVEN** "Inlog testomgeving" expired unseen after 7 days
- **WHEN** Fatima presses "Vraag opnieuw aan"
- **THEN** the rotation form opens with "Te laat bekeken of verlopen" chosen, and sending it opens a request instead of a ticket

### Requirement: The request never carries a secret (REQ-CRR-002)

The system MUST NOT accept a value for the credential in a rotation request, MUST tell the client in the form not to name a password or key, and MUST store the note only as the client's text. Board: conduction/PtCredentialRotate ("Noem geen wachtwoord of sleutel").

#### Scenario: The form warns before Fatima writes (conduction/PtCredentialRotate)
@e2e exclude the form is drawn by the portal (portaliq's Rotate page, tasks.md 2.1), so its browser test belongs there; keepiq declares the line as the note's `help`, which the portal's field renderer shows as its description, pinned in tests/Unit/Portal/PortalContributionTest.php::testTheRotationNoteWarnsNotToNameASecret (phpunit)
- **GIVEN** Fatima on the rotation form
- **WHEN** she reaches "Toelichting"
- **THEN** the line under it says not to name a password or key

### Requirement: A request gets a deadline from the client's agreement, or none (REQ-CRR-003)

The system MUST take the deadline of a request from the answer to `ClientSupportTermsRequestedEvent` for the client, reason and urgency, MUST show the same deadline to staff and client, and MUST show no deadline, rather than an invented one, when no app answers. Board: conduction/CnKqRotationRequest ("Afspraak", "nog 1 uur en 12 minuten"), conduction/PtCredentials ("Conduction werkt eraan, uiterlijk 13:41").

#### Scenario: SLA Plus gives four office hours (conduction/CnKqRotationRequest)
@e2e tests/e2e/workflows/handover-rotation-request.spec.ts
- **GIVEN** Gemeente Zuiddrecht's agreement answers four office hours for "Iemand is vertrokken" with urgency today
- **WHEN** Noor opens RV-2026-018 at 12:29
- **THEN** she reads that the clock runs since 09:41 with 1 hour and 12 minutes left, and Fatima's list reads "uiterlijk 13:41"

#### Scenario: No agreement answers (commonground/PtCredentials)
@e2e exclude the client's list is drawn by the portal (portaliq's Rotate page, tasks.md 2.1), so its browser test belongs there; the staff page's no-deadline card is driven in tests/e2e/workflows/handover-rotation-request.spec.ts, and a request with no answer to ClientSupportTermsRequestedEvent keeps no deadline in tests/Unit/Service/Handover/RotationRequestServiceTest.php::testSupportTermsSetTheDeadlineAndFailSoft (phpunit)
- **GIVEN** no app answers the support terms
- **WHEN** Sanne looks at her open request
- **THEN** it reads as received without a deadline

### Requirement: Staff approve in three steps or decline with a reason (REQ-CRR-004)

The system MUST let handover staff approve a request in three recorded steps (a new version of the secret in the vault, proven by its changed key; a statement that the value was replaced on the target system and tested; a follow-up handover to the notified administrators from the new version) or decline it with a reason the client reads, and MUST keep the previous version readable in the vault until the third step. Board: conduction/CnKqRotationRequest.

#### Scenario: Noor rotates the SMTP password (conduction/CnKqRotationRequest)
@e2e tests/e2e/workflows/handover-rotation-request.spec.ts
- **GIVEN** RV-2026-018 is open
- **WHEN** Noor creates version 5 with the generator, ticks that the old password no longer works and the test mail arrived, and presses "Verder met stap 3" with her message
- **THEN** a follow-up handover of version 5 goes to Fatima and Joris with her message as the note, and the request reads "handed over"

#### Scenario: Step 1 needs a real change (conduction/CnKqRotationRequest)
@e2e tests/e2e/workflows/handover-rotation-request.spec.ts
- **GIVEN** RV-2026-018 and a secret whose key did not change since 09:41
- **WHEN** Noor marks step 1 done
- **THEN** step 1 stays open and the page says the vault still holds version 4

#### Scenario: Noor declines a request for a secret that is not Conduction's (conduction/CnKqRotationRequest)
@e2e tests/e2e/workflows/handover-rotation-request.spec.ts
- **GIVEN** an open request for a password the client manages itself
- **WHEN** Noor declines with the reason that the password is the client's own
- **THEN** the client's list shows the request as declined with that reason, the item returns to its earlier status, and the request stays in the log

### Requirement: A request closes when the follow-up is confirmed (REQ-CRR-005)

The system MUST close a request when a recipient confirms its follow-up item, MUST then set the original item to `confirmed` with the line that it was replaced on that date, and MUST show the request's progress to the client while it is open. Board: conduction/PtCredentialDone ("Kwijt, gelekt of iemand weg? Vraag rotatie aan"), conduction/PtCredentials ("Client secret Entra ID (vorige)", "Vervangen op 3 november").

#### Scenario: Fatima confirms the new SMTP password (conduction/PtCredentials)
@e2e exclude the form is drawn by the portal (portaliq's Rotate page, tasks.md 2.1), so its browser test belongs there; closing the request and marking the earlier item replaced on confirmation is covered by tests/Unit/Service/Handover/RotationRequestServiceTest.php::testFollowUpConfirmationClosesTheRequest (phpunit)
- **GIVEN** the follow-up item of RV-2026-018 was revealed by Fatima
- **WHEN** she confirms it
- **THEN** RV-2026-018 is closed and the earlier SMTP item reads "vervangen op" today's date

### Requirement: Suspected misuse alerts at once (REQ-CRR-006)

The system MUST treat a request with reason `suspected_misuse` as a risky event, alerting the secret's owner and the handover's creator at once with a Nextcloud notification and marking the request as an incident in its log. Board: conduction/PtCredentialRotate ("Is er nu misbruik?", "Wij melden het als incident").

#### Scenario: Misuse is reported (conduction/PtCredentialRotate)
@e2e exclude spec first: a notification assertion; covered in RotationRequestServiceTest
- **GIVEN** Fatima suspects the API key leaked
- **WHEN** she requests rotation with reason "Vermoeden van misbruik"
- **THEN** Noor and the secret's owner get a notification at once, without any value, and the request's log marks it as an incident
