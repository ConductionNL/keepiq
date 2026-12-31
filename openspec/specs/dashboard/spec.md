# Dashboard Specification

**Status**: in-progress

**Standards**: Nextcloud Dashboard API
**Feature tier**: MVP | V1

**OpenSpec changes:** [implement-dashboard-settings](../../changes/implement-dashboard-settings/)

## Purpose

The Keepiq dashboard is the landing page after unlocking the vault. It provides a personal vault summary, quick access to recent and shared secrets, and — for administrators — CA health status and pending application registrations. The dashboard is designed as a security-aware overview: it highlights compromised secrets, active migrations, and vault health indicators.

## Data Model

No new entities. The dashboard aggregates data from existing entities:
- `Secret` — count by owner, count where `possibly_compromised_at` is set
- `SecretShare` — count of shares received
- `Application` — count where `status = pending` (admin only)
- `CACertificate` — expiry dates, health status (admin only)
- `SuiteMigration` — active migration status

See [ARCHITECTURE.md](../../docs/ARCHITECTURE.md) for entity definitions.

## Requirements

### Requirement: Vault Summary Cards [MVP]
The dashboard MUST display KPI summary cards showing the user's vault status at a glance.

#### Scenario: User views dashboard
@e2e exclude Dashboard in v0.1 renders placeholder/sample KPI counts from the manifest — the summary cards are not yet wired to a live vault-stats API; covered when the vault-stats API is implemented.
- GIVEN a user has unlocked the vault
- WHEN they view the dashboard
- THEN the system MUST display:
  - Total secrets count (owned + received shares)
  - Shared secrets count (secrets shared with the user)
  - Folder count
  - Compromised secrets count (where `possibly_compromised_at` is set, highlighted in warning color)

#### Scenario: Empty vault
@e2e exclude Dashboard in v0.1 renders placeholder/sample counts from the manifest — dynamic real vault stats (0 secrets → empty state with guidance) are not yet wired to any backend API; covered when the vault-stats API is implemented.
- GIVEN a new user has just created their EncryptionSuite
- WHEN they view the dashboard
- THEN the system MUST show an empty state with guidance to create their first secret

### Requirement: Migration Status Banner [MVP]
The dashboard MUST display a prominent banner when a suite migration is in progress or completed with errors.

#### Scenario: Migration in progress
@e2e exclude Migration banner requires a SuiteMigration row in `in_progress` state — no API to seed this in v0.1 without running an actual compromise recovery; and the migration-resume screen it links to is not yet built.
- GIVEN a `SuiteMigration` record exists with status `in_progress`
- WHEN the user views the dashboard
- THEN the system MUST display a warning banner: "Key migration in progress — {N} secrets remaining"
- AND the banner MUST link to the migration resume screen

#### Scenario: Migration completed with errors
@e2e exclude Requires a SuiteMigration row with `completed_with_errors` and a failed-secrets list screen — neither seeding API nor the target screen is built in v0.1.
- GIVEN a `SuiteMigration` record exists with status `completed_with_errors`
- WHEN the user views the dashboard
- THEN the system MUST display an error banner: "{N} secrets failed migration — retry required"
- AND the banner MUST link to the failed secrets list

### Requirement: Pending Applications Counter (Admin) [MVP]
The dashboard MUST display a pending application counter to vault administrators. Non-administrators MUST NOT see this counter.

#### Scenario: Pending applications exist
@e2e exclude covered by tests/vitest/dashboardPendingApplications.scenarios.spec.js (vitest: the queue widget's endpoint, row and footer route, and the pending_apps_count > 0 gate) and tests/Unit/Service/DashboardSummaryServiceTest.php::testFetchSummaryOmitsPendingAppsForNonAdmin (admin-only counter) (vitest, phpunit)
- GIVEN one or more applications are in `pending` status
- WHEN a vault administrator views the dashboard
- THEN the counter MUST show the number of pending registrations
- AND the counter MUST link to the approval queue

### Requirement: CA Health Status Card (Admin) [V1]
The admin dashboard MUST display a card showing the Certificate Authority health status.

#### Scenario: CA healthy

@e2e exclude no dashboard page renders the CA card yet: the summary API carries its data (tests/Unit/Service/DashboardSummaryCaHealthTest.php::testAdminCardMirrorsTheCaStatus, phpunit) and the admin settings page shows "Healthy" (CaHealthSection), but the dashboard has no card to open; covered when the card is built.

- GIVEN the CA is configured and no renewal is needed soon
- WHEN an admin views the dashboard
- THEN the CA card MUST show "Healthy" with the intermediate expiry date

@e2e exclude The dashboard sits behind the vault lock and the CA state cannot be seeded per run; covered by tests/vitest/dashboardCaHealth.scenarios.spec.js (the card's endpoint, value, caption and admin-only gate) and tests/Unit/Service/DashboardSummaryCaHealthTest.php (the status label and the admin-only block) (vitest, phpunit)

#### Scenario: CA action required

@e2e exclude no dashboard page renders the CA card yet: the summary API carries its data (tests/Unit/Service/DashboardSummaryCaHealthTest.php, phpunit) but the dashboard has no card with an "Expiring soon" warning or a link to the CA settings; covered when the card is built.

- GIVEN the intermediate certificate is within 30 days of expiry
- WHEN an admin views the dashboard
- THEN the CA card MUST show "Expiring soon" in warning state
- AND link to the CA management admin settings

@e2e exclude The dashboard sits behind the vault lock and an expiring intermediate cannot be seeded per run; covered by tests/vitest/dashboardCaHealth.scenarios.spec.js (the 29-day warning and the admin settings link) and tests/Unit/Service/DashboardSummaryCaHealthTest.php (the Expiring soon label) (vitest, phpunit)

### Requirement: Recently Accessed Secrets [V1]
The dashboard MUST be able to display a widget showing the user's most recently accessed secrets for quick navigation, where recent-access data is available.

#### Scenario: User with recent activity
@e2e exclude V1 recently-accessed-secrets widget depends on an unbuilt access-log table and secrets-access flow; the widget body shows placeholder text in v0.1 only.
- GIVEN a user has accessed secrets in the past 7 days
- WHEN they view the dashboard
- THEN the system SHOULD display up to 5 recently accessed secrets with name and type icon

### Requirement: Dashboard Requires An Unlocked Vault [MVP]
The dashboard MUST only render after the user has unlocked the vault in this browser. The lock screen is the route in front of it.

#### Scenario: Dashboard route gated by lock

- GIVEN the vault is locked in this browser
- WHEN the user opens the dashboard route
- THEN the app MUST send them to the lock screen, keeping the requested route as the return address

## User Stories

- As a user, I want to see my vault summary at a glance so that I know how many secrets I manage
- As a user, I want to see if any secrets are compromised so that I can take action immediately
- As a user, I want to know if a key migration is in progress so that I can resume it
- As an administrator, I want to see pending application registrations so that I can approve them quickly
- As an administrator, I want to see CA health so that I know when certificates need attention

## Acceptance Criteria

- [ ] Dashboard displays vault summary cards (total secrets, shared, folders, compromised)
- [ ] Empty state is shown for new users with no secrets
- [ ] Migration status banner appears when migration is in progress or has errors
- [ ] Banner links to migration resume/retry screen
- [ ] Pending applications counter is shown to vault administrators only
- [ ] Counter links to the approval queue
- [ ] CA health card shows status to administrators (V1)
- [ ] Recently accessed secrets widget displays up to 5 items (V1)
- [ ] Dashboard is the default landing page after unlock

## Notes

- The dashboard is only accessible after unlocking the vault (master password in session). The lock screen is the pre-dashboard route.
- Unlike other Conduction apps, the dashboard does not use CnStatsBlock from `@conduction/nextcloud-vue` — Keepiq implements its own KPI cards to match the security-focused design language.
- Related specs: encryption-suites (migration), application-mgmt (pending counter), secrets (compromised count)
