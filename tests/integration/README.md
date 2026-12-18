# Integration Tests (Newman / Postman)

This directory contains Newman/Postman test collections for API integration testing.

## Enabling in CI

In `.github/workflow-sync.yml` (under `quality:`), set:

```yaml
enable-newman: true
```

## Running locally

```bash
npm install -g newman
newman run tests/integration/keepiq.postman_collection.json \
  --env-var base_url=http://nextcloud.local \
  --env-var admin_user=admin \
  --env-var admin_password=admin
```

The variable names (`base_url`, `admin_user`, `admin_password`) match what the CI workflow passes.
In CI the server runs on `http://localhost:8080` (PHP built-in server); locally use `http://nextcloud.local`.

## Structure

Add your Postman collection JSON files to this directory. The CI runner picks up
all `*.postman_collection.json` files automatically.

## keepiq-api-read and keepiq-api-write-guards (route reach)

These two collections call every route in `appinfo/routes.php`: all 302 `/api`
routes plus `/public`, `/public/{path}`, `/serviceworker.js` and
`/manifest.webmanifest` (measured 7 Dec 2026 on a clean NC34 + PG16 seeded by
`tests/e2e/ci-seed.sh`). `00 setup` creates the non-admin user
`newman-reach-user` and an app password per user (an app password skips the
slow login-password hash on every request); `99 teardown` revokes them. Per route:

- **read (GET)**: the admin answer (status and body shape; a made-up id gives the
  404/400 error path), an anonymous call that must be refused (401/403) and return
  no data (the public routes: health, OpenAPI, `.well-known`, the `public/...`
  share, send and secret-request routes assert their anonymous answer), and the
  non-admin answer (403 where admin-only).
- **write (POST, PUT, PATCH, DELETE)**: an anonymous call with an empty body that
  must be refused (or the public route's 400/404); a non-admin call with an empty
  body (403, or its 400/404/409); and, where the route takes an id, the admin call
  with a made-up id asserting the error path (made twice, same answer). A write
  without an id is never called as admin, and a write that succeeded when probed
  is left out.

Regenerate both from a probe of a live instance rather than editing them by hand.

Noted while probing: `POST /api/v1/passkeys/{id}/used` answers 200 for a made-up
id (should be 404), and `GET /serviceworker.js` answers 404 for everyone.
