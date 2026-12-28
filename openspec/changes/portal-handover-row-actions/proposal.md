---
kind: code
---

# The handover list offers its row actions to the portal

## Why

The portal builds the row buttons of a collection only from the `rowActions` the collection declares, and forwards a row's id under the `rowField` an action names. keepiq's `credentialHandovers` collection declared neither, so the list showed no "Bekijken", "Bevestigen" or "Rotatie aanvragen", and the "Nu bekijken" button of the "Staat klaar" highlight opened nothing.

## What changes

- The `credentialHandovers` collection declares `rowActions`: `revealCredential`, `confirmCredential` and `requestCredentialRotation`.
- Those three actions declare `rowField: itemId`, so the portal forwards the row's `itemId` and keepiq proves the row itself (portaliq-contract.md section 1). The list action and the log action are not row actions and declare none.

No endpoint, field, trust level or answer changes.

Story: ConductionNL/keepiq#2650.
