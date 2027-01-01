# extension-baseline Specification

## Purpose
Decisions the browser extension already made, recorded: who may reach the vault, where network calls run, what stays out of storage, and the lock and match rules.

## Requirements

### Requirement: Only the extension's own pages reach the vault
The worker MUST answer vault, account and unlock messages only from the extension's own pages: the popup, the unlock window and the popped-out popup, each as the top frame of its tab. A content script MUST reach only the messages a web page needs (capture, the save offer, passkey requests). A message from another extension MUST be refused.

#### Scenario: A web page asks for the vault
@e2e exclude covered by browser-extension/src/background/background.test.ts::ignores account messages from a content script (a content script and another extension) and ::answers the popup in a pop-out window, with the full sender table in browser-extension/src/background/sender.test.ts (extension vitest, run with npm test in browser-extension)
- **GIVEN** a paired and unlocked account
- **WHEN** a content script or another extension sends a vault message
- **THEN** the worker refuses it and makes no request

### Requirement: Network requests run in the worker only
Only the worker MAY talk to the Keepiq server. The popup, the unlock window and the content scripts MUST NOT make network requests, and MUST NOT import the API client.

#### Scenario: Page code has no network calls
@e2e exclude covered by browser-extension/src/baseline.test.ts::makes network requests from the worker only (extension vitest, run with npm test in browser-extension)
- **GIVEN** the extension's popup, unlock and content-script sources
- **WHEN** they are scanned
- **THEN** none calls fetch, XMLHttpRequest or sendBeacon, and none imports the API client

### Requirement: A send leaves nothing behind
Creating a send MUST NOT write its content, its key or its link to extension storage. Only ciphertext reaches the server.

#### Scenario: After a send
- **GIVEN** an unlocked account
- **WHEN** a text send is created
- **THEN** neither its text nor its key appears in local or session storage
- @e2e exclude covered by browser-extension/src/send/handlers.test.ts 'keeps nothing about the send in either storage area' (and its password-send twin) (vitest, run green locally, mutation caught)

### Requirement: Disconnecting revokes the app password
Disconnecting an account MUST delete its app password in Nextcloud with that same credential, and MUST remove the account's local data.

#### Scenario: Disconnect
- **GIVEN** a paired account
- **WHEN** the user disconnects it
- **THEN** the app password is deleted in Nextcloud and the pairing is gone
- @e2e exclude covered by browser-extension/src/background/router.test.ts 'deletes the app password in Nextcloud on Log out, of that account only' (the DELETE of that account's app password is sent, the account is gone, the other stays) (vitest, run green locally)

### Requirement: One account per user and server
The extension MUST refuse to pair the same user on the same server twice, whatever trailing slash the address has.

#### Scenario: Pair again
- **GIVEN** a paired account
- **WHEN** the same user pairs the same server again
- **THEN** the extension says "This account is already added."
- @e2e exclude covered by browser-extension/src/background/router.test.ts 'rejects a duplicate' and 'rejects the same user on the same server whatever trailing slash the address has', and browser-extension/entrypoints/popup/errors.test.ts (the duplicate code maps to errors.duplicate) (vitest, run green locally, mutation caught)

### Requirement: An idle lock locks and never logs out
The idle delay MUST be one of 1, 5, 15, 30, 60 or 240 minutes, capped by the organisation's maximum. Immediately, Never and a custom delay are not offered: Never would outlive any organisation maximum, and the popup closes on every click, so Immediately would lock on each use. A system lock MUST lock every account. Locking MUST keep the pairing; only a revoked app password logs an account out.

#### Scenario: Idle and system lock
- **GIVEN** two unlocked accounts
- **WHEN** one account's timer expires, and later the system locks
- **THEN** only that account locks first, then both, and both stay paired
- @e2e exclude covered by browser-extension/src/vault/timeout.test.ts::locks the account on a timer first, then the one on system lock, and keeps both paired (extension vitest, run with npm test in browser-extension)

### Requirement: Autofill matches by the account's rule and ranks by fit
Autofill MUST match a login to a page by the URI match rule chosen for the paired account (base domain, host, starts with, exact, regular expression, or never), applied to each of the login's addresses, as implemented in `browser-extension/src/autofill/matcher.ts`. There are no per-item match rules. It MUST rank the matches by fit: a login with an address on the exact host first, then one whose address matches under the rule, then a login without any address whose name contains the page's domain label. Within one rank it MUST put the most recently used first, then sort by name. A lower rank is never lifted above a higher one by recent use.

#### Scenario: Ranking
- **GIVEN** logins for the exact host, the same site and a name match
- **WHEN** the popup asks for matches
- **THEN** they come back in that order
@e2e exclude covered by browser-extension/src/autofill/matcher.test.ts::ranks the exact host, then the same site, then a name match (extension vitest, run with npm test in browser-extension)

#### Scenario: Recent use orders a rank, not the ranks
- **GIVEN** a login for the exact host and two logins for the same site, one of them used more recently
- **WHEN** the popup asks for matches
- **THEN** the exact-host login comes first, then the recently used site login, then the other
@e2e exclude covered by browser-extension/src/autofill/matcher.test.ts::keeps last used first within a rank, without lifting a lower rank above a higher one (extension vitest, run with npm test in browser-extension)

#### Scenario: The account's rule decides whether a login matches
- **GIVEN** an account whose match rule is Host, and a login with the URL `https://example.test/`
- **WHEN** the page is `https://www.example.test/`
- **THEN** the login does not match
@e2e exclude covered by browser-extension/src/autofill/matcher.test.ts::does not match another subdomain (extension vitest, run with npm test in browser-extension)

### Requirement: No site icons are fetched
The extension MUST NOT fetch favicons or other site icons, from the sites or from an icon service. Either would tell a third party which sites the user has accounts on.

#### Scenario: No icon requests
@e2e exclude covered by browser-extension/src/baseline.test.ts::fetches no site icons (extension vitest, run with npm test in browser-extension)
- **GIVEN** the extension's sources
- **WHEN** they are scanned
- **THEN** none loads a favicon or an image from a site
