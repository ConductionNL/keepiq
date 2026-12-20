# extension-save-prompt-details Specification

## Purpose
The finer behaviour of the extension's save prompt: which login to update, an update after a redirect, and a save that confirms.

## Requirements

### Requirement: Update the one login that is meant
A submitted login MUST be offered as an update only when exactly one saved login for the site has its username and another password. When several do, which one is meant cannot be told, so no update MUST be offered; the submission is offered as a new login instead. An update MUST read the saved login again first and change its password only; name, address and username stay. When the login is gone by then, the capture MUST be saved as a new login instead.

#### Scenario: One or several
@e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts::offers to update the one item with this username, naming the item and its username and ::offers a new login when several items hold the username, since which one changed is unknown (extension vitest, run with npm test in browser-extension)
- **GIVEN** one saved login with the username, or two
- **WHEN** a new password is submitted
- **THEN** the one is offered for update, and with two no update is offered, only a new login

#### Scenario: Update or gone
- **GIVEN** an update offer
- **WHEN** the user takes it, and the login still exists or was deleted meanwhile
- **THEN** only the password and suite change, or a new login is saved
- @e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts::re-fetches the item and saves a share-save patch of only key, beside baseUpdatedAt, then closes the bar after three seconds and ::turns into a new login when the item was deleted meanwhile, which Save then adds without another state (extension vitest, run with npm test in browser-extension)

### Requirement: The offer follows the site, not the page
A login form often redirects after submit. The next page of the same site (same registrable domain) in that tab MUST show the waiting offer again, in the top frame only. A page on another site MUST drop it.

#### Scenario: Redirect
- **GIVEN** a login submitted on login.new.example
- **WHEN** the tab lands on app.new.example, or on another site
- **THEN** the bar shows the offer again, or the offer is gone
- @e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts::shows the bar once on the final page of a redirect chain within the site and ::drops the capture instead of showing it on a tab now on another site (extension vitest, run with npm test in browser-extension)

### Requirement: A save that confirms
A new login MUST be saved with the login type. After a save or update the extension MUST sync, so the vault shows it at once, and the bar in the page MUST say "Login saved to Keepiq.", "Password updated in Keepiq." or why it could not save.

#### Scenario: Saved
- **GIVEN** a save from the bar
- **WHEN** it completes or fails
- **THEN** the bar says which, and the vault syncs
- @e2e exclude covered by browser-extension/entrypoints/notification/bar.test.ts::reads Login saved without the question or buttons, and asks for nothing more and ::puts the error in the question's place, keeps the question as the button's description, and keeps Save, and browser-extension/src/autofill/capture-queue.test.ts::checks the press with the host, then encrypts and saves under the host, origin, login type and folder, syncs and closes the bar after three seconds (extension vitest, run with npm test in browser-extension)
