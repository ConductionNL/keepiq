# extension-send-details Specification

## Purpose
The finer behaviour of sends in the extension: offline, progress, what each send is, and what went wrong.

## Requirements

### Requirement: No send while offline
When the server cannot be reached, the Send tab MUST say "You are offline. A send needs a connection to Keepiq." and MUST NOT let the user create a send. A send that fails for want of a connection MUST say the same.

#### Scenario: Offline
- **GIVEN** an account whose last sync found no server
- **WHEN** the Send tab opens
- **THEN** it shows the offline note and Create link is off
- @e2e exclude covered by browser-extension/entrypoints/popup/views/send/NewSend.test.tsx::disables Create while offline, and says why (extension vitest, run with npm test in browser-extension)

### Requirement: Say what a send is and what went wrong
Each send in the list MUST show its kind and time, how often it was opened of how often it may be, when it expires, and whether it has a password. A list that fails to load MUST offer to try again. Ending a send MUST ask first; a send that is already gone counts as ended. A refused send MUST show the server's own message when it gives one. While Argon2id protects a send with its password, the tab MUST say so and allow one press; a browser that cannot run Argon2id MUST say it cannot protect a send with a password. Send MUST be offered on a login only.

#### Scenario: The list
- **GIVEN** a text send opened once of twice, expiring in three hours, with a password
- **WHEN** the Send tab lists it
- **THEN** it reads "1 of 2 opened, expires in 3 hours, password", and End asks first
- @e2e exclude covered in part by browser-extension/entrypoints/popup/views/send/SendList.test.tsx::lists the server's sends in its order, for the shown account (each row shows its kind, how many views are left, whether it never expires or expired, and a Password mark) and ::removes a send after the confirm, and says so (removing asks first) (extension vitest, run with npm test in browser-extension). The words differ from this scenario: the row reads "2 of 5 views left", not "1 of 2 opened", and the button is Remove, not End. No test covers an expiry in hours. The scenario or the list needs to change.

#### Scenario: Errors
- **GIVEN** a server that refuses a send with a message, a send already gone, or a browser without WebAssembly
- **WHEN** the user creates, ends or protects a send
- **THEN** the message is the server's, ending succeeds, or the user is told a password cannot be used
- @e2e exclude covered in part by browser-extension/src/send/handlers.test.ts::takes a send that is already gone as removed (ending a send the server no longer has succeeds) and ::refuses a password send whose Argon2id fails, without a request or clearing the offline flag (a browser without WebAssembly gets `argon2_unavailable`) (extension vitest, run with npm test in browser-extension). That the message is the server's own is not tested and is not what the worker does: handlers.test.ts::words a server refusal as a code, never with the server's text asserts a code, so this clause of the scenario needs a decision on which is right.

#### Scenario: Logins only
- **GIVEN** a note and a login
- **WHEN** each is opened
- **THEN** only the login offers Send
- @e2e exclude covered by browser-extension/entrypoints/popup/components/ItemCard.test.tsx::offers Send for logins only (extension vitest, run with npm test in browser-extension)
