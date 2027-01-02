# Declarative pages: personal activity and the application register

## Why
Ruben decided on 29 Dec 2026 that every page in every Conduction app becomes manifest config over the shared nextcloud-vue page types and widgets. A fleet audit found two Keepiq pages that the shared types express: `PersonalActivity` on `/my-activity` and `ApplicationRegister` on `/applications`. Both are routed `type: "custom"` pages today.

## What changes
- `PersonalActivity` becomes a `type: "index"` page over the endpoint source: rows from `GET /apps/keepiq/api/v1/audit/me` (at `entries`), columns Event, Object and Time. The event label, the object fallback and the time come from three formatters in `src/utils/auditFormatters.js`, which `App.vue` hands to `CnAppRoot`. `PersonalActivityView.vue` is deleted.
- `ApplicationRegister` follows in the next slice of this change.

## Impact
- `src/manifest.json`, `src/registry.js`, `src/App.vue`, `src/utils/auditFormatters.js` (new), `src/views/PersonalActivityView.vue` (removed).
- Tests: `tests/utils/auditFormatters.spec.js` (new); the two component specs of the old view are removed and the date golden spec reads the new formatter.
- No backend change; `AuditController::mine` keeps its actor scope.
