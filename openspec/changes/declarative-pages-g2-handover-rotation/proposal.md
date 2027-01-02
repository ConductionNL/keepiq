# Declarative pages: the handover rotation request

## Why
The rotation request page (`/handovers/rotation/:id`) is the custom `RotationRequestView` (728 lines). Everything it does is an endpoint read, four endpoint verbs and three navigations, which the shared detail page declares over `entitySource: "endpoint"` in the pinned nextcloud-vue. 2.313.0-dev.18 reads one record on a detail page from `entitySource: "endpoint"` with `sourceConfig.url` holding `{id}` (`indexSources.js`), shows `headerFields` chips including `format: "steps"`, and carries `api-call` header actions with `url`, `method`, `confirm` and `payload`.

The pinned release does not carry decline-with-reason. In 2.313.0-dev.18 the action field `reason` works on `transition` actions only. The `api-call` form that asks for a reason in the confirm dialog and sends it in the body (nextcloud-vue#3766, endpoint-verb-actions) is first published in 2.313.0-dev.95, and 2.313.0-beta.1 does not have it. So `@conduction/nextcloud-vue` is bumped to at least 2.313.0-dev.95 before the Decline action is declared.

## What changes
- `HandoverRotation` in `src/manifest.json` becomes `type: "detail"` over `entitySource: "endpoint"`, with `sourceConfig.url` `/apps/keepiq/api/handovers/rotation-requests/{id}`.
- The header shows the request's state, type, urgency and deadline.
- The three approval steps show as a `headerFields` entry with `format: "steps"` over `stepVaultAt` and `stepTargetAt` (or `stepsSkipped`). The config key `steps` is not used: it is the form-page wizard. Each step is a header action that calls `POST .../vault`, `POST .../target` or `POST .../skip`, shown by `visibleWhen` on the record while the request `state` is `open` or `in_progress` and that step is not done. Decline is an `api-call` on `POST .../decline` with `confirm: true` and `reason: { required: true }` (needs the bump above), so an empty reason is refused.
- The item's timeline is a timeline widget.
- Open secret (to `SecretList` with the secret id), Continue to handover (to `HandoverNew` with `rotationRequestId` and the optional note) and Back (to `Handovers`) are header actions.
- `RotationRequestView.vue` and its specs are removed.

## Function map of the old view
| Old control | Endpoint or route | New place |
|---|---|---|
| Load | `GET /api/handovers/rotation-requests/{requestId}` | `entitySource` |
| Skip the steps | `POST .../skip` | step action |
| Vault step done | `POST .../vault` | step action |
| Target step done, after ticking "The old value no longer works and the new one was tested" | `POST .../target` | step action with `confirm`, the same sentence as its confirm message |
| Decline with reason | `POST .../decline` `{reason}` | header action with `reason` |
| Open secret | route `SecretList` `{id: secret.id}` | header action |
| Continue to handover | route `HandoverNew` `?rotationRequestId&note` | header action, shown when both steps are done (skipped counts as done, through the answer's `vaultDone` / `targetDone`) and a secret is set. It passes `rotationRequestId` only: the "Message to the client" box of the old view is not on this page, so the message is written on the handover form itself |
| Agreement and deadline | `agreementLabel`, `deadlineAt` | header chips |
| Reference, urgency, reason, note, decline reason | `reference`, `urgency`, `reason`, `note`, `declineReason` | header chips, each shown only when filled |
| Incident badge | `incident` | not carried in this change; follow-up story ConductionNL/keepiq#3300 |
| Notify list | `notify[].name` | not carried in this change; follow-up story ConductionNL/keepiq#3300 |
| Back | route `Handovers` | header link |

The rights checks stay on the controller (`HandoverRotationController`); the page only hides controls.
