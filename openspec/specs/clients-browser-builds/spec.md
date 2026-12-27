# Clients browser builds Specification

**Status**: done

**OpenSpec changes:**
- [clients-extension-firefox-and-safari-builds](../../changes/archive/2026-12-27-clients-extension-firefox-and-safari-builds/) _(archived 2026-12-27)_

## Purpose
One extension source builds a loadable package for Chromium browsers (Chrome, Edge), Firefox and Safari, and CI checks that each one loads. Parity row clients-12.

## Requirements

### Requirement: One build per browser

The build MUST produce a loadable extension package for Chromium browsers (Chrome, Edge), for Firefox and for Safari, each with the manifest keys that browser requires. The Firefox package MUST start its background script, and the Chromium package MUST keep its service worker.

#### Scenario: Firefox starts the background

- **GIVEN** the Firefox package installed as a temporary add-on
- **WHEN** the browser loads it
- **THEN** the background script runs and the popup can reach it
- @e2e exclude covered by the "Load the Firefox package in headless Firefox" step of `.github/workflows/browser-extension.yml` (check-and-build job, `scripts/firefox-smoke.ts`), green on main

#### Scenario: Chromium is unchanged

- **GIVEN** the Chromium package loaded unpacked
- **WHEN** the browser loads it
- **THEN** the service worker registers as before
- @e2e exclude covered by `npm run test:e2e` in the e2e job of `.github/workflows/browser-extension.yml`, which loads the Chromium package in Playwright Chromium, green on main

#### Scenario: Safari package is produced

- **GIVEN** a macOS build runner
- **WHEN** the Safari conversion step runs
- **THEN** an Xcode project or app extension bundle is produced and its build log is kept
- @e2e exclude covered by the safari job of `.github/workflows/browser-extension.yml` on `macos-26` (`npm run package:safari`, install through safaridriver, build output uploaded as an artifact), green on main in run 51290689897

#### Scenario: Firefox reaches a server on its own port

- **GIVEN** the Firefox package and a server on a port other than the default one, such as `https://cloud.example.org:8443`
- **WHEN** the user adds the account and allows Keepiq to reach the server
- **THEN** the host permission the extension asks for is the host without the port (`https://cloud.example.org/*`), because Firefox keeps requests to a pattern with a port under CORS, and the account is added
- @e2e exclude covered by browser-extension/src/accounts/normalize-server-url.test.ts 'drops the port on Firefox, whose requests stay under CORS with a port in the pattern' (vitest, run in check-and-build)
