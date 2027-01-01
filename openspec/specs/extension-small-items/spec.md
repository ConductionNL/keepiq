# extension-small-items Specification

## Purpose
Smaller behaviour of the extension: match order, new item defaults, form checks, offline folders and keeping the popup's place.

## Requirements

### Requirement: Suggestions by last use
Among logins that match a site equally well, the one used last MUST come first.

#### Scenario: Two equal matches
@e2e exclude covered by browser-extension/src/autofill/matcher.test.ts::sorts by last used, newest first, then by name (extension vitest, run with npm test in browser-extension)
- **GIVEN** three logins for example.com, two used at different times and one never
- **WHEN** the popup asks for logins for the site
- **THEN** the one used last comes first and the unused one last

### Requirement: A form that starts and checks sensibly
A new item MUST start with the address of the site the popup is on (its origin, for an http or https page), and leaving it untouched MUST not ask about unsaved changes. Saving an authenticator item MUST refuse a secret the code generator cannot read: "This is not a valid authenticator secret".

#### Scenario: New item on a site
- **GIVEN** the popup over https://example.com/login?next=/home
- **WHEN** the user starts a new item and cancels it
- **THEN** its address was https://example.com, and nothing asked first
- @e2e exclude covered by browser-extension/entrypoints/popup/views/ItemForm.test.tsx 'starts on the site's origin without its path or query, and cancelling it untouched asks nothing' (vitest, run green locally, mutation caught)

#### Scenario: A bad authenticator secret
@e2e exclude covered by browser-extension/src/vault/fields.test.ts::refuses an invalid authenticator secret (extension vitest, run with npm test in browser-extension)
- **GIVEN** an authenticator item
- **WHEN** its secret is not base32 or an otpauth address
- **THEN** the form refuses it

### Requirement: The popup keeps its place
Going back from an item MUST return to the same place in the list. The popup MUST remember its last tab in local storage where the browser has no session storage, and the worker MUST clear it there too on lock. Folder changes MUST be off while the server cannot be reached, with "You are offline. Changes need a connection to Keepiq." A blocked item MAY still go to the trash: it can be the only way to clear out an item of a revoked suite.

#### Scenario: Back to the list
- **GIVEN** the list scrolled down
- **WHEN** the user opens an item and goes back
- **THEN** the list is where it was
- @e2e exclude covered by browser-extension/entrypoints/popup/views/shellHooks.test.tsx 'opens a page at the top and brings the list back to where it was left' (the list's scroll position is saved on leaving and restored on return) (vitest, run green locally)

#### Scenario: No session storage
- **GIVEN** a browser without session storage
- **WHEN** the popup closes on Generator and opens again
- **THEN** it opens on Generator
- @e2e exclude covered by browser-extension/src/background/requests.test.ts::keeps the last tab in the worker where the browser has no session storage (the tab is remembered and forgotten on lock with `storage.session` removed) (extension vitest, run with npm test in browser-extension)

#### Scenario: Offline folders, blocked items
- **GIVEN** no server, or a blocked item
- **WHEN** the user opens the folder manager, or the item
- **THEN** every folder change is off with the offline note; the blocked item cannot be edited but can be deleted
- @e2e exclude covered by browser-extension/entrypoints/popup/views/settings/Settings.test.tsx::disables every change while offline but still shows the tree and browser-extension/entrypoints/popup/views/ItemDetail.test.tsx::offers no edit and says why, while Delete stays (extension vitest, run with npm test in browser-extension)
