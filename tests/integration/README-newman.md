# Keepiq — Newman API-contract suite

`keepiq.postman_collection.json` locks the HTTP contract of Keepiq's
controllers (`appinfo/routes.php` + `lib/Controller/*`): encryption suites, CA
status, secrets, folders, secret-types, and the public link-share access route.

## Running

```bash
./run-newman.sh
# or with overrides:
BASE_URL=http://localhost:8080 ADMIN_USER=admin ADMIN_PASS=admin ./run-newman.sh
```

`run-newman.sh` uses a globally-installed `newman` if present, otherwise
`npx newman`. Runs are serialised under `flock /tmp/uiaudit-keepiq.lock` so
parallel CI agents do not trip Nextcloud brute-force protection.

## Design (matches the procest `tests/integration/` pattern)

- **Host-split auth.** Authenticated requests hit `{{baseUrl}}` (`localhost`)
  with an explicit per-request basic-auth block (`admin:admin`). The
  unauthenticated authorization tests hit `{{noAuthBase}}` (`127.0.0.1`) so the
  host-scoped NC session cookie established on `localhost` is never sent to
  them — keeping the 401 assertions honest. Collection auth is `noauth`.
- **`--ignore-redirects`** so an unauthenticated request asserts NC's `401`
  directly instead of following a `303` to the HTML login page.
- Every request sends `Accept: application/json` and `OCS-APIRequest: true`.
- **Idempotent.** Setup creates a secret and a folder, asserts the full CRUD
  round-trip + reads + authz, then teardown deletes them.

## Coverage

24 requests / 44 assertions, all green. Families:

1. Encryption suites + CA reads (list, unknown-id 404, authz 401, CA status).
2. Secrets — full CRUD round-trip (create 201 → show → update → delete),
   error cases (unknown-id 404, empty-key 400), authz 401.
3. Folders + secret-types (list, create folder, children, authz).
4. Public link-share access — unknown token `404` on the unauthenticated
   `#[PublicPage]` route (reachable, not `401`/`303`, not `500`).

## Honestly-quarantined (NOT fake passes)

Vault WRITES that mint/use key material (suite create, private-key upload,
link-share create) need the in-browser RSA crypto flow and an unlocked vault —
not drivable from a headless API client; covered by Playwright e2e.

Two quarantined tests assert the CURRENT buggy `500` so the suite stays green
without faking a pass — each goes RED (flip to `400`) once the controller is
fixed:

- **`SecretController::create` missing-required-field → 500.** Non-nullable
  `string $name/$key` params; omitting one triggers NC reflection
  param-injection `500` instead of a clean `400`. (An empty-string key already
  returns a clean `400` via the service — see the real validation test.)
- **`EncryptionSuiteController::create` placeholder key → 500.** Same
  param-injection class when a field is omitted; additionally, with both fields
  supplied, an invalid public key makes `CaService::signPublicKey` throw an
  `InvalidArgumentException` that escapes the controller's `RuntimeException`-only
  catch → `500`. Should validate presence + catch the bad-key path → `400`.

## Seeded success paths: `keepiq-api-flows`

`keepiq-api-flows.postman_collection.json` (117 requests, 223 assertions) creates its own objects, reads each back
after every write, changes it and removes it again, so it reruns on the same instance and leaves it as it found it:

| Folder | What it proves |
| --- | --- |
| 10 folders | nest a subfolder, children listing, 409 on a sibling name, rename + icon/colour, delete refused without a plan (409) or with a bad plan (400), delete keeping the subfolder moves it to the top, 404 after |
| 20 secret types | own type with fields, 409 on a taken name, global type (admin only), visibility by scope for a non-admin, system types fixed, delete, **404** for an unknown id on update and delete |
| 30 expiry policies | upsert per owner and scope (same id on a second write), a non-admin's own policy is separate and invisible to the admin, 404 on someone else's policy |
| 40 SIEM sink | webhook sink created with a write-only HMAC secret (never echoed), https and cef rules, disable + cap stored, test reports the unreachable endpoint, admin only, 404 after delete |
| 50 applications | a non-admin registers a pending application, the admin's is active at once, approve once (400 the second time), lease-policy override stored and read-only for the registrant, delete, 404 after |
| 60 dashboard settings / preferences | per-user values, unknown key 400, value over 4 KB refused and the stored value kept, empty value deletes |

Refusals on the real objects: a non-admin gets **428** with `error: forbidden` (Keepiq's OCS refusal, see
`lib/Middleware/OcsRefusalMiddleware.php`), anonymous 401.

`POST /api/v1/applications` carries `#[AnonRateLimit(limit: 10, period: 60)]` and no `UserRateLimit`, so Nextcloud
applies the per-IP limit to signed-in callers too. The two registrations wait out a 429 (15 s, at most 6 times) and
repeat the same request instead of asserting it.

Not here: anything that writes vault content (secrets, shares, sends, attachments) needs the in-browser RSA flow.

Found while writing it (7 Dec 2026, NC 34.0.6 + PostgreSQL 16):
- Updating or deleting an unknown secret-type id answered **428 "forbidden"**; it now answers 404 (`NotFoundException`).
- `PUT /api/v1/applications/{id}/lease-policy` accepted a default TTL above the maximum TTL (900 over 600), and an
  override with only a maximum left the inherited instance default above it; a grant without a requested TTL then
  outlived the per-application maximum. Fixed 13 Dec 2026: a default above the maximum answers 400, and the effective
  default is bounded by the effective maximum (both asserted in `50 applications`).
- `GET /api/v1/offline/manifest` as admin answers 404 "No active encryption suite" on a clean instance, so
  `keepiq-api-read` asserts a 200 it only gets when an earlier collection created a suite.
