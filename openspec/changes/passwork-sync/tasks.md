# Tasks: sync Passwork vaults into Keepiq until cutover

## 1. Ground truth

- [ ] 1.1 Record real Passwork 7 responses from a test vault: master key options, user keys, vaults, folders, item search, items, batch and one attachment. Use test data only: an item with a `totp` custom, a `password` custom, tags, a nested folder and one attachment. Store them under `tests/fixtures/passwork/` with the test master password in the fixture readme. Verify: a fixture file per endpoint, and a grep for the real company domain finds nothing.
  - Not done yet: no Passwork test vault. Until it exists, `tests/fixtures/passwork/synthetic/` holds a synthetic vault written and read back by passwork-python (see its README), and `tests/fixtures/passwork/upstream/` holds the responses passwork-python's own tests recorded.
- [x] 1.2 Draw boards `keepiq/KqPassworkSync` (sync dialog: link state, vault to team folder mapping, Sync now, run report) and `keepiq/KqAdminPasswork` (admin section: sync owners, stop sync) on identity.conduction.nl/screens. Verify: both boards render.
  - Drawn in design-system (`screens-src/zuiddrecht/KqPassworkSync.dc.html`, `KqAdminPasswork.dc.html`) and published: identity.conduction.nl/screens/boards/KqPassworkSync and /KqAdminPasswork render (checked 19 Dec 2026).

## 2. Reader (browser)

- [x] 2.1 `src/sync/passwork/crypto.js`: PBKDF2 master key, `EVP_BytesToKey` AES-256-CBC with base32 over base64, RSA-OAEP-SHA256 with a PKCS#1 v1.5 fallback, item, custom and attachment decryption. Add `spark-md5` and `node-forge` at the versions in the proposal, after checking the registry again. Verify: vitest decrypts every 1.1 fixture to its known values, and a wrong master password throws at the key step.
- [x] 2.2 `src/sync/passwork/client.js`: calls go through the Keepiq proxy, with batches of 50 and the master key hash per call. Verify: vitest with a stubbed proxy.
- [x] 2.3 `src/sync/passwork/mapper.js`: the D6 field mapping and the fingerprint. Verify: vitest per row of the D6 table, and an unchanged item keeps its fingerprint.

## 3. Backend

- [x] 3.1 `passwork` entry in `lib/Settings/connections.json` with `withholdBodies` and `passHeaders: ["X-Master-Key-Hash"]`. Verify: `ConnectionsDeclarationTest` validates against integriq's schema once integriq `passwork-source` adds both keys.
  - Done with integriq#4798 (schema fixture at its merge commit 9b78159b). The entry has no `settingsUrl` yet: the Passwork sync admin section is 4.2, which adds the link and drops `passwork` from `WITHOUT_SECTION` in `ConnectionsDeclarationTest`. gate-116 needs ConductionNL/.github#1058 (integriq passwork-source 2.1c) to accept the new keys.
- [x] 3.2 Migration for `keepiq_passwork_vault_map` and `keepiq_passwork_item_map`, with entities and mappers. Verify: PHPUnit on the mappers.
- [x] 3.3 `PassworkSyncController`: `call` (sync owner check first, D2 path allowlist, batch sub-request check, event dispatch guarded by `class_exists`, path-template-only logging), vault map CRUD, item map upsert and list, and `stop`. Add routes. Verify: PHPUnit for 403 for a non-owner, 400 for a write path or a batch with a write, `not-available` without integriq, 409 after stop, and no body in the log.
- [x] 3.4 Admin settings: sync owners (users), and stop sync. Verify: PHPUnit on the settings save.

## 4. Runner and UI

- [x] 4.1 `src/store/modules/passworkSync.js`: a run that creates, updates or trashes through `secret.createSecret`, `secret.updateSecret` and `attachment.upload`, writes the item map per item, resumes, and holds an item back when an attachment fails. Verify: vitest over the 1.1 fixtures: first run creates everything, second run changes nothing, an edited fixture updates, a removed fixture trashes.
  - Built over the synthetic vault of 1.1 (`tests/vitest/sync/passwork/runner.spec.js`, `tests/store/passworkSync.spec.js`); rerun on the real recordings when 1.1 lands. The run itself is `src/sync/passwork/runner.js`; a trashed item keeps its map row with fingerprint `trashed`, so it is trashed once. An item interrupted between its secret write and its map write is created again on resume (the map row is the only commit point).
- [ ] 4.2 `src/dialogs/PassworkSyncDialog.vue` and the admin section, to the 1.2 boards; give the `passwork` connection its `settingsUrl` to that section (REQ-PWS-001). Mark synced secrets with "From Passwork" and the last sync time. Verify: Playwright on a test instance against a stubbed Passwork source in integriq mock mode. The test asserts the canary name from REQ-PWS-003 is absent from all three logs. Drop the `@e2e exclude` lines it covers.
  - Admin half done (19 Dec 2026): `src/components/settings/PassworkSyncSection.vue` in the People area (sync owners, Integriq link, Stop sync behind `src/dialogs/PassworkStopConfirmDialog.vue`, the stopped state), anchor `#section-passwork-sync`, which `lib/Settings/connections.json` now links as the `passwork` connection's `settingsUrl` (`ConnectionsDeclarationTest` has no connection without a section any more). Vitest: `tests/components/PassworkSyncSection.spec.js`. Still open: the dialog (below).
  - Dialog done (19 Dec 2026): `src/dialogs/PassworkSyncDialog.vue`, opened from Sync Passwork in the secret list's toolbar, which only a sync owner sees (initial state `passworkSyncOwner` from `lib/Listener/PassworkSyncStateListener.php` on the keepiq page). It reads the master password from a Keepiq secret the owner picks, opens Passwork in the browser, maps each vault to one of the owner's team folders or Do not sync, and runs the mapped vaults in turn with a combined report and the failed items per vault. It tells apart (`src/sync/passwork/syncProblem.js`): stopped, not an owner, no Integriq and not linked (both point at Import with a Passwork JSON export as the fallback), a wrong master password (nothing read), an expired session, and any other failure (run again, it resumes). A run that breaks off keeps the partial report. Vitest: `tests/components/PassworkSyncDialog.spec.js`, `tests/vitest/sync/passwork/syncProblem.spec.js`; PHPUnit: `PassworkSyncStateListenerTest`.
  - From Passwork marker done (19 Dec 2026): the secret list answer carries `passworkSyncedAt` on every row the sync wrote (one `secret_id IN (...)` lookup per page through `PassworkSyncMaps::withOrigin`, trashed rows left out), and `src/components/PassworkOriginMarker.vue` shows From Passwork with the last sync as its title. It stays after cutover. PHPUnit: `SecretAddressesControllerTest::testTheListMarksTheRowsFromPasswork`, `PassworkSyncMapsTest::testSyncedAt*` and `testWithOriginMarksOnlyTheSyncedRows`; vitest: `tests/components/PassworkOriginMarker.spec.js`.
  - Still open: the Playwright run against a stubbed Passwork source in integriq mock mode (with the REQ-PWS-003 canary check), and dropping the `@e2e exclude` lines it covers.
- [x] 4.3 Strings in every shipped locale. Verify: `npm run test:l10n`.
  - The admin section's 19 strings and the dialog's 22 are in all 36 locales (19 Dec 2026, `test:l10n` parity OK). So are the marker's 2.

## 5. Close out

- [x] 5.1 Admin guide in `docs/`: link the source in integriq, pick a sync account that sees every vault, store the master password as a Keepiq secret, map vaults, run, stop at cutover, and rotate critical secrets afterwards. Verify: the docs build.
  - `docs/passwork-sync.md` (19 Dec 2026): link in Integriq, sync owners, the master password as a Keepiq secret, map and run, the failure messages and the JSON export fallback, stop at cutover, rotate afterwards. `cd docs && npm run build` succeeds.
- [ ] 5.2 Pilot on cloud.conduction.nl with one Conduction vault. Compare item and attachment counts with Passwork. Verify: the counts match, and spot-check five items with attachments.
- [ ] 5.3 Archive the change. Verify: `openspec validate passwork-sync --strict`.
