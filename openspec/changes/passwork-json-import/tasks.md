# Tasks: import a Passwork JSON export

## 1. Parser

- [x] 1.1 `src/import/parsers/passworkJson.js`: flat and nested shapes, vault + folder path, name/login/password/url, note and description to notes, `totp` custom to the login's `totp`, tags, unknown fields kept, attachment note. Verify: `tests/vitest/import-passwork-json.spec.js` with synthetic fixtures.
- [x] 1.2 Register it in `src/import/parsers/index.js` as "Passwork (JSON export)". Verify: the vitest finds it through `listParsers()`.

## 2. Wizard, docs

- [x] 2.1 Playwright: pick "Passwork (JSON export)", upload a synthetic export, import, see the secret in the vault (`tests/e2e/workflows/secret-import.spec.ts`).
- [x] 2.2 `docs/importing.md`: a Passwork row and what the export leaves out.

## 2b. Migration-grade fixes (keepiq-passwork-import-fixes-1220)

- [x] 2b.1 Password-type custom fields (Passwork `type: password`, Bitwarden `type: 1`) start masked via the `hidden` schema switch.
- [x] 2b.2 Tags become Keepiq tags (stored per created item after its chunk).
- [x] 2b.3 Folder names kept verbatim as path segments (`row.folderPath`), so a `/` in a name no longer splits it (it becomes `-`; the server refuses a slash in a folder name).
- [x] 2b.4 Redundant `folderName` field dropped.
- [x] 2b.5 Empty vaults and folders created after the commit.
- [ ] 2b.6 Each Passwork vault as a team folder with members (spec delta: requirement "Passwork vaults stay separate and can become team folders").
  - [x] 2b.6a Parser keys vaults by id; a same-named vault gets a ` (2)`, ` (3)` suffix. Verify: vitest 'keeps two same-named vaults apart'.
  - [x] 2b.6b Wizard: option "Import each Passwork vault as a team folder" (default on) and a per-vault member picker (users and groups) before the commit. Verify: component test of the step.
  - [x] 2b.6c Commit: after the items, share each vault's top-level folder as a team folder through the existing team-folder API and fan-out; a failed share is listed in the summary and keeps the items. Verify: store test with the API mocked; Playwright on a synthetic export with two vaults.
  - [ ] 2b.6d Optional: prefill members from the Passwork sync when it can read vault members.
  - [x] 2b.6e Destination per vault (keepiq#2962): match each vault by name with the writable team folders, else propose a new one; a row can be changed to another existing team folder, a new name or no team folder; colliding rows are named and confirmed. Verify: vitest tests/store/importVaultDestinations.spec.js.
  - [x] 2b.6f The step as a full-width table with one named row per vault (vault, passwords, destination, members); selects carry a visible label. Verify: component test of the step.
  - [x] 2b.6g Commit follows the rows: a matched vault's items go into the existing team folder, new team folders are created and shared; the summary lists per vault where it went. Verify: store test; Playwright on a synthetic export with one matching and one new vault.

## 3. Ground truth

- [ ] 3.1 Export Ruben's Passwork test vault as JSON and check the parser against it (no real data in the repository). Adjust the parser if the real file has another shape.

## 4. Release

- [ ] 4.1 Ship with the next keepiq beta.
