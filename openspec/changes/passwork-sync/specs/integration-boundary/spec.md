## ADDED Requirements

### Requirement: An inbound sync through integriq leaves no vault data in integriq

When Keepiq reads another password manager through an integriq connection, it SHALL declare that connection with `withholdBodies: true`, so that integriq keeps no request body, response body or header of any call on it. Keepiq SHALL send no secret material, master password or master key to integriq. Only a hash that proves the key to the other manager may be sent. What comes back SHALL be stored only in Keepiq's own tables, under Keepiq's own encryption and access rules. The first such connection is `passwork` (passwork-sync).

#### Scenario: integriq's call log holds no Passwork item
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a completed Passwork sync over a test vault with an item named `pw-canary-7f3a`
- **WHEN** integriq's call log and execution traces for source `passwork` are read as text
- **THEN** they hold the method, the URL without query and the status of each call
- **AND** they do not contain `pw-canary-7f3a`, a login, a URL from the vault or any body
