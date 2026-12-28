# extension-fill-and-capture Specification

## Purpose
Where a fill goes and what a submitted login is trusted for: frames on the matched site, blocked rows, http pages and the save prompt per tab.

## Requirements

### Requirement: A fill reaches only frames on the matched site
Each content script MUST tell the worker when its frame loads. The worker MUST record the frame's host from the browser's sender record, never from the page's message, whatever order the frames report in, and MUST forget a tab's frames when the tab starts loading a new page. A fill and a one-time code MUST be sent only to the frames of the tab whose recorded host is the matched host. Without a record (the worker restarted), only the top frame receives it, after the worker has checked that the tab is on the matched site. Each frame still checks its own host before it fills.

#### Scenario: A page with frames of several sites
- **GIVEN** a tab on example.com with an advert frame, a frame of another site that claims example.com, and a second example.com frame
- **WHEN** the user fills a login for example.com
- **THEN** only the top frame and the second example.com frame receive it
- @e2e exclude covered by browser-extension/src/autofill/fill.test.ts 'fills only the top frame and the second same-site frame of a page with an advert and a frame claiming the site' (only frames 0 and 4 receive fill.execute) (vitest, run green locally, mutation caught)

### Requirement: Blocked items are never offered
The worker MUST leave out a row the server marks blocked (its key cannot be used here) from the logins it offers for a site, online as well as offline. The server already sends such a row without ciphertext.

#### Scenario: The server returns a blocked row
- **GIVEN** a site match that includes a blocked row
- **WHEN** the popup asks for logins for the site
- **THEN** the blocked row is not among them
- @e2e exclude covered by browser-extension/src/autofill/matcher.test.ts::candidatesFor leaves out blocked rows (extension vitest, run with npm test in browser-extension)

### Requirement: Ask before filling an https login into an http page
When a login was saved for an https address and the page is plain http, the worker MUST NOT fill until the user confirms in the popup. The popup MUST say the page is not secure and that anyone on the network could read what is filled in. Nothing fills when the user declines.

#### Scenario: An http page
- **GIVEN** a login saved for https://example.com and a tab on http://example.com
- **WHEN** the user picks it
- **THEN** the popup asks first, and fills only on yes
- @e2e exclude covered by browser-extension/entrypoints/popup/views/VaultList.test.tsx::on an insecure page: asks first, with focus on Cancel, and declining sends nothing more, and ::asks with the plain insecure text for a login saved with http, and fills once confirmed (extension vitest, run green with npx vitest run in browser-extension)

### Requirement: The save prompt trusts the browser, not the page
A submitted login MUST be held for the tab it was submitted in, with its site taken from the browser's sender record, never from the page's message. It MUST expire after five minutes and be dropped when its tab closes or its account locks. The popup's prompt and the in-page decision MUST act only on the capture of their own tab. The popup MUST NOT receive the captured password, and saving MUST store what the browser saw submitted, whatever the popup sends.

#### Scenario: A page lies about its site

@e2e exclude Covered by browser-extension/src/autofill/capture-queue.test.ts::keeps a new login and shows the save bar in the top frame only, with a fresh 128-bit key (the held site is the host of the submitting frame, and the capture.submitted message carries no site a page could set) and ::never gives the bar or the content script the password, and keeps it out of storage (the popup and the bar see no password) (vitest).
- **GIVEN** a page on evil.example that reports bank.example
- **WHEN** a login is submitted there
- **THEN** the capture is held for evil.example and the popup sees no password

#### Scenario: Tabs and time
- **GIVEN** a login submitted in one tab
- **WHEN** the popup opens over another tab, five minutes pass, or the tab closes
- **THEN** no capture is offered
- @e2e exclude covered by browser-extension/src/autofill/capture-queue.test.ts 'answers nothing for the key of another tab' (another tab), 'expires after five minutes, hiding the bar and forgetting the credential' (five minutes) and 'drops the capture when the tab closes' (tab close) (vitest, run green locally, mutation caught)

#### Scenario: Saving

@e2e exclude Covered by browser-extension/src/autofill/capture-queue.test.ts::saves from it (a held capture is saved, and the stored key decrypts to the captured password) and browser-extension/src/autofill/capture-queue.test.ts::saves nothing once the capture has expired, writing nothing (a save without a held capture writes nothing), while browser-extension/src/background/background.test.ts::ignores a forged capture.save from page context, writing nothing shows that no other sender can save a held capture. The save message carries no password, so the popup cannot send one of its own (vitest).
- **GIVEN** a held capture, or none
- **WHEN** the popup asks to save with a password of its own
- **THEN** the held capture is saved under its own site, and without one nothing is saved
