# Rotation form on the handover page

## Why
The client portal draws a "Vraag rotatie aan" form on the access details page (board PtCredentialRotate). The form needs the value to rotate, the reason and the urgency, and the portal may only offer what keepiq declares. Until now the rotation was a row action with free-text fields.

## What changes
- The rotation action declares its field labels and the reasons and urgencies it accepts, the same values `RotationRequestService` checks.
- A page-level action `rotateCredential` posts to the same endpoint and picks the value from the client's own handovers, so the form can sit on the page instead of on one row.
- The handover page carries an action block for it.

Portal story: ConductionNL/portaliq#5234.
