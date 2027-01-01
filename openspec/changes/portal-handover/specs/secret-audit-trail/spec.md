## ADDED Requirements

### Requirement: Handover events are captured

The system MUST record an audit entry for `handover.created`, `handover_item.revealed`, `handover_item.reveal_failed` (with the failed check), `handover_item.revoked` (with reason), `handover_item.expired`, `handover_item.reminded` and `handover_item.resent`, with client organisation, environment, recipients' names and item labels where they apply. Board: conduction/CnKqHandover ("Vastgelegd in het logboek").

#### Scenario: Noor's handover is in the audit (conduction/CnKqHandover)
@e2e exclude spec first: an audit row assertion; covered in HandoverAuditTest
- **GIVEN** Noor hands three items to Gemeente Zuiddrecht
- **WHEN** the audit trail is read
- **THEN** it holds one `handover.created` entry naming the client, the environment, Fatima and Joris, and the three labels

#### Scenario: A refused reveal is logged without the token (conduction/PtCredentialReveal)
@e2e exclude spec first: an audit row assertion; covered in HandoverAuditTest
- **GIVEN** a reveal refused because the subject is no longer an administrator
- **WHEN** the audit entry is read
- **THEN** it names the failed check and holds no assertion and no item value

### Requirement: Handover audit entries name the portal subject and hold no secret material

The system MUST record a portal subject as actor type `portal_subject` with its subject reference and name, and a handover audit entry MUST NOT hold a value, a field value, the content key, the wrapped key or the assertion. Board: conduction/CnKqHandover.

#### Scenario: A reveal is in the audit with the client's name (conduction/CnKqHandover)
@e2e exclude spec first: an audit row assertion; covered in HandoverAuditTest
- **GIVEN** Fatima reveals "API-sleutel OpenRegister"
- **WHEN** the audit trail of that secret is read by Noor
- **THEN** it holds `handover_item.revealed` with actor type `portal_subject`, Fatima's name and the time, and no value

