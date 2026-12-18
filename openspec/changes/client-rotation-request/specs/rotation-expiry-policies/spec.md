## ADDED Requirements

### Requirement: A client rotation request raises a rotation flag

The system MUST raise an open rotation flag with reason `client_requested` on the secret behind a handover item when a client rotation request is created for it, MUST resolve that flag by the proven mark-rotated rule (the secret's `key` ciphertext changed after the flag), and MUST NOT persist the client's reason as a breach verdict on the secret. Board: conduction/CnKqRotationRequest ("1. Nieuw wachtwoord in de kluis").

#### Scenario: The vault shows the client's request (conduction/CnKqRotationRequest)
@e2e exclude spec first: a flag row assertion; covered in RotationPolicyServiceTest
- **GIVEN** Fatima requests rotation of the SMTP password
- **WHEN** Noor opens the secret in the vault "Omgevingen klanten"
- **THEN** it carries an open rotation flag with reason `client_requested`
- **AND** the flag resolves only once version 5 is written
