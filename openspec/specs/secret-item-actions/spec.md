# secret-item-actions Specification

## Purpose
Clone a secret into a prefilled create dialog, preview an image, PDF or text attachment decrypted in the browser without a download, and print a login or show its password as a QR code after the master password is entered again, without any plaintext reaching the server.

## Requirements

### Requirement: Clone a secret

The system MUST offer a Clone action on a secret the user holds, except passkey items, that opens the create dialog prefilled with the source's type, name followed by " (copy)", address, username, value and additional fields, in the same folder. Saving MUST create a new secret through `POST /api/v1/secrets` with ciphertext encrypted in the browser for the user's own active suite. Attachments, shares, version history and passkey material MUST NOT be copied, and the dialog MUST say so.

#### Scenario: A vault user clones a login

@e2e tests/e2e/workflows/secret-item-actions.spec.ts
- **GIVEN** a vault user viewing their login "Grafana staging" in the secret detail sidebar on /secrets
- **WHEN** the user chooses Clone, changes the address and saves
- **THEN** a new secret "Grafana staging (copy)" exists with its own id and the changed address
- **AND** it has no shares and no attachments
- @e2e covered by tests/e2e/workflows/secret-item-actions.spec.ts 'Clone saves a second item with a new id and no shares' (Playwright, not run in this session)

### Requirement: Preview an attachment in the browser

The system MUST offer a Preview action for attachments whose decrypted content type is `image/png`, `image/jpeg`, `image/gif`, `image/webp`, `application/pdf` or `text/plain`. The preview MUST decrypt the file in the browser and render it from an in-memory object URL in a modal, with PDFs in a sandboxed frame, and MUST revoke the URL when the modal closes. Other types, including SVG, MUST offer Download only. No preview MUST be produced on the server.

#### Scenario: A vault user previews a scanned recovery sheet

@e2e tests/e2e/workflows/secret-item-actions.spec.ts
- **GIVEN** a vault user whose login has a PNG attachment
- **WHEN** the user chooses Preview in the attachments box of the secret detail sidebar
- **THEN** the image is shown in a modal
- **AND** no file is saved to the user's device
- @e2e covered by tests/e2e/workflows/secret-item-actions.spec.ts 'an image attachment previews without a download' (Playwright, not run in this session)

#### Scenario: An SVG attachment is not previewed
@e2e exclude Covered by tests/components/AttachmentPanel.preview.spec.js 'offers Preview for images and text only; SVG and other types keep Download only' and tests/store/attachment.preview.spec.js 'refuses an SVG before anything is fetched or decrypted' (an image/svg+xml attachment offers Download and no Preview) (vitest).

- **GIVEN** an attachment whose content type is `image/svg+xml`
- **WHEN** the attachments box renders
- **THEN** the attachment offers Download and no Preview

### Requirement: Print a login or show its password as a QR code

The system MUST offer Print and Show as QR code actions on a login the user may reveal. Both MUST first verify the master password in the browser with the same proof of knowledge the plaintext export uses. Print MUST render a sheet with the name, address, username and password and open the browser's print dialog. Show as QR code MUST render the password as a QR code in a modal, generated in the browser. Neither MUST include a one-time code seed, and neither MUST send plaintext to the server.

#### Scenario: A vault user shows a Wi-Fi password as a QR code

@e2e tests/e2e/workflows/secret-item-actions.spec.ts
- **GIVEN** a vault user viewing the login "Guest Wi-Fi"
- **WHEN** the user chooses Show as QR code and enters the master password
- **THEN** a QR code of the password is shown in a modal
- @e2e covered by tests/e2e/workflows/secret-item-actions.spec.ts 'Show as QR code shows the code after the master password' (Playwright, not run in this session)

#### Scenario: A vault user prints a login
@e2e tests/e2e/workflows/secret-item-actions.spec.ts
- **GIVEN** a vault user viewing a login
- **WHEN** the user chooses Print and enters the master password
- **THEN** the print sheet holds the name, address, username and password
- **AND** it holds no key material
- @e2e covered by tests/e2e/workflows/secret-item-actions.spec.ts 'the print sheet holds name, address, username and password and no key' (Playwright, not run in this session)

#### Scenario: A wrong master password blocks printing

@e2e tests/e2e/workflows/secret-item-actions.spec.ts
- **GIVEN** a vault user who chooses Print on a login
- **WHEN** the user enters a wrong master password
- **THEN** no print sheet is rendered and the dialog says the password is wrong
- @e2e covered by tests/e2e/workflows/secret-item-actions.spec.ts 'a wrong master password blocks printing' (Playwright, not run in this session)
