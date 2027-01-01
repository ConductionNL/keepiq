# Integration contract: what portaliq calls and renders

For the portaliq lane. keepiq is the custody leaf: it holds the sealed payloads, the statuses and the log. portaliq authenticates the client, resolves the client organisation on the server, forwards to keepiq and renders. portaliq stores nothing of a handover.

Both portals (mijn-conduction, theme `conduction-new`; mijn-commonground, theme `commonground`) use the same manifest; only the theme and wording differ. On commonground.nu the sender is "het platformteam" and no operator is named.

## 1. Contribution keepiq declares

keepiq ships a `PortalContributionProvider` (audience `client`) with endpoint actions only, no OpenRegister collections, because handover data must not be stored in OpenRegister (integration-boundary).

| Action id | Endpoint | Method | `scopeClaim` | `subjectField` | `fields` | `minTrust` | Sensitive |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `listCredentialHandovers` | `/apps/keepiq/api/portal/handovers` | POST | `clientOrganisation` | none | `environmentRef` | `low` | no |
| `revealCredential` | `/apps/keepiq/api/portal/handovers/reveal` | POST | `clientOrganisation` | none | `itemId` | `substantial` (keepiq may require `high`) | **yes** |
| `credentialLog` | `/apps/keepiq/api/portal/handovers/log` | POST | `clientOrganisation` | none | `itemId` | `low` | no |
| `confirmCredential` | `/apps/keepiq/api/portal/handovers/confirm` | POST | `clientOrganisation` | none | `itemId`, `statement` | as reveal | no |
| `requestCredentialRotation` | `/apps/keepiq/api/portal/rotation-requests` | POST | `clientOrganisation` | none | `itemId`, `reason`, `urgency`, `note`, `notify` (reason and urgency declare their choices as static `optionsProviders`) | as reveal | no |
| `rotateCredential` | `/apps/keepiq/api/portal/rotation-requests` | POST | `clientOrganisation` | none | `itemId` (chosen from the client's handovers), `reason`, `urgency`, `note`, `notify`; a page action, no row | as reveal | no |

The assertion keepiq verifies is the frozen nine claims plus `clientOrganisation`. keepiq takes the subject from `sub`, never from the body. `clientOrganisation` is the pipelinq `client` uuid that portaliq stamps on the portal account of each of that client's contacts (client-organisation-scope D7); both portals share this one client list. A password plus second-step sign-in must reach trust `substantial`, or no client can reveal.

### 1.1 Answers keepiq gives

Recorded with the build (feat/client-credential-handover). Every answer carries `Cache-Control: no-store`, `Referrer-Policy: no-referrer` and a content security policy that allows nothing (`default-src 'none'`). keepiq declares the table above in `lib/Portal/PortalContribution.php`.

| Action | 200 answer |
| --- | --- |
| `listCredentialHandovers` | `{summary: {<status>: count}, results: [row]}`; a row holds `itemId`, `label`, `type`, `fieldLabels`, `status`, `expireReason`, `environmentRef`, `environmentLabel`, `note` (plain text), `sentAt`, `sentByName`, `expiresAt`, `recipients` (names), `revealedByName`, `revealedAt`, `confirmedByName`, `confirmedAt`, `replacedAt`, `confirmationRequired`, `rotationAllowed`, `canReveal`, `canConfirm`, `canRequestRotation` and `rotationRequest` (the open or last request, or null). Never a value, a vault name, a folder, the secret id or the version. |
| `revealCredential` | `{fields: [{label, value}], shownAt, hideAfterSeconds: 60}`, once; also the header `X-Keepiq-Sensitive: 1`. |
| `credentialLog` | `{results: [{event, at, actorKind, actorName, text}]}`, the same lines staff read. |
| `confirmCredential` | `{itemId, status: "confirmed", confirmedByName, confirmedAt}`. `statement` must be `true`. |
| `requestCredentialRotation` | `{requestId, reference, state, deadlineAt, agreementLabel}`; `deadlineAt` is null when no agreement answers. |

Refusals: every failed check answers `404 {"message": "Not found"}` with no further detail; a limit answers `429 {"message": "Too many requests"}`; a form error of an admitted recipient (statement not ticked, unknown reason or urgency) answers `422 {"message": ...}`.

## 2. What portaliq must add (generic, not keepiq-specific)

1. **A collection read through an endpoint action.** A collection may declare `source: {action: <id>}`; portaliq lists its rows by forwarding that action and renders them like any collection (columns, status words, row actions, counters). No OpenRegister read. Row actions on such a collection forward the row id under a declared `rowField`; keepiq proves the row itself.
2. **A one-time reveal block.** For an action marked `sensitive: true`: portaliq relays the answer to the browser without logging the body, without caching it (`Cache-Control: no-store` on the relay), without putting it in any store, draft, local storage or error report. The block shows the fields in a monospace face with a copy button each, counts down from `hideAfterSeconds`, hides on "Verberg nu", on navigation and at zero, drops the values from memory when hidden, and never offers the reveal again for that row.
3. **A sensitive flag on the relay.** The relay path for a sensitive action skips request and response logging, the audit body, and any retry (a retry after a lost answer would burn nothing but must not replay).
4. **A count in a tab label** from the endpoint collection's waiting rows (rows with status `sent`).
5. **A listener for `PortalHandoverNoticeEvent`** that mails the named recipients under their notification preferences: "Er staat iets voor je klaar" with a link to the credentials tab. No item name, no value.
6. **Role resolution**: answer keepiq's `ClientContactsRequestedEvent` with the client's portal accounts and the client administrator role (client-organisation-users).
7. **The client claim**: link a client contact's portal account to its pipelinq `contact` and stamp `claims.clientOrganisation` with that contact's `client` uuid, server-side.

## 3. Pages and blocks (manifest config)

| Page | Board | Blocks |
| --- | --- | --- |
| Environment, tab Toegangsgegevens with a count | conduction/PtEnvironment, commonground/PtEnvironment | tab label with count of waiting items; a credentials card in the side column ("Sleutels en wachtwoorden krijg je alleen hier, nooit per mail of chat."), conduction: a line in the change log |
| Toegangsgegevens list | conduction/PtCredentials, commonground/PtCredentials | three cards (één keer bekijken, wat Conduction / het platform ziet, kwijt of twijfel); the list per item: label, line, type, sent by and when, status, expiry or detail, action; admin account note; "Staat klaar" highlight with the reveal call to action; log (`credentialLog` merged per environment); "Wie mag bekijken" |
| Reveal | conduction/PtCredentialReveal, commonground/PtCredentialReveal | steps Lezen, Tonen, Bevestigen; the staff note; the warning with countdown; the reveal block; "Verberg nu"; the confirm checkbox and "Ik heb het opgeslagen"; "Het lukte niet, help me" opens Rotate with reason `viewed_too_late`; side notes. On an expired item, "Vraag opnieuw aan" also opens Rotate with reason `viewed_too_late` ("Te laat bekeken of verlopen") |
| Done | conduction/PtCredentialDone, commonground/PtCredentialDone | confirmed state with who and when and "Conduction ziet deze twee regels, niets meer"; what happens now; the item log; good to know |
| Rotate | conduction/PtCredentialRotate, commonground/PtCredentialRotate | which item; reason cards; urgency; note with the warning not to type a secret; who is notified (administrators only); the four steps; the old password; misuse right now |

Status words per board: `sent` "Klaar om te bekijken", `shown` "Bekeken, nog niet bevestigd", `confirmed` "Opgeslagen en bevestigd", `rotation_requested` "Rotatie aangevraagd", `expired` "Verlopen", `revoked` "Ingetrokken".

## 4. What portaliq must never do

- Store a handover row, a label or a status in OpenRegister or its own tables.
- Show the reveal action to a subject who is not a recipient (keepiq refuses anyway).
- Send a value, a label or a field name in a mail or notification.
- Read `clientOrganisation` from the browser.
