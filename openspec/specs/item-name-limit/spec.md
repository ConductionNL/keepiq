# item-name-limit Specification

## Purpose
The longest name an item may have, held the same by the server, its import and the extension.

## Requirements

### Requirement: A name has at most 255 characters
An item name MUST have at most 255 characters, the width of the server's `name` column. The import MUST refuse a longer name per item, so the rest of the batch still lands. The extension's item form MUST refuse it before saving. Addresses and values keep the import limit of 4096 characters.

#### Scenario: Import a name that is too long
@e2e exclude Server-side import validation, no browser surface. Covered by tests/Unit/Service/ImportServiceTest.php (testNameLongerThanTheColumnIsRefused).
- **GIVEN** an import chunk with a 255-character name and a 256-character name
- **WHEN** it is committed
- **THEN** the first item is created and the second fails with a message naming the limit

#### Scenario: Type a name that is too long in the extension
- @e2e exclude covered by browser-extension/entrypoints/popup/views/ItemForm.test.tsx::refuses a name of 256 characters, saying at most 255, without a request (extension vitest, run with npm test in browser-extension, run green locally, mutation caught)
- **GIVEN** the extension's item form
- **WHEN** the name has 256 characters
- **THEN** the form says "At most 255 characters" and does not save
