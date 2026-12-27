# extension-list-and-settings Specification

## Purpose
What the Vault list says and offers, and the extension's browser-wide settings.

## Requirements

### Requirement: A list that says what it shows
The Vault tab MUST say what the list shows: "Loading your vault…" until the first list arrives, "Your vault is empty. Add an item with New." for an empty vault, "Nothing matches." with a Clear filters button when the filters leave nothing, and that every item is blocked when none can be opened here. Each card MUST show the item's name, its type and its site, a blocked mark where it applies, Copy for the password of a login, and Open for a web address. The folder filter MUST offer "No folder". Items with the same name MUST keep a fixed order.

#### Scenario: Cards
- **GIVEN** a login for https://example.com
- **WHEN** the Vault tab lists it
- **THEN** its card reads "login · example.com", Copy copies the password for the worker to clear, and Open opens the site
- @e2e exclude covered in part by browser-extension/entrypoints/popup/views/VaultList.test.tsx 'copies the password, toasts and tells the background' (Copy), 'launches with https added and hides Launch without a url' and 'never launches a non-web url' (Open) and 'shows the decrypted login, decrypting only rows that have one' (the card names the type); the card shows the decrypted username under the name, not the "login · example.com" line the spec quotes, so that line stays untested until the spec or the card changes (vitest, run green locally)

#### Scenario: Empty and no match
- **GIVEN** an empty vault, or a search that matches nothing
- **WHEN** the Vault tab shows
- **THEN** it says so, and Clear filters brings the items back
- @e2e exclude covered by browser-extension/entrypoints/popup/views/VaultList.test.tsx 'links to the web app from an empty vault' (the empty vault says so) and 'says nothing matches a search, and Clear filters brings the items back' (vitest, run green locally, mutation caught)

### Requirement: Settings for autofill, new items and appearance
Settings MUST be grouped: this account, autofill, new items, appearance, Keepiq on the web, and about. The browser-wide settings MUST cover: offer to save new logins, offer to update a changed password, suggest a strong password in sign-up fields, the type of a new item, and the theme (the system's, light or dark). A switched-off offer MUST not be shown, and a page MUST get no password suggestion when that is off. The theme MUST apply as the popup opens. Keepiq on the web MUST say that import and export, notifications and the master password are managed in Keepiq on Nextcloud, with a way to open it. About MUST name the extension's version and the server's, and open the third-party notices. Two quick changes MUST both be kept.

#### Scenario: Offers off
- **GIVEN** the save offer and suggestions switched off
- **WHEN** a new login is submitted, and a page asks whether to suggest
- **THEN** no save is offered, and the page is told not to suggest
- @e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts 'drops a new login while "Ask to add login" is off' (no save is offered) and browser-extension/src/autofill/inline-session.new-password.test.ts 'offers no strong password while inline suggestions are off, and offers one again once they are on' (no suggestion) (vitest, run green locally, mutation caught)

#### Scenario: Type, theme, About
- **GIVEN** Settings
- **WHEN** the user picks note as the type of a new item and the dark theme, quickly one after the other
- **THEN** both are kept, the popup reopens dark, New starts as a note, and About names both versions
- @e2e exclude covered by browser-extension/entrypoints/popup/views/settings/Settings.test.tsx 'keeps a note type and the dark theme chosen in quick succession, and About names both versions' (vitest, run green locally, mutation caught)
