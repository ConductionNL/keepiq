# ADR-008: Server-mediated one-time release for portal handovers

**Status**: accepted (Ruben, 2026-12-12). Amends [ADR-003](adr-003-rsa-aes-encryption-architecture.md) with one named exception.

**Date**: 2026-12-12

## Context

ADR-003 makes keepiq always end to end: browsers decrypt, the server never holds plaintext or a usable key for a vault item, and never decrypts with entity context.

Conduction hands environment credentials to client contacts through the client portal (openspec change `portal-handover`, boards in design-system #1500). A client contact signs in to a portaliq portal with their own portal account. They have no keepiq vault, no encryption suite and no master password. The boards promise: sign in, read the note, show the credential once, store it, confirm. Any of the client's administrators may be the one who opens it, on any device. The alternative today is mail or chat, which keeps the plaintext in mailboxes, backups and synced devices for years.

True end to end encryption to such a recipient needs a key the recipient holds before the handover is sent. None exists.

## Decision

A portal handover is the one exception to ADR-003's "no server-side decrypt path":

1. The staff browser decrypts the vault item version end to end, as ADR-003 prescribes, and seals only the fields staff chose for the client with AES-256-GCM under a fresh 256-bit key. The additional data binds the handover item id and the client organisation id.
2. keepiq wraps that key with Nextcloud's `OCP\Security\ICrypto` under the instance secret and stores the wrapped key and the ciphertext in its own tables (ADR-001). The unwrapped key is never stored, logged or audited.
3. keepiq releases the plaintext exactly once, to the first recipient who reveals it through a verified, organisation-scoped portal assertion with trust `substantial` or higher, and in the same database transaction deletes the ciphertext and the wrapped key.
4. Revoke and expiry delete the sealed material in the same statement that sets the status. The longest a sealed item can exist is 30 days.

The exception is bounded: chosen fields only, one reveal, at most 30 days, server-readable only while pending, never for private keys, recovery codes or an environment's platform `admin` account (V1 item types: API key, client secret, password, login). Amended 14 Dec 2026 (Ruben, change `client-admin-handover`): the named client administrator that provisioning makes for the client contact is handed over as item type `environment-login`, with an expiry of at most 7 days and confirmation always on; the platform `admin` stays staff-only break-glass and is never handed over. Every other keepiq flow stays end to end.

## Consequences

**Positive:**
- No secret goes to a client by mail or chat.
- No new key infrastructure: Nextcloud's `ICrypto` holds the key, portaliq's authenticated session decides who may reveal.
- After a reveal, revoke or expiry nothing decryptable remains on the server.

**Negative / trade-offs:**
- Until the reveal, whoever controls the server (database plus `config.php`, or code execution) can read a pending item. A database dump alone cannot.
- Full backups taken while an item is pending keep it readable for the backup's normal retention. Accepted and documented (handover-hardening).
- The server decrypts with entity context once per item, against ADR-003 requirement 5, for this flow only.
- The portal page is served by the same server. This is also true of every browser crypto scheme, and is why true end to end would only add protection against passive compromise.

## Planned upgrade path

True end to end to the recipient's device is the planned upgrade, as a later change: on first sign-in the portal creates a non-extractable key pair in the recipient's browser and registers the public key; staff seal to the public key of every enrolled recipient; recipients without an enrolled device fall back to this ADR's release until enrolment is required. When that change lands, this exception narrows to the fallback, or is withdrawn.

## Alternatives Considered

| Option | Reason not chosen |
|--------|------------------|
| Device key per recipient now (true E2E) | Bound to one browser on one device; every administrator needs enrolment before a handover; cleared site data loses pending items. Planned as the upgrade path. |
| Argon2id with a one-time code over a second channel | Needs SMS or another channel; a code by mail puts the key back in mail |
| Key fragment in the notification mail | Mailbox plus server is enough to read it; breaks "the mail only says something is waiting" |
| `ICredentialsManager` | Per Nextcloud user; recipients are portal accounts, not Nextcloud users; keepiq owns its tables. The same primitive, `ICrypto`, is used directly. |
| Link shares | Anonymous, and need a password handed over beside the link |
