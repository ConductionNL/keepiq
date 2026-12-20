# Clients passkey origin Specification

**Status**: done

**OpenSpec changes:**
- [clients-extension-save-prompt-and-passkey-origin](../../changes/archive/2026-09-30-clients-extension-save-prompt-and-passkey-origin/) _(archived 2026-09-30)_

## Purpose
A passkey request in the browser extension is bound to the origin the browser reports for the requesting frame, and its relying party id must belong to that origin. Parity row clients-05.

## Requirements

### Requirement: Passkey origin binding

The extension MUST take the origin of a passkey request from the browser's record of the requesting frame (the runtime message sender), never from the page's own message, and MUST refuse a request whose relying party id is not equal to, or a registrable suffix of, that origin's host. The `clientDataJSON` origin MUST be that derived origin.

#### Scenario: A page asks for another site's rpId


- **GIVEN** a page on evil.example calling navigator.credentials.get with rpId bank.example
- **WHEN** the request reaches the extension
- **THEN** the extension refuses and no assertion is created
- @e2e exclude covered by browser-extension/src/passkey/request.test.ts::on https://evil.example/ asking RP ID "bank.example" (falls back to the browser with rp_id, so no assertion is created) (extension vitest, run with npm test in browser-extension)

#### Scenario: A page uses its own rpId


- **GIVEN** a page on login.bank.example with rpId bank.example
- **WHEN** the user consents
- **THEN** the assertion is created and its client data origin is https://login.bank.example
- @e2e exclude covered by browser-extension/src/passkey/request.test.ts::lets login.bank.example use bank.example, with its own origin in the client data (extension vitest, run with npm test in browser-extension)
