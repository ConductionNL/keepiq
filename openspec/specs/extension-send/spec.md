# extension-send Specification

## Purpose
Sends from the browser extension: text or a username and password shared through an expiring link, encrypted in the extension.

## Requirements

### Requirement: Create a send from the popup
The popup MUST offer a Send tab to create a send from text, or from a username and password whose body is exactly `Username: <username>` newline `Password: <password>`, also prefilled from an open item. The user MUST choose how often it can be opened (1 to 100) and when it expires (1 hour, 1 day, 2, 3, 7 or 30 days, or Custom: 1 to 720 hours). The payload MUST be encrypted in the extension with a fresh key that rides only the link's fragment, and the link MUST be shown once.

#### Scenario: Send a login from an item
- **GIVEN** an open item
- **WHEN** the user chooses Send, picks 3 days and creates the link
- **THEN** the request carries `payloadType` `credential` and `ttlSeconds` 259200 and no plaintext
- **AND** the link's fragment holds the key
- @e2e exclude covered by browser-extension/src/send/handlers.test.ts::sends a login picked for 3 days as a credential of 259200 seconds, only as ciphertext, with the key in the fragment and browser-extension/entrypoints/popup/views/send/NewSend.test.tsx::opens the form on the Send tab with the login filled in (extension vitest, run with npm test in browser-extension)

#### Scenario: Custom expiry above the cap
- **GIVEN** the user picks Custom and enters 721 hours
- **WHEN** they create the link
- **THEN** the send is refused with "At most 720 hours (30 days)"
- @e2e exclude covered by browser-extension/entrypoints/popup/views/send/NewSend.test.tsx::checks max views and custom hours (721 hours shows "At most 720 hours (30 days)" and disables Create) and browser-extension/src/send/expiry.test.ts::refuses custom without a valid hour count (extension vitest, run with npm test in browser-extension)

### Requirement: List and end my sends
The Send tab MUST list the account's sends as "Text send" or "Credential send" with their creation date and time and how often they were opened, and MUST let the user end a send.

#### Scenario: End a send
- **GIVEN** the Send tab lists a send
- **WHEN** the user chooses End
- **THEN** the send ends and the link no longer opens
- @e2e exclude covered by browser-extension/src/send/handlers.test.ts::revokes the send and ::takes a send that is already gone as removed (extension vitest, run with npm test in browser-extension)

### Requirement: Password-protected sends
The Send form MUST offer an optional password. With one, the content key MUST be wrapped under an Argon2id key derived from the password in the extension, as the web app does; the server receives the wrapped key and the salt, never the password, and the link carries no key. The list MUST offer Copy link only for sends made while the popup is open.

#### Scenario: Send with a password
- **GIVEN** a text and a password in the Send form
- **WHEN** the user creates the link
- **THEN** the link has no key, the request carries a wrapped key and a salt but no password
- **AND** the recipient opens the send by entering the password
- @e2e exclude covered by browser-extension/src/send/handlers.test.ts::wraps the key under the send password and hands back a link without one and browser-extension/src/send/link.test.ts::carries no key for a password send (extension vitest, run with npm test in browser-extension)
