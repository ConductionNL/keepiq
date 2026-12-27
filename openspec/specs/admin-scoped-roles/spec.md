# admin-scoped-roles Specification

## Purpose
TBD - created by archiving change admin-scoped-roles. Update Purpose after archive.

## Requirements

### Requirement: Keepiq administration is split into delegable areas

The system MUST register five named Keepiq admin settings areas that Nextcloud can delegate separately: General, Policies, Applications and machine access, People and offboarding, and Audit and compliance. Each area MUST implement `IDelegatedSettings` with a translated name so it appears on Nextcloud's "Administration privileges" page. A role MUST be a Nextcloud group delegated one or more areas.

#### Scenario: Administrator builds an auditor role

- **GIVEN** an instance administrator on Nextcloud's "Administration privileges" page
- **WHEN** they delegate the Keepiq "Audit and compliance" area to group `keepiq-auditors`
- **THEN** a member of `keepiq-auditors` MUST see the audit log, compliance and SIEM sections in the Keepiq admin settings
- **AND** that member MUST NOT see the policy, application or offboarding sections
- @e2e exclude covered by tests/views/AdminAreaSettings.spec.js 'shows an auditor the audit log, compliance and SIEM sections and no policy, application or offboarding one' (only the audit area flag served: the page mounts the audit area alone, which renders the audit log, compliance and SIEM sections and none of the policy, application or offboarding sections) (vitest); the delegation itself is Nextcloud's own Administration privileges page

### Requirement: Every Keepiq admin endpoint is guarded by exactly one area

Every Keepiq endpoint that requires administration MUST be guarded by `#[AuthorizedAdminSetting]` naming exactly one area class, or by `AdminAreaAuthorizer::holds()` naming exactly one area class inside a service. Instance administrators MUST pass every guard. A user outside the area MUST be refused before the controller body runs. The admin settings MUST be read and written per area, through `/api/settings/admin/{general,policies,applications,audit}`, and an area write MUST refuse a key of another area. Version and trash retention MUST belong to Policies.

#### Scenario: Auditor cannot change policies
@e2e exclude covered by tests/Unit/Controller/AdminAreaGuardTest.php::testTheMiddlewareAdmitsOnlyTheArea ('auditor cannot PUT policies', phpunit): the admin-area middleware refuses a member delegated only the audit area on AdminAreaSettingsController::updatePolicySettings, before the controller runs, so no setting changes.


- **GIVEN** a member of a group delegated only the "Audit and compliance" area
- **WHEN** they call `PUT /api/settings/admin/policies`
- **THEN** Nextcloud MUST refuse the request and no setting MUST change
- @e2e exclude covered by tests/Unit/Controller/AdminAreaGuardTest.php::testTheMiddlewareAdmitsOnlyTheArea with 'auditor cannot PUT policies' (Nextcloud's AuthorizedAdminSetting middleware refuses AdminAreaSettingsController::updatePolicySettings for a user delegated only AuditAdminSettings, so the controller and the setting are never reached) (phpunit)

#### Scenario: An area write carries only its own keys
@e2e exclude covered by tests/Unit/Service/AdminSettingsAreaTest.php::testAnAreaWriteRefusesAKeyOfAnotherArea (phpunit): an audit-area write carrying audit_retention_days and min_password_length is refused with 'min_password_length belongs to the policies area' and nothing is written, and tests/Unit/Controller/AdminAreaSettingsControllerTest.php::testAnInvalidWriteAnswers400 (that refusal answers 400 with its message).


- **GIVEN** a member of a group delegated only the "Audit and compliance" area
- **WHEN** they call `PUT /api/settings/admin/audit` with `audit_retention_days` and `min_password_length`
- **THEN** the request MUST answer 400 and no setting MUST change
- @e2e exclude covered by tests/Unit/Service/AdminSettingsAreaTest.php::testAnAreaWriteRefusesAKeyOfAnotherArea (audit_retention_days with min_password_length through the audit area is refused and nothing is written) and tests/Unit/Controller/AdminAreaSettingsControllerTest.php::testAnInvalidWriteAnswers400 (the refusal answers 400 with its message) (phpunit)

#### Scenario: Applications holder approves an application

- **GIVEN** a member of a group delegated only the "Applications and machine access" area and a pending application
- **WHEN** they call `POST /api/v1/applications/{id}/approve`
- **THEN** the application MUST be approved with that member recorded as approver
- @e2e exclude covered by tests/Unit/Controller/ApplicationControllerCertificateTest.php::testAnApplicationsAreaHolderApprovesAndIsRecordedAsApprover (phpunit)

#### Scenario: Instance administrator keeps every action
@e2e exclude Server-side guard; covered by AdminAreaAuthorizerTest::testAnInstanceAdminHoldsEveryArea and AdminAreaGuardTest::testTheMiddlewareAdmitsOnlyTheArea (phpunit).

- **GIVEN** an instance administrator with no Keepiq delegation
- **WHEN** they call `POST /api/v1/suites/{id}/force-revoke` after password confirmation
- **THEN** the guard MUST let the request through

### Requirement: In-app admin actions follow the People and offboarding area

The admin handover panel in the secret sidebar and the team offboarding action MUST be available exactly to instance administrators and holders of the "People and offboarding" area. `GET /api/v1/delegations/capabilities` MUST report `canHandover` from the same check the handover endpoint enforces. Membership of the `vault_admin` group MUST NOT count as holding that area or any other area: the alias was removed in #1043, and the admin settings show no notice about that group.

#### Scenario: Helpdesk member sees the handover panel
@e2e exclude Needs a second group delegated in Nextcloud's Administration privileges; covered by DelegationHelpdeskHandoverTest (phpunit: a member delegated only People and offboarding gets canHandover and passes the handover check through the real area authorizer, an audit-only member does not) and tests/components/AdminHandoverPanel.spec.js 'shows the panel to a holder of the handover capability and nothing to anyone else' (vitest).

- **GIVEN** a member of a group delegated only "People and offboarding", holding a share of a secret owned by another user
- **WHEN** they open that secret's sidebar at `/secrets/{id}`
- **THEN** the admin handover panel MUST be shown
- @e2e exclude covered by tests/Unit/Service/PeopleAreaAgreementTest.php::testTheFlagAndBothGuardsAgree with 'people delegate' (a user delegated only PeopleAdminSettings gets canHandover true, and the handover guard admits them) and tests/components/AdminHandoverPanel.spec.js 'shows the panel to a holder of the handover capability and nothing to anyone else' (the sidebar's handover panel renders for canHandover true) (phpunit and vitest)

#### Scenario: A vault_admin member without a delegation is refused
@e2e exclude Covered by tests/Unit/Service/VaultAdminWithoutDelegationTest.php::testHandoverAndOffboardingAreRefusedAndCanHandoverIsFalse (a vault_admin member with no delegated area: canHandover false, the admin handover refused, offboarding refused before any share or transfer work) and tests/Unit/Controller/DelegationHandoverControllerTest.php::testCapabilitiesReportsFalseForANonAdmin (GET /api/v1/delegations/capabilities reports canHandover false) (phpunit).

- **GIVEN** a member of the `vault_admin` group who is not an instance administrator, and no area is delegated to any of their groups
- **WHEN** they ask for the admin handover of a secret they hold a share of, or offboard a team member
- **THEN** both requests MUST be refused, and `GET /api/v1/delegations/capabilities` MUST report `canHandover` as false
