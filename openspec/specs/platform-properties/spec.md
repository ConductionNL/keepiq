# platform-properties Specification

## Purpose
Keepiq takes its look from the Nextcloud theme (or thematiq) and its language from each user's Nextcloud setting, so an organisation's house style and a user's language carry into every vault surface.

## Requirements

### Requirement: The look comes from the Nextcloud theme

Keepiq SHALL style every page, dialog and dashboard widget through Nextcloud theme variables, so the theme set by Nextcloud theming or thematiq (NL Design System tokens) applies without a code change. A colour value SHALL appear in `src/` only as the fallback of a `var()`. The web app manifest's theme and background colours SHALL follow the instance's primary colour. Covers capability row `clients-16`.

#### Scenario: A municipality applies its house style
@e2e exclude Needs thematiq with a configured token set; covered by tests/vitest/platform-properties.spec.js 'passes every stylesheet in src/, so the theme sets every colour' (vitest: every stylesheet in src/ passes keepiq/no-bare-hex-color, so each colour comes from a Nextcloud theme variable that thematiq sets).

- **GIVEN** thematiq is configured with the design tokens of Zuiddrecht
- **WHEN** a vault user opens the Keepiq dashboard and a secret
- **THEN** buttons, links, quick-action tiles and headings use the Zuiddrecht colours

#### Scenario: The installed web app follows the theme
@e2e exclude Server-side manifest; covered by WebManifestControllerTest::testThemingOnUsesThePrimaryColour (phpunit).

- **GIVEN** Nextcloud theming sets the primary colour to green
- **WHEN** a browser reads the Keepiq web app manifest
- **THEN** its `theme_color` is that green

#### Scenario: A hard-coded colour is added

- **GIVEN** a component in `src/` with a literal hex colour outside a `var()` fallback
- **WHEN** the style lint runs
- **THEN** it reports the colour
- @e2e exclude covered by tests/vitest/platform-properties.spec.js::reports a hard-coded colour in a stylesheet and ::is switched on in the app stylelint config (vitest)

### Requirement: The language follows the user's Nextcloud setting

Keepiq SHALL show its interface in the language each user picks in their Nextcloud personal settings, through Nextcloud's translation layer, with English as the source language and Dutch always complete, as the fleet spec `hydra/openspec/specs/i18n-infrastructure` defines. Keepiq SHALL NOT keep a language setting of its own. Covers capability row `clients-23`.

#### Scenario: A user switches to Dutch

@e2e tests/e2e/workflows/platform-language.spec.ts
- **GIVEN** a vault user whose Nextcloud language is English
- **WHEN** the user sets Nextcloud to Dutch and reopens Keepiq
- **THEN** the navigation, the secret list and the dialogs are in Dutch

#### Scenario: A string without a Dutch translation

- **GIVEN** a `t('keepiq', ...)` key in `src/` with no entry in `l10n/nl.json`
- **WHEN** the translation test runs
- **THEN** it fails and names the key
- @e2e exclude covered by tests/vitest/platform-properties.spec.js::fails and names a key that has no Dutch entry (vitest)
