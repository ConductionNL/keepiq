<p align="center">
  <img src="img/app-store.svg" alt="Keepiq logo" width="80" height="80">
</p>

<h1 align="center">Keepiq</h1>

<p align="center">
  <strong>Encrypted secrets manager for Nextcloud — password manager and key store for users and applications</strong>
</p>

<p align="center">
  <a href="https://github.com/ConductionNL/keepiq/releases"><img src="https://img.shields.io/github/v/release/ConductionNL/keepiq" alt="Latest release"></a>
  <a href="https://github.com/ConductionNL/keepiq/blob/main/LICENSE"><img src="https://img.shields.io/badge/license-EUPL--1.2-blue" alt="License"></a>
  <a href="https://github.com/ConductionNL/keepiq/actions"><img src="https://img.shields.io/github/actions/workflow/status/ConductionNL/keepiq/code-quality.yml?label=quality" alt="Code quality"></a>
</p>

---

Mirror: https://codeberg.org/Conduction/keepiq (read-only; work and issues on GitHub)

> [!WARNING]
> **Early development** — Doriath is in an early stage of development. Versions
> published to the app store at this time are **not ready for production use**,
> or for any critical use whatsoever. Do not entrust it with real secrets yet.

Securely store and share secrets (passwords, API keys, certificates) for Nextcloud users and applications, using end-to-end RSA/AES encryption backed by a private Certificate Authority.

> **Thick backend architecture** — Keepiq owns its own encrypted database tables and does not store secrets in OpenRegister. It needs no other app: OpenRegister and integriq are optional and only add integrations (see Requirements). All secrets are encrypted at rest with RSA-4096 public keys; private keys are AES-256 wrapped with a master password derived key.

## Test coverage

<!-- coverage:start -->
Measured test coverage: 82.9% of statements (PHP 82.9% of 25,057 statements), at commit `8420d1798` on 2026-11-13. The JavaScript frontend is not in this figure, because it has no coverage measurement yet. The figures come from [`coverage-summary.json`](coverage-summary.json); refresh them with `composer coverage:publish`.
<!-- coverage:end -->

## Screenshots

_Add screenshots here once the app has a UI._

## Features

Features are defined in [`openspec/specs/`](openspec/specs/). See the [roadmap](openspec/ROADMAP.md) for planned work. See [`docs/FEATURES.md`](docs/FEATURES.md) for the full competitive analysis and feature matrix.

### Core
- **Encrypted vault** — RSA-4096 + AES-256 encryption with a private Certificate Authority
- **Secret management** — Store passwords, API keys, SSH keys, certificates, and notes
- **Sharing** — Share with Nextcloud users/groups, password-protected links, secret requests
- **Application management** — CSR-based registration, write-without-read for application secrets
- **Key generator** — Configurable password generation with strength feedback

### Supporting
- **Lock screen** — Full-page master password entry with session timeout
- **Admin settings** — CA health, password policies, application approval queue
- **NL Design System** — Government theming support, WCAG AA compliance
- **Quality pipeline** — PHPCS, PHPMD, Psalm, PHPStan, ESLint, Stylelint

## Architecture

```mermaid
graph TD
    A[Vue 2 Frontend] -->|REST API| B[PHP Backend]
    B --> C[(PostgreSQL - encrypted tables)]
    B --> D[OpenSSL - RSA/AES encryption]
    B --> E[Private CA - root + intermediate]
    A --> F[Nextcloud Notifications]
    A --> G[Nextcloud Search]
```

_See [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) for the full architecture document._

### Data Model

| Entity | Description |
|--------|-------------|
| EncryptionSuite | RSA key pair + CA certificate per user/application |
| CACertificate | Root (20yr) and intermediate (3yr) CA certificates |
| Secret | Encrypted credential with type-specific fields |
| SecretType | Classification system (login, api_key, ssh_key, certificate, note, database) |
| Folder | Hierarchical organization (tree per user) |
| Application | External system with its own EncryptionSuite |
| SecretShare | User-to-user encrypted secret copy |
| LinkShare | Password-protected point-in-time snapshot |
| SecretRequest | Write-without-read fill-in link |

### Directory Structure

```
keepiq/
├── appinfo/                    # Nextcloud app manifest, routes, navigation
├── lib/                        # PHP backend
│   ├── AppInfo/Application.php
│   ├── Controller/             # DashboardController, SettingsController
│   ├── Service/SettingsService.php
│   ├── Listener/DeepLinkRegistrationListener.php
│   ├── Repair/InitializeSettings.php
│   └── Settings/               # AdminSettings, keepiq_register.json
├── templates/                  # PHP templates (SPA shells)
├── src/                        # Vue 2 frontend
│   ├── main.js                 # App entry point
│   ├── App.vue                 # Root component
│   ├── navigation/MainMenu.vue # App navigation sidebar
│   ├── router/                 # Vue Router
│   ├── store/                  # Pinia stores
│   └── views/                  # Route-level views + UserSettings.vue
├── openspec/                   # Specifications, decisions, and roadmap
│   ├── app-config.json         # Canonical app config (id, goal, dependencies, CI)
│   ├── config.yaml             # OpenSpec CLI configuration
│   ├── specs/                  # Feature specs (input for OpenSpec changes)
│   ├── architecture/           # App-specific Architectural Decision Records
│   ├── ROADMAP.md              # Product roadmap
│   └── changes/                # OpenSpec change directories (created on first change)
├── docs/                       # Documentation site (Docusaurus) and design documentation
│   ├── ARCHITECTURE.md         # Standards, data model, integrations
│   ├── FEATURES.md             # Competitive analysis, feature matrix
│   └── DESIGN-REFERENCES.md    # Design patterns, ASCII wireframes
├── tests/                      # Unit and integration tests
├── l10n/                       # Translations — 36 locales, <locale>.json + generated <locale>.js
├── .github/workflows/          # CI/CD pipelines
└── img/                        # App icons and screenshots
```

## Requirements

| Dependency | Version |
|-----------|---------|
| Nextcloud | 28 – 33 |
| PHP | 8.1+ |
| Node.js | 20+ |
| OpenRegister | optional |
| integriq | optional |

Keepiq installs and works fully on its own (ADR-006). The optional apps only add integrations, which appear when the app is enabled:

| App | Adds |
|-----|------|
| OpenRegister | The **Flows** pages and the **MCP tools** for AI agents (`listEntries`, `expiryReport`, `rotationStatus`) |
| integriq | The **Integrations** page under settings |
| Hermiq | The **AI companion** in the app shell |

Upgrading from a version that used OpenRegister's app shell removes the empty `keepiq`/`doriath` register, schema and data table it left in OpenRegister, but only when they hold no object.

## Installation

### From the Nextcloud App Store

1. Go to **Apps** in your Nextcloud instance
2. Search for **Keepiq**
3. Click **Download and enable**

### From Source

```bash
cd /var/www/html/custom_apps
git clone https://github.com/ConductionNL/keepiq.git keepiq
cd keepiq
npm install && npm run build
php occ app:enable keepiq
```

### Try it with Docker

The repository builds an evaluation image: the official Nextcloud image with keepiq and OpenRegister installed and enabled. It is meant for trying the app out and for test environments. For production, install the app from the Nextcloud App Store.

```bash
docker compose -f docker/docker-compose.yml up -d --build
```

Open http://localhost:8080/apps/keepiq/ and sign in as `admin` with password `admin`. The first start takes a minute or two. Set `NEXTCLOUD_ADMIN_PASSWORD` and `APP_PORT` to change the password and the port; `docker/docker-compose.yml` lists every setting. `docker compose -f docker/docker-compose.yml down -v` removes the stack and its data.

Released versions are published as `ghcr.io/conductionnl/keepiq`, so leaving out `--build` uses the published image.

### Run it on Kubernetes

`charts/keepiq` wraps the official [Nextcloud Helm chart](https://github.com/nextcloud/helm) and runs the same image with PostgreSQL:

```bash
helm dependency build charts/keepiq
helm install keepiq charts/keepiq --set nextcloud.nextcloud.host=keepiq.example.org
```

Change the passwords in `charts/keepiq/values.yaml` before you install it anywhere that matters.

## Monitoring and preferences endpoints

Keepiq serves these itself, with or without OpenRegister. URLs are relative to `/index.php/apps/keepiq`.

| Method and path | Who | Response |
|-----------------|-----|----------|
| `GET /api/health` | Anyone (rate limited) | `{status, app, version, checks}`. `status` is `ok`, `degraded` (temp directory not writable, HTTP 200) or `error` (database unreachable, HTTP **503**). A failed check names only the error class, never its message. |
| `GET /api/metrics` | Admins, and users delegated Keepiq's General admin area | Prometheus text 0.0.4: `keepiq_info{version,php_version,nextcloud_version}`, `keepiq_up`, `keepiq_suites_total` (active encryption suites). Aggregate counts only. |
| `GET /api/preferences/{key}` | Logged-in user, own values only | `{"value": string\|null}`. UI state such as the walkthrough's completed version; never secret material. |
| `PUT /api/preferences/{key}` with `{"value": "..."}` | Logged-in user, own values only | `{"value": ...}`; an empty value deletes the preference and answers `{"value": null}`. A key with no `[a-z0-9-]` character, or a value over 4 KB, answers 400. |

A Prometheus scrape authenticates with an app password; the endpoint needs no CSRF token. Scrape with a **dedicated, non-admin account** that is delegated only Keepiq's General admin area (Administration settings → Administration privileges), not with a personal admin account: an app password outlives password changes and carries its account's full scope. Delegated General admins also see the PHP and Nextcloud versions in `keepiq_info`.

## Development

### Start the environment

Keepiq needs no other app. To work on the integrations, place a checkout of
[openregister](https://github.com/ConductionNL/openregister) next to this repo
(`../openregister`); it is mounted and enabled automatically when present.

```bash
composer install && npm install && npm run build
docker compose up -d
```

Nextcloud is served at http://localhost:8080 (admin/admin). `keepiq` (and
`openregister`, when mounted) is enabled automatically on every container start
by the `before-starting` hook in `docker/nextcloud/enable-apps.sh`.

### Frontend development

```bash
npm install
npm run dev        # Watch mode
npm run build      # Production build
```

### Code quality

```bash
# PHP
composer check:strict   # All quality checks (PHPCS, PHPMD, Psalm, PHPStan, tests)
composer cs:fix         # Auto-fix PHPCS issues
composer phpmd          # Mess detection
composer phpmetrics     # HTML metrics report

# Frontend
npm run lint            # ESLint
npm run stylelint       # CSS linting
```

### Translations

Every locale ships as a **pair** of files in `l10n/` with identical content:

| File | Read by | How it gets there |
|------|---------|-------------------|
| `l10n/<locale>.json` | PHP, through `$l->t()` | hand-edited — this is the source |
| `l10n/<locale>.js` | the browser, through `OC.L10N.register()` | **generated** from the `.json` by `npm run l10n:build` |

Nextcloud needs both because it never serves raw JSON from an app directory:
the browser can only load a `.js` catalogue, while PHP only reads the `.json`.
That is the standard Nextcloud/Transifex layout, and the two halves are meant
to carry the same strings — splitting them by "frontend vs backend strings"
is not a supported optimisation. Edit only the `.json`; `check:l10n-js` fails
the build when a `.js` is stale or hand-edited.

`l10n/en.json` is the source catalogue: every `t('keepiq', '…')` literal in
`src/` must exist there as a key (English source text === key). The other
35 locales are the official languages of Europe plus Russian and Turkish.

Adding or changing a user-facing string:

```bash
npm run test:l10n:write   # extract new t() literals into l10n/en.json
# translate the new key(s) in every l10n/<locale>.json — all 36 are mandatory
npm run l10n:build        # regenerate every l10n/<locale>.js
npm run test:l10n         # extraction check + parity gate
```

The parity gate (`tests/l10n/check-l10n-parity.js`) holds **all 36 locales** at
full parity: a missing or empty key in any of them fails the build. Adding an
English source string without translating it everywhere therefore turns CI red
in the same commit. Override the enforced set with `L10N_PARITY_ENFORCED` only
to narrow it deliberately — it defaults to the whole required list.

While the initial 20,433-string backlog was being paid down the gate ran
two-tier: `L10N_PARITY_ENFORCED` named the locales that had finished, and
everything else sat on a no-regression ratchet whose bounds
`node tests/l10n/check-l10n-parity.js --write` recorded after each pass. Every
locale is complete now, so that data file is gone and the ratchet is
unreachable under the default: a locale added to the required set is enforced
along with it and hard-fails rather than falling through to a bound of its own.
Only an explicit `L10N_PARITY_ENFORCED` naming a **subset** of the required
list brings the ratchet — and `--write` — back, which is how a future bulk
translation push would stage itself again.

### Enable locally

The docker compose stack enables the apps automatically on every start. To
(re-)enable them by hand — e.g. after disabling them, without restarting:

```bash
npm install && npm run build
docker exec nextcloud php occ app:enable keepiq
# Only when ../openregister is mounted:
docker exec nextcloud php occ app:enable openregister
```

## Tech Stack

| Layer | Technology |
|-------|-----------|
| Frontend | Vue 3, Pinia, @nextcloud/vue |
| Build | Webpack 5 (standalone config) |
| Backend | PHP 8.1+, Nextcloud App Framework, OpenSSL |
| Data | PostgreSQL (own encrypted tables) |
| UX | @conduction/nextcloud-vue |
| Quality | PHPCS, PHPMD, Psalm, PHPStan, ESLint, Stylelint |

## Branches

| Branch | Purpose |
|--------|---------|
| `main` | Stable releases — triggers release workflow |
| `beta` | Beta / pre-release builds |
| `development` | Active development — merge target for feature branches |

## Documentation

| Resource | Description |
|----------|-------------|
| [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) | Standards research, data model, Nextcloud integration |
| [`docs/FEATURES.md`](docs/FEATURES.md) | Competitive analysis, feature matrix (90 features) |
| [`docs/DESIGN-REFERENCES.md`](docs/DESIGN-REFERENCES.md) | Design patterns, 12 ASCII wireframes |
| [`openspec/app-config.json`](openspec/app-config.json) | App identity, goals, dependencies, and CI configuration |
| [`openspec/specs/`](openspec/specs/) | Feature specs — what the app should do |
| [`openspec/architecture/`](openspec/architecture/) | App-specific Architectural Decision Records (3 ADRs) |
| [`openspec/ROADMAP.md`](openspec/ROADMAP.md) | Product roadmap |

## Standards & Compliance

- **Encryption:** RSA-4096 + AES-256, X.509 PKI, NIST SP 800-57
- **Password Policy:** zxcvbn scoring, NIST SP 800-63B
- **Accessibility:** WCAG AA (Dutch government requirement)
- **Localization:** English and Dutch
- **Audit trail:** Full change history on all operations

## Related Apps

- **[OpenConnector](https://github.com/ConductionNL/openconnector)** — Uses Keepiq as a secret store for connector API credentials

_Add related apps here as integrations are built._

## Troubleshooting

### App UI is blank after enabling

The `js/` build output is not committed to the repo. Run the frontend build before enabling the app:

```bash
npm install && npm run build
```

## Support

For support, contact us at [support@conduction.nl](mailto:support@conduction.nl).

For a Service Level Agreement (SLA), contact [sales@conduction.nl](mailto:sales@conduction.nl).

## License

This project is licensed under the [EUPL-1.2](LICENSE).

### Dependency license policy

All dependencies (PHP and JavaScript) are automatically checked against an approved license allowlist during CI. The following SPDX license families are approved:

- **Permissive:** MIT, ISC, BSD-2-Clause, BSD-3-Clause, 0BSD, Apache-2.0, Unlicense, CC0-1.0, CC-BY-3.0, CC-BY-4.0, Zlib, BlueOak-1.0.0, Artistic-2.0, BSL-1.0
- **Copyleft (EUPL-compatible):** LGPL-2.0/2.1/3.0, GPL-2.0/3.0, AGPL-3.0, EUPL-1.1/1.2, MPL-2.0
- **Font licenses:** OFL-1.0, OFL-1.1

## Authors

Built by [Conduction](https://conduction.nl) — open-source software for Dutch government and public sector organizations.
