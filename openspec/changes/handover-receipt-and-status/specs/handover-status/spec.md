## ADDED Requirements

### Requirement: A handover item moves only along the allowed transitions (REQ-HST-001)

The system MUST keep each handover item in exactly one of `sent`, `shown`, `confirmed`, `expired`, `rotation_requested` and `revoked`, MUST allow only the transitions of design D1, and MUST refuse any other transition without changing the item. Board: conduction/CnKqHandovers (status hexes), conduction/PtCredentials and commonground/PtCredentials (status words).

#### Scenario: Each status reads in the client's words (conduction/PtCredentials)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** items in `sent`, `shown`, `confirmed`, `rotation_requested` and `expired` for `zuiddrecht.conduction.cloud`
- **WHEN** Fatima opens Toegangsgegevens
- **THEN** they read "Klaar om te bekijken", "Bekeken, nog niet bevestigd", "Opgeslagen en bevestigd", "Rotatie aangevraagd" and "Verlopen"

#### Scenario: An expired item cannot be confirmed (conduction/CnKqHandovers)
@e2e exclude spec first: an API-level refusal; covered in HandoverStatusTest
- **GIVEN** an item in `expired`
- **WHEN** a confirm reaches keepiq
- **THEN** it is refused and the item stays `expired`

### Requirement: The contact who revealed an item confirms its receipt (REQ-HST-002)

The system MUST let the recipient who revealed an item in `shown` confirm its receipt with the statement checkbox ticked, MUST record who and when, MUST set the item to `confirmed`, and MUST refuse a confirm by any other subject with the answer for an unknown item. Board: conduction/PtCredentialReveal (step 3 "Bevestig dat je het hebt opgeslagen"), conduction/PtCredentialDone, commonground/PtCredentialDone.

#### Scenario: Fatima confirms the API key (conduction/PtCredentialDone)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** Fatima revealed "API-sleutel OpenRegister" at 09:48
- **WHEN** she ticks "Ik heb de sleutel opgeslagen in een wachtwoordkluis van Gemeente Zuiddrecht" and presses "Ik heb het opgeslagen" at 09:49
- **THEN** she sees "Opgeslagen en bevestigd, door jou, Fatima el Idrissi, vandaag om 09:49" and that Conduction sees these two lines and nothing more

#### Scenario: Joris cannot confirm what Fatima revealed (commonground/PtCredentialDone)
@e2e exclude spec first: an API-level refusal; covered in PortalHandoverControllerTest
- **GIVEN** Sanne revealed an item and Tom is also a recipient
- **WHEN** a confirm for that item arrives for Tom
- **THEN** keepiq answers 404 and the item stays `shown`

#### Scenario: Without the checkbox nothing is confirmed (conduction/PtCredentialReveal)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** Fatima revealed an item
- **WHEN** she presses "Ik heb het opgeslagen" without ticking the statement
- **THEN** the page asks her to tick it and nothing is sent

### Requirement: Staff are told when an item is shown and when it is confirmed (REQ-HST-003)

The system MUST send the handover's creator a Nextcloud notification at once when an item is shown and when it is confirmed, naming the client, the contact, the item label and the time, and MUST NOT put a value in it. Board: conduction/PtCredentialDone ("Noor de Vries krijgt nu bericht"), conduction/CnKqHandovers.

#### Scenario: Noor learns the key was confirmed (conduction/PtCredentialDone)
@e2e exclude spec first: a notification assertion; covered in HandoverServiceTest
- **GIVEN** Noor handed over "API-sleutel OpenRegister"
- **WHEN** Fatima confirms it
- **THEN** Noor gets a notification that Fatima el Idrissi of Gemeente Zuiddrecht confirmed "API-sleutel OpenRegister" at 09:49

### Requirement: Unconfirmed and unseen items are reminded once (REQ-HST-004)

The system MUST remind the recipients once when an item is `sent` and two days remain before its expiry, and MUST remind the creator once when an item with confirmation required has been `shown` for 48 hours (the default for every client) without confirmation. Board: conduction/CnKqHandover ("De klant krijgt op dag 5 een herinnering", "Zonder bevestiging na 48 uur krijg jij een herinnering").

#### Scenario: Day 5 of 7 (conduction/CnKqHandover)
@e2e exclude spec first: needs time to pass; covered in HandoverReminderJobTest
- **GIVEN** an item sent with 7 days on 12 December 09:12
- **WHEN** the reminder job runs on 17 December after 09:12
- **THEN** one `reminder` notice is dispatched for the recipients and none on later runs

#### Scenario: Shown but not confirmed after 48 hours (conduction/CnKqHandovers)
@e2e exclude spec first: needs time to pass; covered in HandoverReminderJobTest
- **GIVEN** "API-sleutel koppeling GEO" shown yesterday at 17:05 by Ruben Vermeulen
- **WHEN** 48 hours have passed without confirmation
- **THEN** Sam gets one notification and the list reads "herinnering" for that item

### Requirement: Staff and client read the same item log (REQ-HST-005)

The system MUST answer the item log to a verified recipient through the portal and to staff in keepiq with the same lines in the same words. Board: conduction/PtCredentials ("Dit logboek is hetzelfde als wat Conduction ziet"), conduction/PtCredentialDone ("Hetzelfde logboek staat bij Conduction"), conduction/CnKqRotationRequest ("Tijdlijn van dit geheim").

#### Scenario: Noor reads what Fatima reads (conduction/CnKqRotationRequest)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** the SMTP password was handed over, shown and confirmed on 3 November
- **WHEN** Noor opens the timeline of RV-2026-018 and Fatima opens the log of the same item
- **THEN** both read the same lines with the same times

### Requirement: The item log is built from the audit, without values or vault structure (REQ-HST-005b)

The system MUST build the item log from the audit entries of the item and its handover plus one line for the vault version it was sealed from, and MUST NOT include a value, the vault name or a folder. Board: conduction/PtCredentialDone and commonground/PtCredentialDone ("Logboek van deze sleutel").

#### Scenario: Fatima reads four lines (conduction/PtCredentialDone)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** the key was created in the vault at 09:05, handed over at 09:12, shown at 09:48 and confirmed at 09:49
- **WHEN** Fatima opens the log of "API-sleutel OpenRegister"
- **THEN** she reads "Ontvangst bevestigd door Fatima el Idrissi", "Getoond door Fatima el Idrissi, één keer", "Klaargezet door Noor de Vries voor Fatima el Idrissi en Joris Smit" and "Sleutel aangemaakt in de kluis van Conduction", with their times

#### Scenario: The commonground log names no company (commonground/PtCredentials)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** a handover on mijn.commonground.nu
- **WHEN** Sanne opens the log
- **THEN** the sender reads as "het platformteam" and no operator or hosting partner is named

### Requirement: Staff see every handover item with the action its status allows (REQ-HST-006)

The system MUST give handover staff a list of the handover items they may see, with label, type, environment, client, recipients, sent time and sender, status with its detail and due line, and one action per status: Intrekken for `sent`, Herinner for `shown`, Opnieuw for `expired`, Behandel for `rotation_requested`, Details otherwise. Board: conduction/CnKqHandovers.

#### Scenario: Each status offers its action (conduction/CnKqHandovers)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** items in `sent`, `shown`, `expired`, `rotation_requested` and `confirmed`
- **WHEN** Noor opens Overdrachten aan klanten
- **THEN** they offer Intrekken, Herinner, Opnieuw, Behandel and Details

### Requirement: Staff narrow the list by tab, search and filters (REQ-HST-006b)

The system MUST offer tabs counting Alle, Niet bevestigd, Rotatie aangevraagd, Verlopen and Afgerond, a search, filters on client and type, and paging on the staff list. Board: conduction/CnKqHandovers.

#### Scenario: Noor filters on Gemeente Zuiddrecht (conduction/CnKqHandovers)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** 14 handover items for 6 clients
- **WHEN** Noor picks "Klant: Gemeente Zuiddrecht"
- **THEN** she sees the three Zuiddrecht items, the SMTP password with "Behandel" and the two waiting items with "Intrekken"

### Requirement: Staff see what waits on them today (REQ-HST-006c)

The system MUST show beside the staff list the open rotation requests and the expired items that wait on staff, each with a link to handle it. Board: conduction/CnKqHandovers ("Wacht op jou").

#### Scenario: What waits on staff today (conduction/CnKqHandovers)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** one open rotation request from Gemeente Zuiddrecht and one expired item for Waterschap Rijnmonden
- **WHEN** Noor opens the list
- **THEN** the side column "Wacht op jou" names both with a link to handle each

### Requirement: Key figures cover the last 90 days (REQ-HST-007)

The system MUST show per staff member's visible handover items over the last 90 days the count per status, the number of clients and the median time from `sent` to `confirmed`, counting only confirmed items in the median, and MUST let staff export the handover log as CSV without any value. Board: conduction/CnKqHandovers ("Mediaan van verstuurd tot bevestigd", "Exporteer het logboek").

#### Scenario: The median time to confirm (conduction/CnKqHandovers)
@e2e exclude spec first: a computation; covered in HandoverFiguresTest
- **GIVEN** three confirmed items that took 1 hour, 3 hours 20 minutes and 26 hours, and one unconfirmed item
- **WHEN** the figures are computed
- **THEN** the median reads 3 uur en 20 minuten
