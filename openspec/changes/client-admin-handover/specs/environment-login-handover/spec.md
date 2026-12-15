## ADDED Requirements

### Requirement: The platform admin stays with Conduction, the named client admin goes to the client (REQ-ELH-001)

The system MUST NOT accept the environment's platform `admin` account as a handover item of any type. It MUST accept the named client administrator that the provisioning automation made for the client contact, only as an item of type `environment-login`, and MUST refuse such an item whose username is `admin`.

#### Scenario: The platform admin is refused (conduction/CnKqHandover)
@e2e exclude spec first: an API-level refusal the form never sends; covered in HandoverServiceTest
- **GIVEN** a handover request for `zuiddrecht.conduction.cloud` with an `environment-login` item whose username is `admin`
- **WHEN** keepiq validates it
- **THEN** it is refused with 422 and nothing is written

#### Scenario: The named client admin is accepted (conduction/CnKqHandover)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** the platform made `fatima.elidrissi` as administrator of `zuiddrecht.conduction.cloud` and its login is filled in the client folder
- **WHEN** Noor adds it to a handover for Fatima
- **THEN** the item is created as `environment-login` with status `sent`

### Requirement: An environment login has stricter handover rules (REQ-ELH-002)

The system MUST give an `environment-login` item the fields username, password and url, an expiry of 24 hours or 7 days only, confirmation always on, and MUST show at reveal that the password is changed at first sign-in. It MUST refuse a longer expiry or confirmation off.

#### Scenario: Fatima reads the change-password advice (conduction/PtCredentials)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** an `environment-login` item for Fatima in status `sent`
- **WHEN** she reveals it
- **THEN** she sees the url, username and password once
- **AND** a line asks her to change the password at her first sign-in

#### Scenario: A 30-day expiry is refused (conduction/CnKqHandover)
@e2e exclude spec first: an API-level refusal the form never offers; covered in HandoverServiceTest
- **GIVEN** an `environment-login` item with an expiry of 30 days
- **WHEN** keepiq validates the handover
- **THEN** it is refused with 422 and nothing is written

### Requirement: The login arrives by a filled secret request, never in plaintext (REQ-ELH-003)

The system MUST receive an environment login only by the write-once fill of a secret request made for that environment, with the fields encrypted under the requester's certificate before they leave the platform. It MUST NOT accept the login through any endpoint that takes plaintext.

#### Scenario: The platform fills the request (no board)
@e2e exclude machine-to-machine flow with no UI; covered in SecretRequestServiceTest
- **GIVEN** a pending secret request for `zuiddrecht.conduction.cloud` with fields username, password and url
- **WHEN** the platform posts the encrypted fill once
- **THEN** the secret holds the three fields and the request is filled
- **AND** a second fill is refused

### Requirement: Deposits land in the client's customer-service folder (REQ-ELH-004)

The system MUST place the secret of a filled environment-login request in the customer-service team folder of the request's client and MUST NOT place it in the platform break-glass folder or in a personal vault.

#### Scenario: Noor finds the login in the Zuiddrecht folder (conduction/CnKqHandover)
@e2e exclude spec first: no build yet, the build change adds the e2e test and drops this line
- **GIVEN** the request for `zuiddrecht.conduction.cloud` was filled
- **WHEN** Noor of customer service opens "Klanten / Gemeente Zuiddrecht"
- **THEN** she sees the login for `zuiddrecht.conduction.cloud`
- **AND** staff outside customer service do not see it
