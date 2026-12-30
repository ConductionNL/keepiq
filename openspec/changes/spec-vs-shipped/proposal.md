# The extension and mobile specs say what shipped

Some requirements of the extension and mobile specs described behaviour the code does not have. The code is right in every case, so the specs change, not the code.

## What changes

- extension-totp-autofill: the four one-shot code scenarios already link to their vitest tests on main; nothing more to change.
- extension-store-release: the requirements whose job, check or page does not exist (tag publish, signed Firefox follow-up, two-builds-match, unused-permission test, old-server popup message, Chrome policy docs) are marked planned. The ones that exist (read-only pull request workflow, both targets built and the Firefox package loaded, privacy policy, `serverVersion` on pairing) are linked to what covers them.
- mobile-pwa: the spec says the offline app-shell service worker that `App.vue` registers belongs to `offline-readonly-cache`.
- extension-baseline: "One match rule" becomes the account's URI match rule of `matcher.ts` with ranking by exact host, same site, name, then last used and name.

No behaviour changes. The race fixes of the one-shot code intent stay with #2734 and #2735.

Refs ConductionNL/keepiq#2683
