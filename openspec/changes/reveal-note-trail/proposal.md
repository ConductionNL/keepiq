# Proposal: reveal-note-trail

## Why

The portal's reveal card (portaliq, board conduction/PtCredentialReveal) shows the sender's note above
the values and a breadcrumb above the steps. portaliq reads both from the reveal answer as `note` and
`trail`, but keepiq's reveal answer carries neither, so the card cannot show them.

## What changes

- The reveal answer carries `note` (`author`, `text`): the handover's own note, signed with the name of
  the employee who created it. Left out when the handover has no note.
- The reveal answer carries `trail`: the handover's environment label and the item's label, the last
  being the page the client is on. An empty label is left out; with no labels there is no trail.
- Both are plain text the client could already see in the handover list. No secret is added.

## Impact

`PortalHandoverService::reveal` and its unit test. Tracked by ConductionNL/portaliq#5233.
