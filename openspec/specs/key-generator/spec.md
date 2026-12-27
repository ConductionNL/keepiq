# Key Generator Specification

**Status**: in-progress

**OpenSpec changes:**
- `implement-key-generator` (2026-03-31) — Full implementation: server-side generation, configurable rules, regex override, secret creation UI integration

## Purpose

The key generator produces random secret values (passwords, API keys, tokens) according to configurable rules. It is available both as a standalone API endpoint and as an integrated tool during secret creation.

## Requirements

### Requirement: Configuration Fields
The key generator MUST accept the following configuration:

| Field | Type | Default | Notes |
|-------|------|---------|-------|
| `length` | int | 16 | Minimum 8 |
| `include_special_characters` | bool | true | OWASP recommended symbols (see below) |
| `excluded_characters` | string | `""` | Characters to exclude from the character set |
| `regex` | string | `""` | When valid (see below), overrides all other fields |

#### Scenario: Configuration accepted
@e2e exclude Server-side input contract of the deprecated API route, not browser-observable. Covered by tests/Unit/Service/KeyGeneratorServiceTest.php: testDefaultLengthAndCharset (omitted fields take their defaults), testCustomLength, testNoSpecialCharacters, testCharacterExclusion and testRegexExactLength (each recognised field is applied) (phpunit).
- GIVEN a key-generation request providing `length`, `include_special_characters`, `excluded_characters`, or `regex`
- WHEN the generator parses the configuration
- THEN the system MUST accept the recognized fields and apply their documented defaults for any omitted field

### Requirement: Minimum Length
The system MUST reject generation requests where the resolved length is less than 8 characters.

#### Scenario: Length too short
@e2e exclude Server-side validation, not browser-observable. Covered by tests/Unit/Service/KeyGeneratorServiceTest.php: testLengthTooShortRejected (length 6 raises a validation error) and testMinimumLengthAccepted (8 is accepted) (phpunit).
- GIVEN a request with `length = 6` and no regex
- WHEN the generator processes the request
- THEN the system MUST return a validation error

### Requirement: Regex Override
When a `regex` is provided, it MUST override `length`, `include_special_characters`, and `excluded_characters`.

A regex is considered **valid** for generation if and only if:
1. The exact length of the key to generate is defined in the regex (e.g., `{16}` or `{8,16}`)
2. The allowable character set is defined

Valid examples: `^[a-zA-Z0-9!@#]{16}$`, `^[^\s<>]{16}$`

Invalid example: `^[^\s<>]$` — no length quantifier, cannot determine output length

#### Scenario: Valid regex
@e2e exclude Server-side output contract, not browser-observable. Covered by tests/Unit/Service/KeyGeneratorServiceTest.php: testRegexExactLength, testRegexLengthRange and testRegexNegatedClass (each value matches its regex) and testRegexOverridesOtherFields (phpunit).
- GIVEN a request with a valid regex
- WHEN the generator processes the request
- THEN the system MUST generate a value matching the regex and return it

#### Scenario: Invalid regex (no length)
@e2e exclude Server-side validation, not browser-observable. Covered by tests/Unit/Service/KeyGeneratorServiceTest.php: testRegexMissingQuantifierRejected (no length quantifier) and testRegexInvalidSyntaxRejected (phpunit).
- GIVEN a request with a regex that has no length quantifier
- WHEN the generator processes the request
- THEN the system MUST return a validation error explaining the regex is invalid

### Requirement: Default Generation
When no regex is provided, the system MUST generate a key from the resolved character set at the specified length. Generation MUST run in the browser with `crypto.getRandomValues`, drawing each character uniformly, so the plaintext value is never sent to the server: only its ciphertext is, once the secret is saved.

#### Scenario: Default generation
@e2e tests/e2e/workflows/key-generator.spec.ts
- GIVEN a request with `length = 16`, `include_special_characters = true`, `excluded_characters = ""`
- WHEN the generator processes the request
- THEN the system MUST return a 16-character random string using alphanumeric and special characters

#### Scenario: Generate in the browser
@e2e tests/e2e/workflows/key-generator.spec.ts
- GIVEN a vault user creating a secret in the new secret dialog on /secrets
- WHEN the user opens the generator and generates a password
- THEN the value MUST be generated without any request to `/api/v1/generate-key`

### Requirement: API Values Hold Every Chosen Kind
A value from `POST /api/v1/generate-key` without a `regex` MUST hold at least one character of every chosen kind (upper case, lower case and digits, plus special characters when `include_special_characters = true`) that `excluded_characters` leaves in the set, with or without an organisation policy, as the browser generator's values do.

#### Scenario: Every chosen kind without a policy
@e2e exclude Server-side output contract of the deprecated API route, not browser-observable. Covered by PHPUnit: tests/Unit/Service/KeyGeneratorServiceTest.php.
- GIVEN no organisation password policy
- WHEN an API client requests a value of 8 characters with `include_special_characters = true` and no `regex`
- THEN the value MUST contain at least one upper-case letter, one lower-case letter, one digit and one special character

### Requirement: Special Characters Definition
The special characters set MUST be the OWASP recommended symbol set:

```
!@#$%^&*()-_=+[]{}|;:,.<>?/
```

This is the authoritative set used when `include_special_characters = true`. Users requiring finer control may use `excluded_characters` or `regex`.

#### Scenario: Special characters included
@e2e exclude Server-side output contract, not browser-observable. Covered by tests/Unit/Service/KeyGeneratorServiceTest.php: testDefaultLengthAndCharset (a default value stays within letters, digits and the OWASP symbol set) and testNoSpecialCharacters (switching the symbols off leaves letters and digits only) (phpunit).
- GIVEN a request with `include_special_characters = true`
- WHEN the generator resolves the character set
- THEN the resolved set MUST include the OWASP recommended symbol set

### Requirement: Character Exclusion
Characters listed in `excluded_characters` MUST be removed from the character set before generation.

#### Scenario: Excluded characters removed
@e2e exclude Server-side output contract, not browser-observable. Covered by tests/Unit/Service/KeyGeneratorServiceTest.php: testCharacterExclusion (50 values never hold an excluded character) and testExclusionWithSpecialCharacters (phpunit).
- GIVEN a request listing characters in `excluded_characters`
- WHEN the generator resolves the character set
- THEN those characters MUST be removed before generation

### Requirement: Minimum Viable Character Set
After applying `excluded_characters`, the resolved character set MUST contain at least 2 distinct characters. If the resolved set contains fewer than 2 characters, the system MUST return a validation error before attempting generation.

#### Scenario: Character set exhausted
@e2e exclude Server-side validation, not browser-observable. Covered by tests/Unit/Service/KeyGeneratorServiceTest.php: testCharsetTooSmallRejected, testCharsetEmptyRejected and testTwoCharactersValid (the 2-character edge is accepted) (phpunit).
- GIVEN a request where `excluded_characters` removes all but 1 (or all) characters from the resolved set
- WHEN the generator processes the request
- THEN the system MUST return a validation error indicating the character set is too small

### Requirement: Authentication
The key generator API endpoint MUST require a valid Nextcloud session. Unauthenticated requests MUST be rejected with HTTP 401.

#### Scenario: Unauthenticated request rejected
@e2e exclude Server-side auth contract — HTTP 401 for a session-less request to the generator endpoint; covered by PHPUnit, not browser-observable.
- GIVEN a request to the key generator endpoint without a valid Nextcloud session
- WHEN the request reaches the controller
- THEN the system MUST reject it with HTTP 401

### Requirement: Frontend Integration
The key generator MUST be callable from the secret creation UI with a configuration modal, and the generated value MUST be inserted directly into the key field. The modal and the browser extension MUST use the same generator module (`src/generator/generator.js`). `POST /api/v1/generate-key` is deprecated for the app's own use and kept only for API clients.

#### Scenario: Generate from the secret creation UI
@e2e tests/e2e/workflows/key-generator.spec.ts
- GIVEN a user is creating a secret
- WHEN they open the key generator modal and generate a value
- THEN the generated value MUST be inserted directly into the key field

## User Stories

- As a user creating a secret, I want to generate a strong random password so that I don't have to think of one myself
- As a user, I want to configure the generated password (length, special characters) to match the requirements of the target system
- As a user, I want to exclude specific characters (e.g., ambiguous characters like `0`, `O`, `l`, `1`) from generated passwords
- As a developer, I want to use the key generator API to generate secrets programmatically

## Acceptance Criteria

- [ ] Generator accepts `length`, `include_special_characters`, `excluded_characters`, and `regex`
- [ ] Default values apply when fields are omitted
- [ ] Length below 8 is rejected with a validation error
- [ ] A valid regex overrides all other configuration fields
- [ ] An invalid regex (no length quantifier) returns a validation error
- [ ] Generated values match the configured character set and length
- [ ] Special characters use the defined OWASP set (`!@#$%^&*()-_=+[]{}|;:,.<>?/`)
- [ ] A resolved character set with fewer than 2 distinct characters is rejected with a validation error
- [ ] The generator endpoint requires a valid Nextcloud session; unauthenticated requests return HTTP 401
- [ ] The generator is available as a REST API endpoint
- [ ] The generator integrates with the secret creation UI

## Notes

- The generator runs server-side. It must not rely on frontend randomness.
- Related spec: secrets/spec.md (integration at creation time)
