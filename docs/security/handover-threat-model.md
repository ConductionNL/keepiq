<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
-->

# Client handover threat model

What a client credential handover protects, what it does not, and where each answer is built. It covers the reveal of a secret that staff hand to a client organisation through the portal (portaliq). Requirement: REQ-HHD-002 (`openspec/changes/handover-hardening`, design D1); the mechanism is design D1 of `openspec/changes/portal-handover` and ADR-008 (`openspec/architecture/adr-008-server-mediated-handover-release.md`).

**This model is a gate item.** Client handovers stay off until someone other than its author has reviewed it and the review is recorded under `threat_model_reviewed` on the release gate (`docs/security/handover-release-gate.md`).

## The mechanism in one paragraph

Staff unlock their vault and pick the fields to hand over. Their browser encrypts that payload with a fresh 256-bit content key (AES-256-GCM, additional data binding the ciphertext to the item and the client organisation) and posts ciphertext, nonce and key over TLS. keepiq wraps the key at once with Nextcloud's `ICrypto` under the instance secret, stores the wrapped key and the ciphertext, and clears the key from memory. A verified recipient reveals the item once through portaliq: one transaction claims the item, unwraps the key, opens the ciphertext, nulls ciphertext and wrapped key, records who and when, and commits before the value is returned with `Cache-Control: no-store`. Revoke and expiry null the same columns. Pending items expire after at most 30 days.

## What this is not

**This is not end-to-end encryption.** Until the reveal, whoever controls the server can read a pending handover: an instance administrator with both the database and `config.php` (which holds the instance secret), or anyone with code execution on the server.

**The server that serves the portal's JavaScript can defeat any browser crypto.** The portal page and its script come from the server. A server that serves malicious JavaScript reads whatever the page shows or the user types, whether the crypto is ours or true end-to-end. End-to-end encryption would protect against a *passive* server compromise (a dump, a stolen backup), never against an *active* one. Access to the server is the boundary; audit and alerts make that access visible.

The exception to keepiq's always-end-to-end rule (ADR-003) is narrow and accepted by Ruben (12 Dec 2026, ADR-008): one payload, chosen fields only, one reveal, at most 30 days, server-held only while pending. The planned upgrade is a device key per recipient (portal-handover design D1, alternative A), with this release kept as the fallback for recipients without one.

## Assets

- the handed-over values (API keys, passwords, base URLs) while pending and at the moment of the reveal;
- the content key and the wrapped key;
- which client received what, and who revealed it (metadata; no value).

## Actors and trust

| Actor | Trusted for |
| --- | --- |
| Staff member with handover rights | choosing the client, the environment, the recipients and the fields; holds the plaintext already in their vault |
| Instance administrator, server operator | everything on the server; can read pending items (see above) |
| portaliq | authenticating the client contact (with a second step), signing the 60-second subject assertion, relaying the reveal answer without logging it |
| Client administrator (recipient) | revealing an item addressed to them, once |
| Anyone else on the internet | nothing |

## Threats and answers

| Threat | Effect | Answer | Where |
| --- | --- | --- | --- |
| Database dump, or a database-only backup, leaks | Pending items exposed? | No: ciphertext plus a key wrapped by the instance secret, which is not in the database | `HandoverSealer` (wrap with `ICrypto`) |
| Full server backup (config plus database) leaks | Items pending at backup time are readable | Short expiry (at most 30 days); backup retention stated per platform; residual risk accepted by Ruben | release gate `retention_statement`; `ExpireHandoversJob` |
| Instance administrator, or code execution on the server | Can read pending items; can serve malicious JavaScript to the portal | Not defended by any browser crypto; access to the server is the boundary; audit and alerts make access visible | ADR-008; audit trail; `HandoverAuditReconcileJob` |
| Cross-site scripting on a portal page | Script reads the revealed value from the page | Strict content security policy (no inline script, no `eval`, no other origin), the staff note and labels rendered as text, the reveal block in its own component, dependency review | portaliq (handover-hardening 3.1); release gate `csp_evidence` |
| Stolen portal session | Attacker reveals before the client | Trust `substantial` or higher (a second step at sign-in; `handover_min_trust` can raise it to `high`); the recipient must be an administrator of the client now; one reveal, so the client sees who viewed it and asks for rotation | `PortalRequestGate`, `PortalAssertionVerifier`; client-rotation-request |
| Assertion replay | A second reveal | One reveal per item (conditional claim in one transaction); the assertion's `jti` is taken once; 60-second lifetime, HS256 only, `iss` and `use` checked | `PortalAssertionVerifier`; `PortalRequestGate` (the `jti`, kept in `used_proofs`); `PortalHandoverService` |
| Guessing item ids | Learn other clients' items | UUIDs; one identical 404 for every failure (missing, foreign, revoked, expired); throttling per subject and per IP | `PortalHandoverController`; design D3 limits |
| Brute force on the reveal | Repeated attempts | 10 reveals per subject and 30 per IP per hour, 429 beyond, audit `handover_item.reveal_throttled`, the creator alerted after three throttled attempts on one item | REQ-HHD-005; release gate `rate_limits` |
| Staff mistake (wrong client or environment) | Secret goes to the wrong party | Revoke until reveal; recipients can only be administrators of the chosen client; the form shows client and environment before sending | `HandoverPermission`, `ClientDirectory`, the handover form |
| Value in a log or a relay | Plaintext at rest in a log | Content key and plaintext are sensitive parameters, cleared after use, never in a log, exception, audit entry or other response; portaliq relays the answer as sensitive without body logging; a log scan test at debug level | REQ-HHD-004, REQ-HHD-008; release gate `key_handling_tests`, `log_scan` |
| The staff note carries the secret | Plaintext stored in the note | The browser checks the note against the item values before sending (REQ-PHO-011) | the handover form |
| Instance secret rotated | Pending items cannot be opened | Unwrap failure marks the item `expired` with reason `key_unavailable` and tells its creator; staff resend | `HandoverSealer`, `HandoverExpiry` |
| Audit gap (an entry lost) | A reveal or revoke goes unseen | Nightly comparison of item state changes with audit entries; administrators alerted with the item ids | `HandoverAuditReconcileJob` (REQ-HHD-006) |
| Lost answer after the commit | The client did not see the value but the item counts as shown | The client asks for a new one; staff see that it was shown and resend | handover-receipt-and-status |

## Residual risks, accepted

- A full server backup taken while items were pending can open those items until the backup ages out (Ruben, 12 Dec 2026; documented per platform, not prevented).
- An active server compromise defeats this and any browser crypto.
- portaliq sees the plaintext of the one reveal answer in memory while relaying it.

## Review

| Reviewer | Date | Outcome |
| --- | --- | --- |
| not reviewed yet | | |

The review must be by someone other than the author of this page. Record it here and as evidence for `threat_model_reviewed` on the release gate.
