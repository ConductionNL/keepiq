# Clients save prompt Specification

**Status**: done

**OpenSpec changes:**
- [clients-extension-save-prompt-and-passkey-origin](../../changes/archive/2026-09-30-clients-extension-save-prompt-and-passkey-origin/) _(archived 2026-09-30)_

## Purpose
After a login form is submitted the browser extension offers, in the page and at once, to save the login or to update the saved one whose password changed. Parity row clients-03.

## Requirements

### Requirement: Save or update prompt

After a login form is submitted, the extension MUST show a prompt on the page offering to save the login. When a saved login exists for the same origin and username with a different password, the prompt MUST offer Update and MUST update that secret instead of creating a new one. The prompt MUST NOT appear for a submit that matches an existing saved password, and MUST NOT be readable by page scripts.

#### Scenario: A new login is offered


- **GIVEN** a user logged in to the extension who submits a login form on a site with no saved login
- **WHEN** the page reloads after the submit
- **THEN** a prompt offers Save, and Save creates one secret
- @e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts 'keeps a new login and shows the save bar in the top frame only, with a fresh 128-bit key' (the bar opens in add mode) and 'saves from it' (Save posts one secret whose key decrypts to the submitted password) (vitest, run green locally, mutation caught)

#### Scenario: A changed password is offered as an update


- **GIVEN** a saved login for the same site and username
- **WHEN** the user submits a different password
- **THEN** the prompt offers Update and choosing it changes that secret without creating a duplicate
- @e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts 'offers to update the one item with this username, naming the item and its username' (update mode) and, in the update block, 're-fetches the item and saves a share-save patch of only key' (one PUT share-save, no POST) (vitest, run green locally, mutation caught)

#### Scenario: An unchanged login is not offered


- **GIVEN** a saved login
- **WHEN** the user submits the same password
- **THEN** no prompt appears
- @e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts 'shows nothing for a username already saved with this password' (vitest, run green locally, mutation caught)
