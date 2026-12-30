## ADDED Requirements

### Requirement: A reveal answer carries the sender's note and the trail

A reveal answer SHALL carry `note` with `author` (the creator's display name) and `text` (the handover's
note, trimmed) when the handover has a note, and SHALL leave `note` out otherwise. It SHALL carry `trail`,
the handover's environment label followed by the item's label, leaving out an empty label, and SHALL leave
`trail` out when both are empty. Neither holds a revealed value.

#### Scenario: A handover with a note and an environment
- **GIVEN** a handover from Noor de Vries in environment "Productie" with the note "Alleen lezen op het register Zaken." and an item "API-sleutel OpenRegister"
- **WHEN** the client reveals the item
- **THEN** the answer's note is from "Noor de Vries" with that text, and its trail is "Productie", "API-sleutel OpenRegister"
- @e2e exclude covered by tests/Unit/Service/Handover/PortalHandoverServiceTest.php testARevealCarriesTheSendersNoteAndTheTrail; the portal render is covered in portaliq

#### Scenario: A handover without a note or environment
- **GIVEN** a handover with a blank note and no environment label
- **WHEN** the client reveals an item
- **THEN** the answer has no note, and its trail holds only the item's label
- @e2e exclude covered by tests/Unit/Service/Handover/PortalHandoverServiceTest.php testARevealWithoutANoteOrEnvironmentLeavesThemOut
