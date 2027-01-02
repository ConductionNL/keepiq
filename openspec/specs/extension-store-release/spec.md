# extension-store-release Specification

## Purpose
Releasing the browser extension: building the packages, publishing them to the Chrome, Firefox and Edge stores, and rolling them out in an organisation.

## Requirements

### Requirement: A pull request cannot reach store credentials

The extension workflow `.github/workflows/browser-extension.yml` MUST build, lint and test both the Chrome and the Firefox target for a pull request, and MUST run with read-only repository permissions and no store secret.

#### Scenario: A pull request cannot reach store credentials
@e2e exclude covered by browser-extension/scripts/workflow-pull-request.test.ts 'runs when a pull request changes the extension manifest', 'tests, lints and builds the Chrome and Firefox targets' and 'reaches no store credential: no secret, no environment, a read-only token' (vitest)
- **GIVEN** a pull request that changes `browser-extension/manifest.json`
- **WHEN** the extension workflow runs for that pull request
- **THEN** it MUST build, lint and test both targets
- **AND** it MUST NOT have access to any store secret

### Requirement: Packages are built from source per browser

The system MUST build a Chrome manifest and a Firefox manifest with `browser_specific_settings.gecko.id` from one source tree (`browser-extension/wxt.config.ts`), and MUST take the manifest `version` from `browser-extension/package.json`.

#### Scenario: Both targets build and the Firefox package loads
@e2e exclude covered by the extension workflow: `npm run build`, `npm run build:firefox`, `web-ext lint` and `npm run test:firefox-smoke` (loads the Firefox package in headless Firefox) run on every pull request
- **GIVEN** the extension workflow on any commit
- **WHEN** it builds the Chrome and Firefox targets
- **THEN** both packages MUST build, and the Firefox package MUST load in headless Firefox

### Requirement: The privacy policy states what the extension sends

The system MUST publish a privacy policy for the extension at `docs/browser-extension/privacy.md` that states what the extension sends to the paired Keepiq server and that the master password and decrypted secrets never leave the browser.

#### Scenario: The policy names what leaves the browser
@e2e exclude covered by review of docs/browser-extension/privacy.md (the policy lists every request the extension makes and says the master password and decrypted secrets stay in the browser); a documentation page has no test
- **GIVEN** the privacy policy page
- **WHEN** a reader looks for what the extension sends
- **THEN** it lists the requests to the paired server and says the master password and decrypted secrets never leave the browser

### Requirement: The pairing handshake returns the server version

The system MUST return the Keepiq server version as `serverVersion` from `POST /api/v1/extension/pair`.

#### Scenario: Pairing names the server version
@e2e exclude covered by tests/Unit/Controller/ExtensionControllerTest.php (the pair response carries `serverVersion`) (phpunit)
- **GIVEN** a Keepiq server at version `0.3.4`
- **WHEN** the extension pairs
- **THEN** the response MUST carry `serverVersion` `0.3.4`

### Requirement: The extension is published in the browser stores

The workflow `.github/workflows/extension-release.yml` builds this from an `extension-v<semver>` tag, in the protected `extension-stores` environment, with a daily signed-Firefox follow-up job. The system MUST publish the browser extension to the Chrome Web Store, Firefox Add-ons and Microsoft Edge Add-ons from a CI job that runs on an `extension-v<semver>` tag, and MUST attach the built packages, including a signed Firefox package for self-hosting, to a GitHub release for that tag. The publishing job MUST run in a protected GitHub environment that a maintainer approves.

#### Scenario: A tag ships to the stores
@e2e exclude covered by browser-extension/scripts/workflow-release.test.ts (vitest): the tag check, the packaging without secrets, the submit to all three stores behind `extension-stores` and the release with the Chrome zip and the Firefox package are read from the workflow; the store uploads themselves need the store secrets and are not run here
- **GIVEN** a maintainer pushes the tag `extension-v1.2.0`
- **WHEN** a maintainer approves the `extension-stores` environment for the release job
- **THEN** the job MUST submit the Chrome package to the Chrome Web Store, the Firefox package to Firefox Add-ons and the Chrome package to Edge Add-ons
- **AND** the GitHub release `extension-v1.2.0` MUST hold the Chrome zip and the Firefox package

#### Scenario: The signed Firefox file follows the review
@e2e exclude covered by browser-extension/scripts/signed-firefox.test.ts (vitest): the approved file of a version is picked, an unreviewed one is refused, a hash that differs is refused and a difference outside `META-INF/` is named; the daily job is read from browser-extension/scripts/workflow-release.test.ts
- **GIVEN** the release `extension-v1.2.0` exists and Firefox Add-ons has approved version 1.2.0
- **WHEN** the daily follow-up job runs, or a maintainer runs it for version 1.2.0
- **THEN** the job MUST attach the file Firefox Add-ons signed to the release `extension-v1.2.0`
- **AND** it MUST refuse to attach a file whose hash differs from the one Firefox Add-ons publishes, or whose files other than the signature differ from the release's Firefox package

### Requirement: Two builds of one commit match

The system MUST fail the workflow when two builds of the same commit produce different packages.

#### Scenario: Two builds match
@e2e exclude covered by browser-extension/scripts/reproducible-build.sh, run by the extension workflow as `npm run test:reproducible`, and by browser-extension/scripts/workflow-pull-request.test.ts 'builds the Firefox package twice and compares the hashes' (vitest)
- **GIVEN** the extension workflow on any commit
- **WHEN** it builds the Firefox target twice
- **THEN** the two package hashes MUST be equal, or the workflow MUST fail

### Requirement: The manifest requests no unused permission

The manifest MUST NOT request a permission that no extension code uses.

#### Scenario: An unused permission fails the build
@e2e exclude covered by browser-extension/scripts/manifest-permissions.test.ts 'names `scripting` when a manifest lists it without a call site' and 'names a permission whose call site is gone' (vitest)
- **GIVEN** a manifest that lists `scripting`
- **WHEN** the extension test suite checks every requested permission against its call sites in `browser-extension/src/`
- **THEN** the test MUST fail naming `scripting`

### Requirement: The extension checks the server version before showing the vault (planned)

This requirement is planned and not built: the extension reads the server version (`fetchVersion`) but no popup view tells a vault owner that an old server needs an update. The extension MUST show an update message instead of the vault view when the server version is below the extension's minimum.

#### Scenario: Old server, new extension
@e2e exclude covered in part by browser-extension/src/vault/unlock.test.ts 'refuses a Keepiq older than the minimum and stays locked' and 'refuses a stored old version offline, but not a missing one' (a server below `MIN_KEEPIQ_VERSION` makes unlock fail with `keepiq_outdated` and keeps the vault locked) and by browser-extension/src/api/keepiq-version.test.ts (the version comparison) (vitest) and by browser-extension/entrypoints/popup/views/Unlock.test.tsx 'is named before anything is typed, and only for an old server' (the popup wording) and browser-extension/src/background/router.test.ts 'is reported on the account from its stored version' (the flag the popup reads); the extension's source has no call to `GET /api/v1/extension/match` at all, so that half holds by absence and no test asserts it
- **GIVEN** a store-updated extension whose minimum server version is newer than the paired Keepiq server
- **WHEN** a vault owner opens the popup
- **THEN** the popup MUST say the Keepiq server needs an update
- **AND** the extension MUST NOT call `GET /api/v1/extension/match`

### Requirement: Organisations can force-install the extension (planned)

This requirement is planned and not built: no page documents the enterprise policies. The system MUST document how an administrator force-installs the extension by store id through Chrome and Edge enterprise policy, and how to deploy the signed Firefox package through Firefox enterprise policy.

#### Scenario: Chrome policy install
@e2e exclude planned, not built: the policy documentation does not exist yet
- **GIVEN** an administrator who adds the Keepiq store id to `ExtensionInstallForcelist`
- **WHEN** a managed Chrome profile starts
- **THEN** the Keepiq extension MUST be installed and shown in the toolbar without user action
