## ADDED Requirements

### Requirement: One build per browser

The build MUST produce a loadable extension package for Chromium browsers (Chrome, Edge), for Firefox and for Safari, each with the manifest keys that browser requires. The Firefox package MUST start its background script, and the Chromium package MUST keep its service worker.

#### Scenario: Firefox starts the background

@e2e exclude covered by browser-extension/scripts/firefox-smoke.ts (`npm run test:firefox-smoke`, run by the Firefox job of .github/workflows/browser-extension.yml): it loads the Firefox package into headless Firefox over geckodriver and requires the background to answer a request from the popup. Playwright cannot load a WebExtension into Firefox.

- **GIVEN** the Firefox package installed as a temporary add-on
- **WHEN** the browser loads it
- **THEN** the background script runs and the popup can reach it

#### Scenario: Chromium is unchanged

@e2e exclude covered by the Playwright specs in browser-extension/e2e (browser-extension/playwright.config.ts): their fixture loads `.output/chrome-mv3` unpacked and waits for the extension's service worker before every test. They live beside the extension, not under tests/e2e.

- **GIVEN** the Chromium package loaded unpacked
- **WHEN** the browser loads it
- **THEN** the service worker registers as before

#### Scenario: Safari package is produced

@e2e exclude needs a macOS runner, which Playwright does not use: the macOS job of .github/workflows/browser-extension.yml builds the Safari package (`npm run build:safari`), runs the native handler tests, packages it and installs it with `npm run test:safari-smoke`, which requires an extension id back. The package and its zip are kept as artifacts; the Xcode project step is task 1.2, which is still open.

- **GIVEN** a macOS build runner
- **WHEN** the Safari conversion step runs
- **THEN** an Xcode project or app extension bundle is produced and its build log is kept

#### Scenario: Firefox reaches a server on its own port

@e2e exclude covered by browser-extension/src/accounts/normalize-server-url.test.ts (vitest) 'drops the port on Firefox, whose requests stay under CORS with a port in the pattern'. Whether Firefox then answers the login request needs a live Firefox and a server on a second port, which no Playwright test drives.

- **GIVEN** the Firefox package and a server on a port other than the default one, such as `https://cloud.example.org:8443`
- **WHEN** the user adds the account and allows Keepiq to reach the server
- **THEN** the host permission the extension asks for is the host without the port (`https://cloud.example.org/*`), because Firefox keeps requests to a pattern with a port under CORS, and the account is added
