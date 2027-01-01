# Mobile PWA Specification

**Status**: done

**Feature tier**: V1

**OpenSpec changes:** [mobile-pwa](../../changes/archive/2026-07-20-mobile-pwa/), [clients-mobile-apps](../../changes/archive/2026-12-30-clients-mobile-apps/)

## Purpose

Keepiq is web-first with no mobile story of its own — every mobile client for a Nextcloud vault today is third-party, and the app ships no web app manifest and no service worker. A full native app on two platforms is disproportionate to v1, and Keepiq already runs entirely in the browser and decrypts client-side via WebCrypto (ADR-003), so a Progressive Web App delivers mobile access at a fraction of native cost while matching the architecture exactly. This feature was the pragmatic v1 alternative to native apps: an installable, themed, mobile-first web vault with no app-store presence of its own, plus an honest audit of what WebCrypto and the clipboard can and cannot do on mobile browsers. Offline access is explicitly out of scope here and belongs to the `offline-readonly-cache` feature. Native iOS and Android apps with system autofill were specified on 2026-10-04 in the `clients-mobile-apps` change (the `mobile-*` capabilities); the web app stays for phones without them.

## Requirements

### Requirement: Installable Web App Manifest
The system MUST serve and link a Keepiq web app manifest (distinct from the internal page/router manifest) declaring `display: standalone`, themed NL Design System colours, a `start_url`/`scope` targeting the vault, maskable + any-purpose icons, and a vault shortcut, together with `theme-color` and `apple-mobile-web-app-*` meta on the app page. This feature MUST NOT register a service worker. The offline app-shell service worker that `src/App.vue` registers (served at `/apps/keepiq/serviceworker.js`) belongs to the `offline-readonly-cache` feature, not to this one; installability relies on that worker and on Nextcloud's instance service worker.

#### Scenario: The app is installable and launches standalone
@e2e exclude A real home-screen install cannot be driven headless; the manifest it reads is asserted by tests/Unit/Controller/WebManifestControllerTest.php::testManifestShape (standalone display, themed colours, vault start_url and scope, icons at 192 and 512, a vault shortcut; phpunit). The clause that Keepiq registers no service worker of its own is superseded by offline-readonly-cache, whose app-shell worker App.vue registers.
- GIVEN the app is served over HTTPS on a mobile browser
- WHEN the user adds Keepiq to the home screen and launches it
- THEN it MUST open in a standalone window using the themed manifest, with no service worker registered by this feature (the app-shell worker is the `offline-readonly-cache` feature's)

### Requirement: Maskable and Themed App Icons
The system MUST provide a maskable icon with an adequate safe zone, an any-purpose icon (192×192 and 512×512), and an iOS `apple-touch-icon`, all derived from the Keepiq app icon.

#### Scenario: Maskable icon is not clipped
- GIVEN the app is installed to the home screen
- WHEN the launcher applies an adaptive-icon mask
- THEN the Keepiq glyph MUST remain fully visible within the safe zone
- @e2e exclude covered by tests/vitest/pwaMaskableIcon.spec.js (the icon is a full-bleed square, every corner of the glyph box sits inside the safe-zone circle, the glyph is centred, and the raster copies are 192 and 512 pixels) and tests/Unit/Controller/WebManifestControllerTest.php::testManifestShape (the manifest offers a maskable icon at both sizes); a real launcher mask cannot be driven headless (vitest, phpunit)

### Requirement: Mobile-First Responsive Core Flows
The vault list, secret detail with reveal/copy, search, TOTP display, and lock/unlock MUST be usable on a narrow mobile viewport — single-column, no horizontal overflow, and a minimum 44×44 CSS-px touch target for reveal, copy, and primary actions — using the NL Design System double-fallback CSS pattern.

#### Scenario: Core flows are usable one-handed on mobile
@e2e exclude A real one-handed session needs a phone; the mobile rules are asserted by tests/vitest/mobileCoreFlowsCss.spec.js (single-column actions, no horizontal overflow, 44px touch targets on reveal, copy and primary actions; vitest).
- GIVEN a narrow mobile viewport
- WHEN the user opens the vault list, a secret detail, search, the TOTP display, and the lock screen
- THEN each MUST render single-column without horizontal scrolling and expose ≥44px touch targets for reveal/copy/primary actions

### Requirement: Mobile WebCrypto and Clipboard Verification
The unlock → decrypt → reveal → copy path MUST work on iOS Safari and Android Chrome. Copy MUST run inside the user's tap gesture. A secure context (HTTPS) is a WebCrypto prerequisite, and an unavailable `crypto.subtle` MUST surface an honest error, never a fabricated success.

#### Scenario: Copy inside the tap gesture; honest failure without a secure context
@e2e exclude A real mobile Safari tap gesture cannot be driven headless; covered by tests/components/CopyButton.more.spec.js 'pre-resolves on pointerdown and the click reuses that value' (the click writes the pre-resolved value with no await in the gesture) and tests/views/LockScreen.more.spec.js 'insecure context: the HTTPS banner and no form at all' (vitest).
- GIVEN a revealed secret on mobile Safari over HTTPS
- WHEN the user taps copy
- THEN the value MUST be written to the clipboard synchronously within the gesture
- AND in a non-secure context where `crypto.subtle` is unavailable, the unlock flow MUST show an explicit secure-context error instead of a fabricated success

### Requirement: Offline and Native Boundaries
The feature MUST NOT introduce offline caching, offline vault access, an app-shell service worker (the one `src/App.vue` registers is the `offline-readonly-cache` feature's), a Web Share Target or push notifications. Offline read caching is the `offline-readonly-cache` feature's responsibility. The native iOS and Android apps and their store listings are the `mobile-*` capabilities' responsibility, so this web app MUST NOT duplicate them, for example by registering as a system autofill provider.

#### Scenario: No offline caching is introduced
- GIVEN the installed PWA without connectivity
- WHEN the user opens it
- THEN it MUST behave like the live-fetch web app with no cached secrets, offline caching remaining with `offline-readonly-cache`
- @e2e exclude superseded: the clause that nothing is cached no longer holds, because the offline-readonly-cache feature registers an app-shell service worker from App.vue and caches the vault read-only. The boundary this scenario drew (no offline caching in mobile-pwa itself) is kept by that feature owning it; its behaviour is tested by tests/vitest/offline-service-worker.spec.js and tests/vitest/offline-cache.spec.js (vitest)

#### Scenario: The web app stays a web app next to the native apps
- GIVEN a phone with the Keepiq app installed from a store and the web app added to the home screen
- WHEN the user opens the web app
- THEN it MUST work as before, without offering system autofill or a store install of its own

## User Stories

- As a mobile user, I want to install Keepiq to my home screen so that I can open my vault like a native app
- As a mobile user, I want the vault list and secret detail to fit my phone screen so that I can read and copy secrets without pinch-zooming
- As a mobile user, I want reveal and copy buttons large enough to tap reliably so that I do not mis-tap
- As an iOS/Android user, I want unlock and decrypt to work in my mobile browser so that my secrets are actually usable on the go
- As a security-conscious user, I want an honest error if the crypto cannot run so that I am never shown a fake unlocked state

## Acceptance Criteria

- [ ] A linked Keepiq web app manifest (distinct from `src/manifest.json`) declares standalone display, themed colours, vault `start_url`/`scope`, maskable + any-purpose icons, and a vault shortcut
- [ ] `theme-color` and `apple-mobile-web-app-*` meta are emitted so a home-screen launch runs standalone
- [ ] No service worker is registered by this feature; installability relies on Nextcloud's instance service worker
- [ ] Maskable and iOS touch icons are provided and survive the adaptive-icon mask
- [ ] Vault list, secret detail, search, TOTP, and lock/unlock are single-column, overflow-free, and meet the 44px touch-target minimum on a narrow viewport
- [ ] Unlock → decrypt → reveal → copy works on iOS Safari and Android Chrome, with copy inside the tap gesture
- [ ] A non-secure context surfaces an honest secure-context error, never a fabricated success
- [ ] No offline caching, service worker of its own, share-target, push, native app, or app-store listing is introduced

## Notes

- Nextcloud already ships an instance-level web app manifest and service worker; this feature makes Keepiq itself present and behave as a first-class mobile vault on top of that platform.
- The web app manifest (`manifest.webmanifest`) is distinct from Keepiq's internal `src/manifest.json` page/router manifest — different consumer and schema.
- The app-shell/offline seam is deliberately left to the `offline-readonly-cache` feature to avoid scope collision with Nextcloud's service worker.
- Related ADRs: ADR-001 (own DB tables), ADR-003 (encryption architecture). Related specs: secrets, dashboard, offline-readonly-cache.
