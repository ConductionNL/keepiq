## ADDED Requirements

### Requirement: PersonalActivity renders as an index page over the audit feed

The system MUST render `/my-activity` as a `type:"index"` manifest page with `entitySource:"endpoint"` reading `/apps/keepiq/api/v1/audit/me` (rows at `entries`), with the columns event, object and when, no add button and no row selection. No routed custom component renders the page.

#### Scenario: Reading your own activity
- GIVEN the signed-in user has performed operations on secrets
- WHEN the user opens `/my-activity`
- THEN the page lists one row per entry with its event label, the object name (or id) and the time
@e2e exclude covered by tests/utils/auditFormatters.spec.js (vitest over the manifest and the formatters; the rows come from CnIndexPage's endpoint source, tested in nextcloud-vue).

#### Scenario: No activity yet
- GIVEN the user has no recorded operations
- WHEN the user opens `/my-activity`
- THEN the page shows "No activity recorded yet"
@e2e exclude covered by tests/utils/auditFormatters.spec.js 'lists event, object and when read-only, with its empty text'.

### Requirement: ApplicationRegister renders as an index page over the applications endpoint

The system MUST render `/applications` as a `type:"index"` manifest page with `entitySource:"endpoint"` reading `/apps/keepiq/api/v1/applications`, with the columns name, description, type and status (a badge), a name search the endpoint answers (`?search=`), the Register application dialog behind the Add button (`createModal`), and a row that opens the application. The list reloads when a registration was saved. No routed custom component renders the page.

#### Scenario: Reading your own applications
- GIVEN the signed-in user has registered applications
- WHEN the user opens `/applications`
- THEN the page lists them with their status as a badge, and a click on a row opens the application
@e2e exclude covered by tests/utils/applicationRegisterPage.spec.js (vitest over the manifest and the formatter) and the page-surfaces e2e spec.

#### Scenario: Registering an application
- GIVEN the user is on `/applications`, or follows the dashboard quick action (`/applications?new=1`)
- WHEN the user chooses Register application and saves the dialog
- THEN the dialog closes and the new application is in the list
@e2e exclude the modal and its reload are nextcloud-vue behaviour (`createModal`, `refreshOn`); the manifest side is asserted in tests/utils/applicationRegisterPage.spec.js.

#### Scenario: Searching by name
- GIVEN several applications
- WHEN the user types part of a name in the search box
- THEN only the applications whose name contains it, ignoring case, are listed
@e2e exclude covered by ApplicationControllerLifecycleTest::testIndexKeepsTheApplicationsWhoseNameMatchesTheSearch.
