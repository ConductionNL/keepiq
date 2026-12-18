---
kind: code
---

# Client rotation request

## Why

keepiq can ask for a secret (secret requests, staff to outside) and can flag a secret for rotation (rotation-expiry-policies, inside the vault). It cannot take a request from the other side: a client contact who says "a colleague left who knew our SMTP password, give us a new one". Today that arrives by phone or mail, with no reason recorded, no deadline and no trace of when the old password stopped.

The boards make it a portal action with a reason, an urgency and a deadline (conduction/PtCredentialRotate, commonground/PtCredentialRotate), handled by staff in three steps (conduction/CnKqRotationRequest), and closed by a confirmed follow-up handover.

## What changes

- **A rotation request** from the portal on an item the client received, when the handover allowed rotation: reason (suspected misuse, someone left, lost, periodic, viewed too late or expired, other), urgency (today with a short interruption, or the next maintenance window), a note, and which administrators are told.
- **A deadline** from the client's support agreement, shown to both sides.
- **Staff handle it in three steps**: a new version in the vault, replace it on the target system and test, hand it over through the portal. Or decline with a reason the client reads.
- **It closes** when a recipient confirms the follow-up item.
- **It ties into the vault**: the request raises a rotation flag with reason `client_requested`, resolved by the existing proven mark-rotated rule. Suspected misuse is a risky event and alerts at once.

## Capabilities

### New capabilities

- `client-rotation-request`: create from the portal, deadline, staff approval in three steps, decline, closing, progress on both sides.

### Modified capabilities

- `rotation-expiry-policies`: a client rotation request raises a rotation flag with reason `client_requested`.

## Impact

- **Backend**: table `keepiq_rotation_requests`; `RotationRequestService`; portal endpoint `rotation-requests`; staff endpoints approve-step, decline; `RotationPolicyService` gains the `client_requested` reason; an event to ask the client's support agreement for the deadline (`ClientSupportTermsRequestedEvent`, answered by the app that owns the agreement).
- **Frontend (keepiq)**: the rotation request page after conduction/CnKqRotationRequest.
- **portaliq**: the Rotate page and the request's progress in the list (`portaliq-contract.md`).
- **Security**: a request never carries a secret. The note field warns against it; the client never sends a new value.
- **Depends on**: `portal-handover`, `handover-receipt-and-status`, `client-organisation-scope`.
- **Open**: who owns the support agreement and its response times (same as portaliq CSP Q1).
