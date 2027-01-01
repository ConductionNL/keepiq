# Design: handover hardening

## Context

- README: "Early development ... not ready for production use ... Do not entrust it with real secrets yet."
- `portal-handover` D1: sealed in the staff browser, content key wrapped with `ICrypto` under the instance secret, released once by keepiq to a verified recipient through portaliq's relay, then deleted.
- cloud.conduction.nl runs Nextcloud AIO (backups with borg, config and database in the same backup). The commonground.nu tenants run on the Argo platform.

## D1. Threat model, the short version

The full model goes in `docs/security/handover-threat-model.md`. Its spine:

| Threat | Effect | Answer |
| --- | --- | --- |
| Database dump or a database-only backup leaks | pending items exposed? | No: ciphertext plus a key wrapped by the instance secret, which is not in the database |
| Full server backup (config plus database) leaks | pending items at backup time are readable | short expiry (max 30 days), backup retention stated, residual risk accepted by Ruben |
| Instance admin or code execution on the server | can read pending items, can serve malicious JavaScript to the portal | not defended by any browser crypto; access to the server is the boundary; audit and alerts make access visible |
| XSS on a portal page | script reads the revealed value from the page | strict CSP, no inline script, note as text, reveal block in its own component, dependency review |
| Stolen portal session | attacker reveals before the client | trust `substantial` (second step), administrator role, one reveal so the client sees "bekeken door" and asks for rotation |
| Assertion replay | second reveal | one reveal per item, `jti` taken once, 60-second lifetime |
| Guessing item ids | learn other clients' items | UUIDs, one 404 for every failure, throttling |
| Staff mistake (wrong client or environment) | secret to the wrong party | revoke until reveal, recipients only administrators of the chosen client, the form shows the client and environment before sending |
| Value in a log or relay | plaintext at rest | sensitive relay in portaliq, no body logging, log scan test |
| Note carries the secret | plaintext stored | browser check against the item values (REQ-PHO-011) |
| Instance secret rotated | pending items cannot be opened | unwrap failure marks the item expired with reason `key_unavailable`, staff resend |

## D2. The gate

`client_handover_enabled` is off by default. The admin page lists the gate items with their evidence link and who recorded it. The switch refuses to turn on while an item has no evidence, and until Ruben's acceptance of the gate is recorded (who and when). Turning it off is always possible and stops reveals at once (pending items stay sealed until they expire).

Gate items: threat model reviewed; CSP evidence on both portals; key handling tests green; rate limits in place; audit reconciliation green for 7 days on a test instance; retention and backup statement written; log scan test green; external review done with findings closed or accepted; penetration test of the reveal path done.

## D3. Rate limits

| Endpoint | Limit | On breach |
| --- | --- | --- |
| portal reveal | 10 per subject per hour, 30 per IP per hour | 429, audit `handover_item.reveal_throttled`, staff alert after 3 breaches |
| portal list, log | 120 per subject per hour | 429 |
| portal confirm, rotation request | 20 per subject per hour | 429 |
| staff create | 60 items per staff member per hour | 429 |

All through `IThrottler` or a keepiq counter on `ICacheFactory`; portaliq's own per-subject portal limit applies on top.

## D4. Retention

| Data | Kept until |
| --- | --- |
| ciphertext, nonce, wrapped key | reveal, revoke or expiry (same statement) |
| handover and item rows (labels, statuses, names) | the audit retention window (`audit_retention_days`, default 365), then purged |
| recipient and revealer names | anonymised when the portal account is deleted |
| audit entries | `secret-audit-trail` retention |
| backups | the platform's normal backup retention. Pending items stay in backups taken while they were pending, readable with the backed-up instance secret, until those backups age out. Accepted by Ruben (12 Dec 2026), documented per platform in the gate evidence, not prevented |

## Decisions (Ruben, 12 Dec 2026)

- The external code review and the penetration test are done by an external party, not by Conduction staff.
- Turning the gate on needs Ruben's recorded acceptance. An unfixed finding passes only when Ruben accepts it with a reason.
- Backups keep pending items for their normal retention; documented, not prevented (D4).
