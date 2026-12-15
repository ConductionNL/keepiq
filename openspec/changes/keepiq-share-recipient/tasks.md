# Tasks: keepiq-share-recipient

## 1. Backend
- [x] 1.1 Plain-text metadata on a link share (recipient name, recipient e-mail, environment, note; label and type from the item version). Migration and entity. Verify: mapper PHPUnit.
- [x] 1.2 The public `about` answer (`GET /api/v1/public/link-shares/{token}/about`, its own route because `show` counts a use) carries the metadata of REQ-KSR-002 and never a value; dead tokens stay the generic 404. Verify: controller PHPUnit for live, expired, used, revoked and unknown tokens.
- [x] 1.3 `attemptsLeft` in the serve answer and on the page after a wrong passphrase (REQ-KSR-003). Verify: service PHPUnit; vitest for the message.
- [x] 1.4 The share mail (REQ-KSR-001, REQ-KSR-005): `IEMailTemplate`, verified sender, Reply-To, footer from app config. Verify: PHPUnit on the rendered template: no secret, no passphrase, footer lines from config only.

## 2. Frontend
- [ ] 2.1 `LinkShareAccess.vue` per CnKqLinkOpen and CnKqLinkPassphraseWrong, with phone layout (CnKqLinkOpenPhone). Verify: vitest; render against the boards. Steps bar (read, show, confirm), the 720px phone layout, the band and the three trust cards (safe, genuine with this page's origin, help naming the sender) done; vitest. Their 12 strings are in every locale (`npm run test:l10n` full parity, `check:l10n-js` OK).
- [ ] 2.2 One reveal component shared with the portal handover (CnKqLinkReveal, CnKqLinkRevealPhone, Components block 17). Verify: vitest for copy, countdown, hide and confirm. `src/components/SecretReveal.vue` done and used by the link page: field rows with show/copy, 60 s countdown (then hidden for good), 'Hide now', the confirm checkbox gating 'I have saved it'; 4 strings in every locale; vitest SecretReveal 4/4. Left: use it in the portal handover view. Blocked for the portal: the portal-side reveal block is portal-handover task 4.1 (endpoint-read collection, one-time reveal block in portaliq), which is not built yet; keepiq has no portal reveal view to put it in.
- [ ] 2.3 The confirmed state through `/confirm`, done page (CnKqLinkDone), generic gone page (CnKqLinkExpired). Gone page done (three reasons, never which one); done page done ("I have saved it" drops the value and passphrase, shows when it was shown and confirmed; vitest). Playwright not run: no dev stack in the cloud sandbox. Verify: vitest; Playwright on a dev stack.
- [x] 2.4 Strings in en and nl, Conduction voice. Verify: `npm run test:l10n`, `npm run check:l10n-js`. nl read through (cc-7, 15 Dec): 'Access for you' was 'Toegangsgegeven voor jou', now 'Toegang voor jou'; the rest reads correctly. test:l10n full parity OK, check:l10n-js OK.

## 3. Close out
- [ ] 3.1 Hydra gates on the diff (modal isolation, route auth, no admin IDOR on any new endpoint), `composer check:strict`, `npm run lint`, `npm run stylelint`.
- [ ] 3.2 Merge the delta into `openspec/specs/link-sharing/spec.md` and archive the change. Verify: `openspec validate --strict`.
