# Tasks: keepiq-share-sender

Branch `feature/keepiq-share-sender`, built on `feat/keepiq-share-recipient` (merged in, never rebased) because the opened and confirmed states come from there.

## 1. Backend
- [x] 1.1 Share fields: how the passphrase is passed on, expiry choice; app config keys of design D4. Verify: mapper and config PHPUnit. (Done: `LinkShareSenderSettings` + test; `passphrase_delivery` column (Version001027), `LinkShare::passphraseDelivery` and `PASSPHRASE_DELIVERIES` + migration test.) The create endpoint now takes `passphraseDelivery` (validated in `NewLinkShare::assertValid`, kept on the row; empty means not said) and `expiry` (`24h`/`7d`/`30d` from `LinkShareSenderSettings::EXPIRY_HOURS`, counted from now; an explicit `expiresAt` wins; an unknown choice is a 400). `NewLinkShareTest`, `LinkShareControllerTest::testCreateMapsTheExpiryChoiceAndPassesThePassphraseDelivery`.
- [ ] 1.2 The status read for an item's link shares (REQ-KSS-003), derived per design D2, for a user who may share the item only. Verify: controller PHPUnit incl. another user's item (no IDOR).
- [ ] 1.3 Resend, revoke (existing `linkShare#destroy`), remind (`HandoverReminders`) and the "read out by phone" audit entry (REQ-KSS-004). Verify: service PHPUnit.
- [ ] 1.4 The reminder job after the configured delay (REQ-KSS-005). Verify: job PHPUnit with a fixed clock.

## 2. Frontend
- [ ] 2.1 `src/dialogs/ShareLinkDialog.vue` per CnKqShareCreate: contact picker (pipelinq optional), environment (stackiq optional), fields, expiry, generated passphrase and how it is passed on, note, live preview (REQ-KSS-001, REQ-KSS-002, REQ-KSS-006). Verify: vitest.
- [ ] 2.2 The "Delen" tab per CnKqShareSent: list, status chain, actions, log panel (REQ-KSS-003, REQ-KSS-004). Verify: vitest.
- [ ] 2.3 Strings in en and nl, Conduction voice. Verify: `npm run test:l10n`.

## 3. Close out
- [ ] 3.1 Hydra gates on the diff (modal isolation, route auth, no admin IDOR), `composer check:strict`, `npm run lint`, `npm run stylelint`.
- [ ] 3.2 Merge the delta into `openspec/specs/link-sharing/spec.md` and archive the change. Verify: `openspec validate --strict`.
