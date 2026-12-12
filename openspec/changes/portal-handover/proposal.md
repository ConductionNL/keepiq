---
kind: code
---

# Portal handover

## Why

Conduction sends environment credentials to clients by mail and chat. A mail with a password in it stays readable in two mailboxes, in backups and in every device that syncs them, for years. The boards merged in design-system #1500 replace that with a handover through the client portal: staff hand over a secret from the vault, the client contact reveals it once inside mijn.conduction.nl or mijn.commonground.nu, saves it in their own password vault, and the portal no longer holds it.

keepiq already has the parts closest to this: link shares (Argon2id snapshot, usage limit, brute-force burn, expiry) and ephemeral sends (client-side AES-256-GCM, burn after read, max views). Neither fits the boards:

- Both are anonymous links. The boards want the reveal behind the client's own portal login, scoped to the client organisation, and only for contacts with the administrator role.
- A link share needs a password handed over beside the link, which puts a secret back in mail or chat.
- Neither records who opened it in a way staff and client both see, and neither ties into an environment page.
- Recipients with a keepiq vault would need a master password. Client contacts have no vault and should not need one.

`ConductionNL/openwoo-app-config` carries its own burn-after-read store (`webgui/burnstore.py`) to reveal a tenant's initial Nextcloud admin password once. The boards make that flow unnecessary: the client creates the environment's admin account itself and the bootstrap password is never handed over. Every other credential goes through this handover, so the burnstore can be retired.

## What changes

- **A handover object** in keepiq's own tables, for V1 item types API key, client secret, password and login: one handover per client organisation and environment, holding one handover item per secret, each with its own status. Expiry 24 hours, 7 days (default) or 30 days. Reveals fixed at one per item. Confirmation required and rotation allowed as choices. A note for the client.
- **Sealed for the portal, released once.** The staff browser decrypts the vault item version (as today, end to end) and seals the chosen fields for the portal with a fresh content key. keepiq wraps that key with Nextcloud's `ICrypto` and releases the plaintext exactly once, to the first recipient who reveals it in an authenticated, organisation-scoped portal session, then deletes ciphertext and key in the same transaction. This is a deliberate, bounded exception to keepiq's always end to end rule, accepted by Ruben on 12 Dec 2026 and recorded in ADR-008. design.md D1 states the trade-off plainly. True end to end to the recipient's device is the planned upgrade path, as a later change.
- **Portal endpoints keepiq serves**: list the handover items of the subject's client and environment, reveal one, and read one item's log. Each is called by portaliq as a forwarded endpoint action and authenticated by the `X-Portal-Subject` assertion.
- **Staff actions**: create, revoke (only before reveal), remind, resend (a new handover from the vault, the old one stays in the log).
- **Notices without secrets**: keepiq tells portaliq that something is waiting; the notice carries no secret, no item name and no field.
- **Audit**: handover created, item revealed, revoked, expired, reminded and resent are audit events.
- **The integration boundary is modified on purpose**: handover status and the client-facing label reach the client portal, live from keepiq's endpoints, never stored in OpenRegister or in portaliq.
- **A portaliq integration contract** (`portaliq-contract.md`) says what portaliq calls and what it renders, so a portaliq lane can build its side.

## Capabilities

### New capabilities

- `portal-handover`: handover object, sealing and one-time release, portal endpoints, staff create, revoke, remind and resend, expiry, notices.

### Modified capabilities

- `integration-boundary`: a new requirement that allows handover status and labels to reach the client portal under the exception gate.
- `secret-audit-trail`: handover events are captured.

## Impact

- **Backend**: tables `keepiq_handovers` and `keepiq_handover_items` (migration via `ISchemaWrapper`); `HandoverService`, `HandoverSealer` (ICrypto wrap and unwrap, AES-256-GCM open), `PortalAssertionVerifier`, `PortalHandoverController` (`#[PublicPage]`, `#[NoCSRFRequired]`, authenticated by the assertion), `HandoverController` for staff, `ExpireHandoversJob` (`TimedJob`), audit event classes, `PortalHandoverNoticeEvent`.
- **Frontend (keepiq)**: the handover form and its sealing in the browser (WebCrypto), from the vault item detail and from a Klanten menu entry; the staff list is in `handover-receipt-and-status`.
- **portaliq**: an endpoint-read collection, a one-time reveal block, the credentials tab under the environment page, a credentials card, notices. See `portaliq-contract.md`.
- **Security**: the server can decrypt a pending handover until it is revealed, revoked or expired. Nothing decryptable remains after that. `handover-hardening` lists what must hold before real client secrets go in.
- **Nextcloud**: `ICrypto`, `IDBConnection` transactions, `ITimeFactory`, `ISecureRandom`, `IThrottler`, `IEventDispatcher`, `IJobList`, `INotificationManager` (staff side).
- **ADR**: ADR-008 (accepted) amends ADR-003 (always end to end) with this one exception; ADR-003 links to it.
- **openwoo-app-config**: `webgui/burnstore.py` and its reveal flow can be removed once the commonground Start flow creates the admin account (task 5.1, its own repo).
- **Feature tier**: V1.
- **Not in this change**: receipt confirmation and the status lists (`handover-receipt-and-status`), client rotation requests (`client-rotation-request`), the hardening gate (`handover-hardening`), file or certificate handovers.
