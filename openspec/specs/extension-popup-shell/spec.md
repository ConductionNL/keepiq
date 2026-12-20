# extension-popup-shell Specification

## Purpose
The frame of the extension popup: the tab bar, the pop-out window, the remembered tab and the theme.

## Requirements

### Requirement: A tab bar at the bottom
The unlocked popup MUST show its tabs in a bar fixed to the bottom: This site, Vault, Generator, Send and Settings. The header with the account and the lock stays fixed at the top, and only the content between them scrolls. The popup is 380 pixels wide and at most 600 pixels high. The tabs carry text labels only; the "This site" tab is kept as its own tab rather than folded into Vault as suggestions.

#### Scenario: Settings from the tab bar
- **GIVEN** an unlocked popup
- **WHEN** the user picks Settings in the tab bar
- **THEN** the settings view opens
- @e2e exclude covered by browser-extension/entrypoints/popup/views/settings/Settings.test.tsx::lists the sections in order and opens each with a way back (extension vitest, run with npm test in browser-extension)

### Requirement: Reopen on the last tab
The popup MUST reopen on the tab it was last on, for the rest of the browser session only. The remembered tab MUST be forgotten when the account locks, so an unlock starts on This site.

#### Scenario: Last tab, then a lock
- **GIVEN** the popup was last on Generator
- **WHEN** it opens again, and later opens after a lock and an unlock
- **THEN** it opens on Generator, and after the lock on This site
- @e2e exclude covered by browser-extension/entrypoints/popup/views/Shell.test.tsx::reopens on the last tab from its first frame and browser-extension/src/background/requests.test.ts::defaults to Vault, remembers a tab and forgets it on lock (the Vault tab opens on This site) (extension vitest, run with npm test in browser-extension)

### Requirement: Pop out into a window
The popup MUST offer to open itself in its own window, which stays open while the user switches tabs. The window MUST act on the tab it was opened over: This site, the generator's site and fill all use that tab, and fill still refuses when that tab moved to another site. The pop-out button is hidden inside the window, and the window fills its own width.

#### Scenario: Pop out
- **GIVEN** an unlocked popup over a website
- **WHEN** the user picks pop out
- **THEN** a popup window opens pinned to that tab and the small popup closes
- @e2e exclude covered by browser-extension/entrypoints/popup/views/Shell.test.tsx::pops out with the tab it came from and closes itself and browser-extension/src/background/requests.test.ts::popup.popout opens the popup page in a window with the tab it came from (extension vitest, run with npm test in browser-extension)

#### Scenario: Fill from the window
- **GIVEN** a popped-out window pinned to a tab on example.com, while another tab is active
- **WHEN** the user fills a login
- **THEN** the pinned tab is filled, and a pinned tab that moved to another site is refused
- @e2e exclude covered by browser-extension/entrypoints/popup/hooks/hooks.test.tsx::fills the tab it came from and keeps the window open and browser-extension/src/autofill/fill.test.ts::without a record checks the tab itself and sends nothing to a tab that no longer matches (extension vitest, run with npm test in browser-extension)

### Requirement: Say when there is no website
When the tab is not an http or https page, This site MUST say "Open a website to see its logins." and offer nothing to fill.

#### Scenario: A browser page
- **GIVEN** the active tab shows a browser page
- **WHEN** the popup opens
- **THEN** This site shows the hint and no logins
- @e2e exclude covered by browser-extension/entrypoints/popup/views/Shell.test.tsx::says autofill is not available on a browser page, offering no item (extension vitest, run with npm test in browser-extension)

### Requirement: Follow the light or dark theme
The popup MUST take its colours from theme tokens, use dark values when the system prefers dark, and follow an explicit light or dark theme on the root element over the system preference.

#### Scenario: Dark system
@e2e exclude Visual theming of the extension popup. Checked live in Chromium with the dark colour scheme emulated.
- **GIVEN** a system set to dark
- **WHEN** the popup opens
- **THEN** it shows the dark tokens
