---
kind: code
---

# Client admin handover

## Why

Ruben decided on 14 Dec 2026 that a new customer environment is spun up from stackiq by changing its tenant file, and that the automation creates a named administrator for the client contact with a random password. Someone has to give that first login to the client. Today keepiq refuses it: ADR-008 excludes "an environment's admin account" from the server-mediated release, and REQ-PHO-002 says the environment admin account is never handed over. Both rules were written for the platform's own `admin` account, which must stay with Conduction. A named login made for the client is a different thing: it belongs to the client from the first minute, and mail or chat is the only other way to send it.

## What changes

- **A new handover item type `environment-login`**: the named client administrator of one environment. Username, password and the environment's address. It goes through the existing portal handover (one reveal, chosen fields, expiry) with stricter rules: expiry at most 7 days, confirmation always on, and the client is told to change the password at first sign-in.
- **The platform's own `admin` stays staff only.** It is still never a handover item. It lives in a staff vault as break-glass access.
- **How the login arrives in keepiq.** The provisioning automation never sees a vault key and never writes plaintext to GitHub or a log. Customer service makes a `SecretRequest` for the environment; the platform fills it, encrypted in its own process under the requester's certificate (RSA-OAEP), and the filled secret lands in the customer-service team folder for that client.
- **ADR-008 and REQ-PHO-002 are amended** to say exactly this: the environment's platform `admin` is never handed over; the named client admin is, as an `environment-login` item.

## Capabilities

### New capabilities

- `environment-login-handover`: the `environment-login` item type and its rules, the deposit by a filled secret request, the team-folder placement, and the line that keeps the platform `admin` out.

### Modified capabilities

- `portal-handover` (open change, not yet archived): REQ-PHO-002 is reworded in that change's spec by this PR, since its capability is not in `openspec/specs/` yet.

## Impact

- keepiq: handover item type list, validation of `environment-login` items, the handover form line about the administrator account, a team-folder default per client for deposits.
- ADR-008 text (openspec/architecture/adr-008-server-mediated-handover-release.md).
- stackiq change `environment-provisioning` and openwoo-app-config change `machine-api-and-deposit` depend on this one: they create the login and fill the request.
- Boards: conduction/CnKqHandover and conduction/PtCredentials, commonground/PtCredentials show the administrator line today; their copy changes (listed in design.md for a design lane). No new board.
