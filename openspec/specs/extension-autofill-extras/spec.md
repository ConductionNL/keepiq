# extension-autofill-extras Specification

## Purpose
Filling and saving beyond the popup: fields in shadow roots, the context menu and shortcut, never-save sites and a folder on save.

## Requirements

### Requirement: Find fields in shadow roots and by their label
The content script MUST look for login fields in the page and in its open shadow roots. It MUST skip a hidden field, a disabled or read-only one, and one under `aria-hidden`. When no field is marked as a username by its type, autocomplete, name or id, a text field whose label, `aria-labelledby`, `aria-label` or placeholder names a user, e-mail, login or account counts as the username; failing that, the text field right before the password field.

#### Scenario: A web component and a labelled field
- **GIVEN** a login form inside an open shadow root, or one with a decoy field under aria-hidden and a username field known only by its label "E-mailadres"
- **WHEN** the fields are looked for
- **THEN** the real username and password fields are found
- @e2e exclude covered by browser-extension/src/autofill/fields.test.ts::finds a login form inside an open shadow root and ::finds a username known only by its label, past an aria-hidden decoy (extension vitest, run with npm test in browser-extension)

### Requirement: Fill from the context menu and a shortcut
The right-click menu of a form field MUST offer "Fill a login with Keepiq", and a keyboard shortcut (Ctrl+Shift+L, Command+Shift+L on a Mac, changeable in the browser) MUST do the same. When the site has exactly one login and the vault is unlocked, it fills at once, with the same frame and site checks as a fill from the popup. A locked vault, several logins or an https login on an http page MUST open the popup instead. Settings MUST show the current shortcut. When a fill from the popup finds no form, the popup MUST say so and stay open.

#### Scenario: One login for the site
- **GIVEN** an unlocked vault with one login for the site
- **WHEN** the user picks the menu item, or presses the shortcut
- **THEN** the login fills without the popup
- @e2e exclude covered by browser-extension/src/autofill/triggers.test.ts 'fills the single match, in the active tab when the command names none' (the shortcut fills the one login and opens no popup) (vitest, run green locally, mutation caught)

#### Scenario: Locked or several logins
- **GIVEN** a locked vault, or two logins for the site
- **WHEN** the user presses the shortcut
- **THEN** the popup opens and nothing fills
- @e2e exclude covered by browser-extension/src/autofill/triggers.test.ts 'opens the popup for several matches none used, and while locked' (nothing is sent to the tab, the popup opens) (vitest, run green locally, mutation caught)

#### Scenario: No form on the page
- **GIVEN** a page where no frame finds a login form
- **WHEN** the user picks a login in the popup
- **THEN** the popup says "Keepiq found no login form on this page to fill." and stays open
- @e2e exclude covered in part by browser-extension/entrypoints/popup/views/VaultList.test.tsx::stays open and says so when the page has no login form (the popup stays open and shows a toast when no frame finds a form) (extension vitest, run with npm test in browser-extension). The test asserts the toast "Unable to autofill on this page. Copy and paste instead.", not the wording of this scenario; the scenario or the toast needs to change.

### Requirement: Never offer to save on a site
The save offer for a new login, in the page and in the popup, MUST offer "Never for this site". A site on that list MUST get no save offer. Settings MUST list those sites, each with a way to take it off the list.

#### Scenario: Never, then again
- **GIVEN** a login submitted on new.example
- **WHEN** the user picks Never for this site
- **THEN** the next submit there gets no offer, until the user removes the site in Settings
- @e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts::with never, checks the press and appends the base domain to the excluded domains once and browser-extension/entrypoints/popup/views/settings/Notifications.test.tsx::removes an entry (extension vitest, run with npm test in browser-extension)

### Requirement: Save a new login into a folder
The popup's save offer for a new login MUST offer the vault's folders, "No folder" first, and save into the folder chosen. An update keeps the login where it is.

#### Scenario: Pick a folder
- **GIVEN** a held new login and a folder Work
- **WHEN** the user saves it into Work
- **THEN** the server receives it with that folder
- @e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts 'checks the press with the host, then encrypts and saves under the host, origin, login type and folder, syncs and closes the bar after three seconds' (the POST body carries folderId f1, the Work folder of the bar's folder list) (vitest, run green locally, mutation caught)
