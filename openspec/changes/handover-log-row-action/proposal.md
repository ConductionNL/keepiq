# Proposal: handover-log-row-action

## Why
portaliq's access details page draws keepiq's handover log under the list (portaliq `handover-log-block`). It asks the log once per row through the portal's row-action forward, which only accepts an action the collection offers in `rowActions` with a `rowField`. `portal-handover-row-actions` kept `credentialLog` out of the row actions, so the log never shows.

## What changes
- `credentialLog` declares `rowField: itemId` and so becomes the fourth row action of `credentialHandovers`. The portal forwards the row's item id and keepiq proves the row itself, as for reveal, confirm and rotation.
- The list action stays a source and declares no `rowField`.
- This replaces the sentence of `portal-handover-row-actions` that said the log action must not declare a `rowField`.

## Impact
Only the portal contribution. portaliq hides an action a block note reads as its log from the row buttons, so the page shows no extra button per row. Story: keepiq#2665.
