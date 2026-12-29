# admin-member-overview Specification

## Purpose
TBD - created by archiving change admin-member-overview-and-offboarding. Update Purpose after archive.

## Requirements

### Requirement: Administrator lists vault status per user

The system MUST let an administrator list every Nextcloud user with their vault status through `GET /api/v1/admin/members`. Each row MUST carry the user id, display name, whether the account is enabled, the vault status (`none`, `active`, `revoked` or `compromised`), the active suite id when there is one, the secret count, the direct team folder membership count and whether an emergency contact is set. The endpoint MUST be guarded by `#[AuthorizedAdminSetting(AdminSettings::class)]` and MUST support paging, a status filter and a search on user id or display name.

#### Scenario: Administrator sees who has not set up a vault
@e2e tests/e2e/workflows/member-overview-offboarding.spec.ts; unit: MemberOverviewServiceTest::testStatusFilterAndSearch (phpunit): `status=none` lists only bob, with no active suite id.

- **GIVEN** user `alice` has an active encryption suite and user `bob` has never unlocked keepiq
- **WHEN** an administrator calls `GET /api/v1/admin/members?status=none`
- **THEN** the response MUST list `bob` with `vaultStatus` `none` and no `activeSuiteId`
- **AND** the response MUST NOT list `alice`

#### Scenario: Administrator reads the active suite id
@e2e exclude Server-side listing contract; covered by MemberOverviewServiceTest::testOnePageResolvesStatusesWithOneSuiteQuery (phpunit).

- **GIVEN** user `alice` has an active encryption suite
- **WHEN** an administrator calls `GET /api/v1/admin/members?search=alice`
- **THEN** the row for `alice` MUST carry `vaultStatus` `active` and her active suite id

#### Scenario: A non-administrator is refused
@e2e exclude Refusal is the framework guard declared on the route; covered by MemberOverviewControllerTest::testRegularUserIsRefusedByTheAdminGuard (phpunit).

- **GIVEN** an authenticated user who is not an administrator and holds no delegation for the keepiq admin settings
- **WHEN** they call `GET /api/v1/admin/members`
- **THEN** Nextcloud MUST refuse the request before the controller runs

### Requirement: Member overview returns metadata only

The member overview MUST return identifiers, statuses, counts and dates only. It MUST NOT return a certificate, a private key blob, a secret name or any ciphertext.

#### Scenario: No key material in the list
@e2e exclude Server-side response shape; covered by MemberOverviewServiceTest::testRowsCarryNoKeyMaterial (phpunit).

- **GIVEN** a page of users with active suites and secrets
- **WHEN** an administrator calls `GET /api/v1/admin/members`
- **THEN** no row MUST contain a `certificate`, `privateKey`, `key`, `login` or `additionalFields` field

### Requirement: Administrator acts on a member row

The admin settings MUST show the member overview in a "Members" section with a status filter and a search field. Each row MUST offer "Offboard", which prefills the leaving user in the team offboarding section, and "Revoke suite", which prefills the suite id in the encryption suites section, when the user has an active suite.

#### Scenario: Revoke a suite without typing its id
@e2e exclude Covered by tests/components/MemberOverviewSection.spec.js 'hands the row to the offboarding and encryption suite sections' (Revoke suite on alice's row puts her suite id in the encryption suites section) (vitest).

- **GIVEN** an administrator on the Keepiq admin settings page and user `alice` with an active suite
- **WHEN** they choose "Revoke suite" on the `alice` row of the "Members" section
- **THEN** the "Encryption suites" section MUST show `alice`'s active suite id in its suite id field

#### Scenario: Start offboarding from the list
@e2e tests/e2e/workflows/member-overview-offboarding.spec.ts; unit: tests/components/MemberOverviewSection.spec.js::hands the row to the offboarding and encryption suite sections (choosing Offboard on the bob row makes bob the leaving user of the offboarding section) (vitest)

- **GIVEN** an administrator on the Keepiq admin settings page
- **WHEN** they choose "Offboard" on the `bob` row of the "Members" section
- **THEN** the "Team offboarding" section MUST show `bob` as the leaving user
