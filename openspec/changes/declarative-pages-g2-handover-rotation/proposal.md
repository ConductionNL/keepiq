# Declarative pages: the handover rotation request

## Why
The rotation request page (`/handovers/rotation/:id`) is the custom `RotationRequestView` (728 lines). Everything it does is an endpoint read, four endpoint verbs and three navigations, which the shared detail page declares over `entitySource: "endpoint"` in the pinned nextcloud-vue. 2.313.0-dev.18 reads one record on a detail page from `entitySource: "endpoint"` with `sourceConfig.url` holding `{id}` (`indexSources.js`), shows `headerFields` chips including `format: "steps"`, and carries actions with `endpoint`, `method`, `confirm` and `reason` (nextcloud-vue#3766).

## What changes
- `HandoverRotation` in `src/manifest.json` becomes `type: "detail"` over `entitySource: "endpoint"`, with `sourceConfig.url` `/apps/keepiq/api/handovers/rotation-requests/{id}`.
- The header shows the request's state, type, urgency and deadline.
- The three approval steps show as a `headerFields` entry with `format: "steps"` over `stepVaultAt` and `stepTargetAt` (or `stepsSkipped`). The config key `steps` is not used: it is the form-page wizard. Each step is a header action that calls `POST .../vault`, `POST .../target` or `POST .../skip`, shown by `visibleWhen` on the record while the request `state` is `open` or `in_progress` and that step is not done. Decline is an action on `POST .../decline` with `reason`, so an empty reason is refused.
- The item's timeline is a timeline widget.
- Open secret (to `SecretList` with the secret id), Continue to handover (to `HandoverNew` with `rotationRequestId` and the optional note) and Back (to `Handovers`) are header actions.
- `RotationRequestView.vue` and its specs are removed.

## Function map of the old view
| Old control | Endpoint or route | New place |
|---|---|---|
| Load | `GET /api/handovers/rotation-requests/{requestId}` | `entitySource` |
| Skip the steps | `POST .../skip` | step action |
| Vault step done | `POST .../vault` | step action |
| Target step done | `POST .../target` | step action |
| Decline with reason | `POST .../decline` `{reason}` | header action with `reason` |
| Open secret | route `SecretList` `{id: secret.id}` | header action |
| Continue to handover | route `HandoverNew` `?rotationRequestId&note` | header action, shown when both steps are done and a secret is set |
| Back | route `Handovers` | header link |

The rights checks stay on the controller (`HandoverRotationController`); the page only hides controls.
