# extension-store-release Specification

## Purpose
Releasing the browser extension: building the packages, publishing them to the Chrome, Firefox and Edge stores, and rolling them out in an organisation.

## Requirements

### Requirement: The extension is published in the browser stores

The system MUST publish the browser extension to the Chrome Web Store, Firefox Add-ons and Microsoft Edge Add-ons from a CI job that runs on an `extension-v<semver>` tag, and MUST attach the built packages, including a signed Firefox package for self-hosting, to a GitHub release for that tag. The publishing job MUST run in a protected GitHub environment that a maintainer approves, and store credentials MUST NOT be readable by any pull-request workflow.

#### Scenario: A tag ships to the stores
@e2e exclude Not built: no workflow under .github/workflows runs on an extension-v<semver> tag or has an extension-stores environment, so there is no release job to test; the extension workflow today only checks and builds pull requests (see browser-extension/scripts/workflow-pull-request.test.ts).

- **GIVEN** a maintainer pushes the tag `extension-v1.2.0`
- **WHEN** a maintainer approves the `extension-stores` environment for the release job
- **THEN** the job MUST submit the Chrome package to the Chrome Web Store, the Firefox package to Firefox Add-ons and the Chrome package to Edge Add-ons
- **AND** the GitHub release `extension-v1.2.0` MUST hold the Chrome zip and the Firefox package
- @e2e exclude not built yet: `.github/workflows/browser-extension.yml` runs on pushes and pull requests to main and `stable*` and by hand, never on an `extension-v<semver>` tag, and no job publishes to a store or attaches a package to a release. There is no `extension-stores` environment to approve. A test of this scenario needs the release job first

#### Scenario: The signed Firefox file follows the review
@e2e exclude Not built: no workflow under .github/workflows runs on an extension-v<semver> tag or has an extension-stores environment, so there is no release job to test; the extension workflow today only checks and builds pull requests (see browser-extension/scripts/workflow-pull-request.test.ts). The daily follow-up job does not exist either.

- **GIVEN** the release `extension-v1.2.0` exists and Firefox Add-ons has approved version 1.2.0
- **WHEN** the daily follow-up job runs, or a maintainer runs it for version 1.2.0
- **THEN** the job MUST attach the file Firefox Add-ons signed to the release `extension-v1.2.0`
- **AND** it MUST refuse to attach a file whose hash differs from the one Firefox Add-ons publishes, or whose files other than the signature differ from the release's Firefox package
- @e2e exclude not built yet: no scheduled or manual follow-up job exists in `.github/workflows/browser-extension.yml`, so nothing attaches a signed Firefox file or compares hashes. It needs store credentials and a published review, which no test environment holds

#### Scenario: A pull request cannot reach store credentials

- **GIVEN** a pull request that changes `browser-extension/manifest.json`
- **WHEN** the extension workflow runs for that pull request
- **THEN** it MUST build, lint and test both targets
- **AND** it MUST NOT have access to any `extension-stores` secret
- @e2e exclude covered by browser-extension/scripts/workflow-pull-request.test.ts 'runs when a pull request changes the extension manifest', 'tests, lints and builds the Chrome and Firefox targets' and 'reaches no store credential: no secret, no environment, a read-only token' (vitest)

### Requirement: Packages are built from source per browser and reproducibly

The system MUST build a Chrome manifest with `background.service_worker` and a Firefox manifest with `browser_specific_settings.gecko.id` and `background.scripts` from one source tree, MUST take the manifest `version` from the release tag, and MUST fail the workflow when two builds of the same commit produce different packages.

#### Scenario: Two builds match
@e2e exclude Not built: browser-extension.yml builds the Firefox target once and compares no package hashes, so there is no check to test.

- **GIVEN** the extension workflow on any commit
- **WHEN** it builds the Firefox target twice
- **THEN** the two package hashes MUST be equal, or the workflow MUST fail
- @e2e exclude not built yet: `check-and-build` in `.github/workflows/browser-extension.yml` builds the Chromium, Firefox and Safari targets once each and never compares two builds of one target, so no reproducibility check runs. The scenario needs that step first

### Requirement: Listings carry a privacy policy and least permissions

The system MUST ship each store listing with a privacy policy that states the extension sends the server only ciphertext and the unencrypted `name` and `url` index fields, and stores only the pairing in extension storage. The manifest MUST NOT request a permission that no extension code uses.

#### Scenario: An unused permission fails the build

- **GIVEN** a manifest that lists `scripting`
- **WHEN** the extension test suite checks every requested permission against its call sites in `browser-extension/src/`
- **THEN** the test MUST fail naming `scripting`
- @e2e exclude covered by browser-extension/scripts/manifest-permissions.test.ts 'names `scripting` when a manifest lists it without a call site' and 'names a permission whose call site is gone' (vitest)

### Requirement: The extension checks the server version on pairing

The system MUST return the Keepiq server version from `POST /api/v1/extension/pair`, and the extension MUST show an update message instead of the vault view when the server version is below the extension's minimum.

#### Scenario: Old server, new extension
@e2e exclude Not built: nothing under browser-extension/src compares a minimum server version with the paired server, so the popup cannot show the update message yet.

- **GIVEN** a store-updated extension whose minimum server version is newer than the paired Keepiq server
- **WHEN** a vault owner opens the popup
- **THEN** the popup MUST say the Keepiq server needs an update
- **AND** the extension MUST NOT call `GET /api/v1/extension/match`
- @e2e exclude covered in part by browser-extension/src/vault/unlock.test.ts 'refuses a Keepiq older than the minimum and stays locked' and 'refuses a stored old version offline, but not a missing one' (a server below `MIN_KEEPIQ_VERSION` makes unlock fail with `keepiq_outdated` and keeps the vault locked) and by browser-extension/src/api/keepiq-version.test.ts (the version comparison) (extension vitest, run with npm test in browser-extension). The popup wording and the absence of a call to `GET /api/v1/extension/match` are not asserted by any test

### Requirement: Organisations can force-install the extension

The system MUST document how an administrator force-installs the extension by store id through Chrome and Edge enterprise policy, and how to deploy the signed Firefox package through Firefox enterprise policy.

#### Scenario: Chrome policy install
@e2e exclude Done by Chrome itself from the ExtensionInstallForcelist policy an administrator sets; Keepiq ships no code that installs the extension, so no test of ours can drive it.

- **GIVEN** an administrator who adds the Keepiq store id to `ExtensionInstallForcelist`
- **WHEN** a managed Chrome profile starts
- **THEN** the Keepiq extension MUST be installed and shown in the toolbar without user action
- @e2e exclude not testable here: force-install is Chrome enterprise policy acting on a store id, and no store id exists yet. The administrator documentation this requirement asks for is not written: no file under docs/ mentions `ExtensionInstallForcelist`
