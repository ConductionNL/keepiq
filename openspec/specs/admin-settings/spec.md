# Admin Settings Specification

**Status**: in-progress

**Standards**: OCP\Settings\ISettings, OCP\IAppConfig
**Feature tier**: MVP | V1

**OpenSpec changes:** [implement-dashboard-settings](../../changes/implement-dashboard-settings/)

## Purpose

The Keepiq admin settings page provides configuration and monitoring for vault administrators. It covers master password policy enforcement, Certificate Authority health and management, and application approval queue access. The admin settings use `CnSettingsSection` and `CnVersionInfoCard` from `@conduction/nextcloud-vue`.

## Data Model

No new entities. Admin settings use Nextcloud's `IAppConfig` for storage:

| Setting Key | Type | Default | Notes |
|-------------|------|---------|-------|
| `min_password_length` | int | 12 | Range: 12–20 |
| `min_password_score` | int | 3 | Range: 3–4 (zxcvbn score) |
| `default_session_timeout` | string | `session` | Enum: `session`, `10min`, `30min` |
| `ca_auto_renew_enabled` | bool | true | Auto-renew intermediate certificate |

CA status is derived from `CACertificate` entity queries, not from `IAppConfig`.

See [ARCHITECTURE.md](../../docs/ARCHITECTURE.md) for entity definitions.

## Requirements

### Requirement: Version Info Card [MVP]
The admin settings page MUST start with a `CnVersionInfoCard` showing the app name, version, and update status.

#### Scenario: Admin opens settings
- GIVEN the admin navigates to Keepiq settings
- WHEN the page loads
- THEN the first section MUST be a `CnVersionInfoCard` with app name "Keepiq" and current version

### Requirement: Master Password Policy [MVP]
The admin MUST be able to configure the minimum master password strength requirements.

#### Scenario: Admin raises minimum length
- GIVEN an admin sets `min_password_length` to 16
- WHEN a user creates or changes their master password
- THEN the system MUST reject passwords shorter than 16 characters
@e2e exclude covered by tests/components/PasswordStrengthMeter.spec.js::enforces the administrator's raised length floor (vitest)

#### Scenario: Admin raises minimum score
- GIVEN an admin sets `min_password_score` to 4
- WHEN a user creates or changes their master password
- THEN the system MUST reject passwords with zxcvbn score below 4
@e2e exclude covered by tests/components/PasswordStrengthMeter.spec.js::enforces the administrator's raised score floor (vitest)

#### Scenario: Cannot lower below app minimum
@e2e exclude Server-side validation of below-minimum values — the settings form API response is tested in PHPUnit; the UI does not surface a separate rejection message panel in v0.1.
- GIVEN the hardcoded app minimum is length 12 and score 3
- WHEN an admin attempts to set values below these minimums
- THEN the system MUST reject the change

### Requirement: CA Health Display [MVP]
The admin settings MUST display the current CA status with health indicator.

#### Scenario: CA healthy
- GIVEN the CA is bootstrapped and no renewal is needed
- WHEN admin views settings
- THEN the CA section MUST show "Healthy" status with root and intermediate expiry dates

#### Scenario: CA not configured
@e2e exclude Requires the CA bootstrap to have failed — cannot reliably put the test environment into a CA-absent state without destroying the running instance's CA; covered by PHPUnit with a mocked CACertificateService.
- GIVEN the CA bootstrap failed
- WHEN admin views settings
- THEN the CA section MUST show "Not configured" with a "Retry bootstrap" button

#### Scenario: CA expiring soon
@e2e exclude Requires the intermediate certificate to be within 30 days of expiry — cannot manipulate certificate timestamps in a running test environment without replacing the DB record; covered by PHPUnit with a mocked CA status.
- GIVEN the intermediate certificate is within 30 days of expiry
- WHEN admin views settings
- THEN the CA section MUST show "Expiring soon" in warning state

### Requirement: CA Management Actions [V1]
The admin MUST be able to perform CA management actions.

#### Scenario: Force intermediate renewal
@e2e exclude The "Force renew intermediate" button is a V1 admin action; triggering it in a live test environment would revoke the running instance's intermediate certificate and re-sign all suites — destructive side-effect not safe in a shared dev environment; covered by PHPUnit CACertificateControllerTest.
- GIVEN the admin clicks "Force renew intermediate"
- WHEN the operation completes
- THEN the old intermediate MUST be revoked
- AND all active EncryptionSuites MUST be re-signed
- AND a confirmation MUST show how many suites were re-signed

#### Scenario: Retry CA bootstrap
@e2e exclude Requires the CA to be in "Not configured" state (see ca-not-configured exclude); covered by PHPUnit CACertificateControllerTest.
- GIVEN the CA is in "Not configured" state
- WHEN the admin clicks "Retry bootstrap"
- THEN the system MUST attempt to generate root + intermediate certificates

### Requirement: Application Approval Queue [MVP]
The admin settings MUST provide access to the application approval queue.

#### Scenario: Pending applications exist
- GIVEN one or more applications have `status = pending`
- WHEN admin views settings
- THEN the applications section MUST list pending applications with approve/reject actions
@e2e exclude covered by tests/components/ApplicationQueueSection.states.spec.js::lists every pending application with an approve and a reject action (vitest)

#### Scenario: No pending applications
- GIVEN no applications are pending
- WHEN admin views settings
- THEN the applications section MUST show an empty state
@e2e exclude covered by tests/components/ApplicationQueueSection.states.spec.js::shows an empty state and no rows when nothing is pending (vitest)

## User Stories

- As an administrator, I want to set the minimum master password strength so that all users meet our security policy
- As an administrator, I want to see CA health at a glance so that I know when certificates need attention
- As an administrator, I want to force-renew the intermediate certificate if it's compromised
- As an administrator, I want to retry CA bootstrap if it failed during installation
- As an administrator, I want to approve or reject application registrations from the settings page

## Acceptance Criteria

- [ ] Admin settings page starts with CnVersionInfoCard
- [ ] Master password length is configurable (12–20, default 12)
- [ ] Master password score is configurable (3–4, default 3)
- [ ] Values below app minimums are rejected
- [ ] CA health status is displayed with root and intermediate expiry dates
- [ ] CA status shows appropriate state: Healthy, Expiring soon, Action required, Not configured
- [ ] "Not configured" state shows retry bootstrap button
- [ ] Force intermediate renewal button is available (V1)
- [ ] Force renewal revokes old intermediate and re-signs all suites
- [ ] Pending applications are listed with approve/reject actions
- [ ] Empty state shown when no applications are pending
- [ ] All settings are stored via IAppConfig
- [ ] Settings page uses CnSettingsSection for each logical group

## Notes

- Admin settings are registered via `OCP\Settings\ISettings` and `OCP\AppFramework\Http\TemplateResponse`.
- The admin settings page is accessible at `/settings/admin/keepiq`.
- Related specs: encryption-suites (CA management), application-mgmt (approval queue)

### Requirement: The admin page holds a tab per area the viewer holds

The Keepiq admin page MUST be one `CnAdminSettingsShell` with the board look and an underline tab strip that holds one tab per admin area the viewer holds, in page order: General, Policies, Applications and machine access, People and offboarding, Audit and compliance. The tab id MUST be the area key, and the open tab MUST be the address fragment (`#<area>`). Only the open tab MUST be mounted. Each area MUST stay its own delegable settings class, so a delegated admin sees only the tabs of the areas they hold; a viewer who holds one area MUST see no tab strip. The version card MUST show only to a viewer who holds General. A link to a section MUST open the tab of the area that holds it.

#### Scenario: A fragment opens its area tab
- GIVEN an administrator who holds every area
- WHEN they open /settings/admin/keepiq#policies
- THEN the Policies tab MUST be open with the policy sections
- AND the sections of the other areas MUST NOT be mounted
- AND choosing Audit and compliance MUST change the address to #audit

#### Scenario: A link to a section opens its area tab
@e2e exclude covered by tests/views/AdminAreaSettings.spec.js::rewrites a link to a section to the tab of its area (a #section-siem link is rewritten to #audit and names the section to scroll to) (vitest)
- GIVEN the address /settings/admin/keepiq#section-siem
- WHEN the page loads
- THEN the address MUST read /settings/admin/keepiq#audit
- AND the Audit and compliance tab MUST be open and the page MUST scroll to the SIEM section

#### Scenario: A delegated admin sees only their areas


@e2e exclude Covered by tests/views/AdminRoot.spec.js 'shows no version card to an admin who does not hold General' (Policies and Audit held: the tabs are policies and audit only and showVersionCard is false) and tests/views/AdminAreaSettings.spec.js 'holds an area only when its flag is exactly true' (vitest), with tests/Unit/Service/AdminAreaAuthorizerTest.php::testADelegatedUserHoldsOnlyTheDelegatedArea (the server flags only the delegated areas) (phpunit).
- GIVEN a group delegated the Policies and Audit and compliance areas
- WHEN a member opens /settings/admin/keepiq
- THEN the tab strip MUST hold Policies and Audit and compliance only
- AND the page MUST show no version card

### Requirement: The Apple Team ID lets an iPhone open Send links in the app

The General area holds the Apple Team ID (`ios_team_id`, ten letters and digits, empty by default). While it is set, the server publishes the association file for the Keepiq iOS app on `/.well-known/apple-app-site-association`, so an iPhone opens a Send link in the app. While it is empty, the route answers 404 and Send links open in the browser.

#### Scenario: The server publishes the association file

@e2e exclude Covered by tests/Unit/Controller/AppSiteAssociationControllerTest.php::testTeamIdSetServesTheAssociation (phpunit).
- GIVEN an administrator has set the Apple Team ID
- WHEN Apple fetches the association file
- THEN the response MUST be JSON naming `<TeamID>.nl.conduction.keepiq` and the Send link path `/apps/keepiq/public/send/*`

#### Scenario: No Team ID, no file

@e2e exclude Covered by tests/Unit/Controller/AppSiteAssociationControllerTest.php::testNoTeamIdAnswersNotFound (phpunit).
- GIVEN no Apple Team ID is set
- WHEN the route is called
- THEN it MUST answer 404

#### Scenario: A malformed Team ID is refused

@e2e exclude Covered by tests/Unit/Service/AppLinkSettingsTest.php::testRefusesAnInvalidTeamId (phpunit).
- GIVEN an administrator saves a Team ID that is not ten letters and digits
- WHEN the settings are saved
- THEN the save MUST be refused and the stored value MUST stay as it was
