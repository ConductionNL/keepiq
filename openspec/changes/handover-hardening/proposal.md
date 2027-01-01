---
kind: code
---

# Handover hardening

## Why

keepiq's README says it is in early development and not ready for real secrets. The portal handover (`portal-handover`) is the first keepiq feature whose whole purpose is to carry real client secrets out of the operator's vault, and its release model is a named exception to keepiq's always end to end rule: the server can read a pending handover. Before Conduction hands a single real credential through the portal, a short list of things must hold, and they must be checked, not assumed.

This change is that list, made enforceable: the handover feature stays off until each item has evidence.

## What changes

- **A release gate.** The handover feature has an admin switch that is off by default and cannot be turned on until every gate item below has evidence recorded. The general README warning stays until the rest of keepiq is ready; the gate is specific to handovers.
- **A threat model** for a portal reveal where the server also serves the page's JavaScript, reviewed by someone other than its author.
- **Page integrity** for the portal pages that render a reveal: strict content security policy, no inline or third-party script, the staff note rendered as text.
- **Key handling** for a recipient without a vault: the content key wrapped with `ICrypto`, never logged, cleared from memory, and a defined outcome when the instance secret changes.
- **Rate limits** on every portal endpoint and on handover creation.
- **Audit completeness**: every state change has its audit line, checked nightly.
- **Retention**: what is deleted when, how long handover rows and names stay, and what backups keep.
- **No secret in transit logs**: web server, Nextcloud and portaliq relay logs carry no value.
- **An external review** of the sealing and release code and a penetration test of the reveal path.

## Capabilities

### New capabilities

- `handover-hardening`: the release gate and the conditions it checks.

### Modified capabilities

None.

## Impact

- **Docs**: `docs/security/handover-threat-model.md`, `docs/security/handover-release-gate.md` (evidence per item).
- **Backend**: admin setting `client_handover_enabled` with the gate check; `HandoverAuditReconcileJob`; throttling on portal and staff endpoints; unwrap failure handling; retention purge for handover rows; anonymisation on portal account deletion (listener for a portaliq account-deleted event).
- **portaliq**: CSP on reveal pages and the sensitive relay (portaliq lane).
- **Ops**: backup retention statement for cloud.conduction.nl (AIO, borg) and the Argo platform.
- **Feature tier**: V1 gate.
