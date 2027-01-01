# Design: client admin handover

## Context

Ruben's decisions of 14 Dec 2026 for customer environments: (1) automation creates a named client admin for the client contact with a random password; that credential goes into keepiq and customer service hands it over by one-time reveal; the platform's own `admin` stays staff-only break-glass in keepiq; amend ADR-008 and REQ-PHO-002. (2) platform.commonground.nu is the single writer to the tenant files and fills keepiq. (3) review on tenant files by platform or a customer-service lead.

## Decisions

### D1. Two accounts, two rules

| Account | Who made it | Where it lives | Handed over |
|---|---|---|---|
| `admin` (ESO-generated, nextcloud-secrets) | the platform | staff vault "Platform break-glass", never shared to customer service | never |
| named client admin, e.g. `fatima.elidrissi` | the provisioning automation, after the environment is ready | customer-service team folder of that client, until handed over | once, as `environment-login` |

keepiq tells them apart by the item type, not by the username: only an item of type `environment-login` may carry an environment login, and its username MUST NOT be `admin`.

### D2. `environment-login` rules

- Fields: `username`, `password`, `url`. All three are sealed; the portal shows the URL and username before reveal, the password only at reveal.
- Expiry 24 hours or 7 days (default 7 days); 30 days is refused. A first login that sits unused for a month is a risk.
- Confirmation is always on and cannot be switched off.
- The reveal screen says to change the password at first sign-in. keepiq cannot force that on another Nextcloud; the platform sets the account to require a password change where the environment supports it (stackiq change).
- Rotation is offered as for other items.

### D3. The deposit: a filled secret request

The platform never holds a keepiq vault key. Customer service (or stackiq on their behalf, when the order is placed) creates a `SecretRequest` for the environment with the fields `username`, `password`, `url`. The request's write-once fill URL and the requester's public certificate are passed to the provisioning order. When the environment is ready the platform creates the named admin, encrypts the fields under the certificate with RSA-OAEP (openssl in the platform process) and posts the fill. Nothing is written to the tenant file, the PR, Argo, or a log in plaintext. The existing secret-requests rules apply unchanged: write once, optional expiry, revoke deletes the placeholder.

### D4. Team-folder placement

Each client organisation gets one customer-service folder ("Klanten / <client>"), shared with the customer-service team. A deposit for that client is created in it. Staff who are not in customer service do not see it. The platform break-glass vault is a separate folder outside customer service.

### D5. Where the rules are written

ADR-008 lives in this repository (openspec/architecture). This PR amends its bounded-exception sentence. REQ-PHO-002 lives in the open `portal-handover` change; this PR rewords it there because that capability is not archived yet.

## Boards to update (design lane)

- conduction/CnKqHandover: the line "Beheerdersaccount van de omgeving: niet nodig" becomes a choice between that line (client made its own admin) and an `environment-login` item (we made one for them).
- conduction/PtCredentials, commonground/PtCredentials: the line "Je beheerdersaccount is van jou" stays; an `environment-login` item shows "Je eerste beheerderslogin" with the change-password advice.

## Risks

- A filled request with the wrong client: the request is made per environment and client, and the fill URL is single use.
- An environment that does not enforce the password change: the advice is shown, and the item stays `shown` until confirmed, so customer service sees who did not confirm.
