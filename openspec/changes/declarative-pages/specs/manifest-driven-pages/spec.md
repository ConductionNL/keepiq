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
