## ADDED Requirements

### Requirement: Handover events are captured

The system MUST record an audit entry for every handover event: `handover.created` (actor staff, with client organisation, environment, recipients' names and item labels), `handover_item.revealed` (actor the portal subject, with name), `handover_item.reveal_failed` (actor the portal subject or anonymous, with the failed check, never the assertion), `handover_item.revoked` (with reason), `handover_item.expired` (actor system), `handover_item.reminded` and `handover_item.resent` (actor staff, with the new item). An entry MUST NOT hold a value, a field value, the content key or the wrapped key. The portal subject MUST be recorded with a new actor type `portal_subject` and its subject reference. Board: conduction/CnKqHandover ("Vastgelegd in het logboek").

#### Scenario: A reveal is in the audit with the client's name (conduction/CnKqHandover)
@e2e exclude spec first: an audit row assertion; covered in AuditServiceTest
- **GIVEN** Fatima reveals "API-sleutel OpenRegister"
- **WHEN** the audit trail of that secret is read by Noor
- **THEN** it holds `handover_item.revealed` with actor type `portal_subject`, Fatima's name and the time, and no value

#### Scenario: A refused reveal is logged without the token (conduction/PtCredentialReveal)
@e2e exclude spec first: an audit row assertion; covered in AuditServiceTest
- **GIVEN** a reveal refused because the subject is no longer an administrator
- **WHEN** the audit entry is read
- **THEN** it names the failed check and holds no assertion and no item value
