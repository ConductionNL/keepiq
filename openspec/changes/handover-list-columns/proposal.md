# Proposal: handover-list-columns

## Why
The `credentialHandovers` collection declares no columns. A portal then draws one column per field of the rows: 22 columns with headings such as LABEL, FIELD LABELS and CAN REVEAL, and stored codes such as `api_key` and `rotation_requested`. A site cannot fix that in its own configuration, because a portal block can only pick from the columns a collection declares (seen on mijn-commonground's access details page, ConductionNL/portaliq#5380).

## What changes
- The collection declares four columns: the item's name, its type, its state and when it expires.
- The type and the state carry value labels, so the portal shows a word in the reader's language instead of the code.
- The labels are translated through keepiq's own catalogue, in the language the portal asks the contribution in.

## Out of scope
- How the portal lays the list out (table or rows). That is portaliq's side.

Story: ConductionNL/keepiq#2731
