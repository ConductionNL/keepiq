# Tasks: keepiq-share-recipient

## 1. Backend
- [x] 1.1 Plain-text metadata on a link share (recipient name, recipient e-mail, environment, note; label and type from the item version). Migration and entity. Verify: mapper PHPUnit.
- [x] 1.2 The public `about` answer (`GET /api/v1/public/link-shares/{token}/about`, its own route because `show` counts a use) carries the metadata of REQ-KSR-002 and never a value; dead tokens stay the generic 404. Verify: controller PHPUnit for live, expired, used, revoked and unknown tokens.
- [x] 1.3 `attemptsLeft` in the serve answer and on the page after a wrong passphrase (REQ-KSR-003). Verify: service PHPUnit; vitest for the message.
- [x] 1.4 The share mail (REQ-KSR-001, REQ-KSR-005): `IEMailTemplate`, verified sender, Reply-To, footer from app config. Verify: PHPUnit on the rendered template: no secret, no passphrase, footer lines from config only.

## 2. Frontend
- [ ] 2.1 `LinkShareAccess.vue` per CnKqLinkOpen and CnKqLinkPassphraseWrong, with phone layout (CnKqLinkOpenPhone). Verify: vitest; render against the boards. Steps bar (read, show, confirm), the 720px phone layout, the band and the three trust cards (safe, genuine with this page's origin, help naming the sender) done; vitest. The 12 new strings are in en and nl only: the other locales still need them before `npm run test:l10n` is green.
- [ ] 2.2 One reveal component shared with the portal handover (CnKqLinkReveal, CnKqLinkRevealPhone, Components block 17). Verify: vitest for copy, countdown, hide and confirm.
- [ ] 2.3 The confirmed state through `/confirm`, done page (CnKqLinkDone), generic gone page (CnKqLinkExpired). Gone page done (three reasons, never which one); done page done ("I have saved it" drops the value and passphrase, shows when it was shown and confirmed; vitest). Playwright not run: no dev stack in the cloud sandbox. Verify: vitest; Playwright on a dev stack.
- [ ] 2.4 Strings in en and nl, Conduction voice. Verify: `npm run test:l10n`, `npm run check:l10n-js`.

## 3. Close out
- [ ] 3.1 Hydra gates on the diff (modal isolation, route auth, no admin IDOR on any new endpoint), `composer check:strict`, `npm run lint`, `npm run stylelint`.
- [ ] 3.2 Merge the delta into `openspec/specs/link-sharing/spec.md` and archive the change. Verify: `openspec validate --strict`.
