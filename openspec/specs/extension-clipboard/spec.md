# extension-clipboard Specification

## Purpose
Clearing what the browser extension copies, and reading a large vault without cutting it off.

## Requirements

### Requirement: Every copy is cleared after a delay the user sets
Every copy from the popup (a password, username or other field, a one-time code, a generated value, a Send link) MUST be cleared from the clipboard after a delay the user picks in Settings: never, 10, 20 or 30 seconds, or 1, 2 or 5 minutes, 30 seconds unless changed. The delay applies to every account in the browser. The worker MUST do the clearing, so it happens also when the popup has closed: Chromium clears through an offscreen document, Firefox from its background page. A newer copy restarts the wait. The clipboard is cleared whatever it holds by then, since reading it would need a permission to read every copy.

#### Scenario: Copy and close
- **GIVEN** an unlocked popup with an item open
- **WHEN** the user copies its password and the popup closes
- **THEN** the worker clears the clipboard 30 seconds later
- @e2e exclude covered by browser-extension/entrypoints/popup/hooks/hooks.test.tsx::copies, toasts and tells the background and browser-extension/src/background/background.test.ts::clears the clipboard from the worker 30 seconds after a popup copy, with the popup gone (extension vitest, run with npm test in browser-extension)

#### Scenario: Another delay
- **GIVEN** the delay set to 10 seconds, or to never
- **WHEN** the user copies twice, 8 seconds apart
- **THEN** the clipboard clears 10 seconds after the second copy, or not at all
- @e2e exclude covered by browser-extension/src/clipboard.test.ts::clears 10 seconds after the second of two copies 8 seconds apart and ::schedules nothing when the delay is never (extension vitest, run with npm test in browser-extension)

### Requirement: A large vault is never cut off in silence
When the extension reads the vault page by page (offline caching switched off), it MUST read until it has every item the server counts. When a page cannot be read, the sync MUST fail and keep the snapshot it had, instead of storing part of the vault as if it were all of it.

#### Scenario: Page by page
@e2e exclude covered by browser-extension/src/vault/sync.test.ts::reads every page of a vault of 250 items and ::leaves the previous snapshot untouched when a fallback page fails (extension vitest, run with npm test in browser-extension)
- **GIVEN** a vault of 250 items, or one whose third page fails
- **WHEN** it is read page by page
- **THEN** all 250 come back, or the sync fails and the previous snapshot stays
