# Proposal: handover-done-record

## Why

Boards commonground/PtCredentialDone and conduction/PtCredentialDone show a handover's own page right after the client confirms they stored it. portaliq builds that done step generically (portaliq `openspec/changes/credential-done-step/`), but it can only open a handover's page when keepiq says so: the rows carry `itemId` and no `id`, the page names no record, and the confirm action does not ask to open the row afterwards (keepiq#2673).

## What changes

- The `credentialHandovers` source names `idField: itemId`, so the portal gives each row an id.
- The handover page names the collection as its `record`, so `/mijn/keepiq/credentialHandovers/<itemId>` opens one handover.
- `confirmCredential` says `thenOpen: record`; no other action does.

## Impact

`lib/Portal/PortalContributionProvider.php` and its test. No endpoint, field, trust level or row value changes.
