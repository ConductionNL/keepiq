# builtin-type-fields Specification

## Purpose
Give each built-in item type its own form: a value field with the type's own label and input, the type's extra fields kept in the encrypted additional fields and shown with translated labels, and the same fields on a secret request and its fill page.

## Requirements

### Requirement: Built-in types carry their own fields

The system MUST give the built-in item types below their own form in the create and edit dialogs, in place of the generic "Secret value" field:

| Type | Value field | Extra fields | Left out |
|---|---|---|---|
| `login` | "Password", masked, required | — | — |
| `certificate` | "Certificate", multi-line, required | Private key (multi-line), Passphrase (masked) | Login |
| `api_key` | "API key", masked, required | API secret (masked) | — |
| `database` | "Password", masked, required | Host, Port, Database | URL; Login is labelled "Username" |
| `ssh_key` | "Private key", multi-line, required | Passphrase (masked); the public key and fingerprint are the `publicKey` and `fingerprint` members of `vault-ssh-key-item` | — |
| `note` | "Note", multi-line, required | — | Login, URL |

The value MUST stay in the secret's `key`, so a certificate stays where `certificate-lifecycle` parses it. A left-out field MUST still be shown in the edit dialog when the secret already holds a value for it, so no stored value becomes unreachable. Extra fields MUST be optional. The other built-in types keep their current forms.

#### Scenario: Creating a certificate
@e2e exclude Covered by tests/dialogs/SecretCreateDialog.builtinFields.spec.js 'asks for a certificate in a text area, with its extra fields and no login', 'needs the certificate before it can be created' and 'saves the certificate as the value and the private key under its fixed name' (multi-line Certificate field, Private key and Passphrase, no Login; Create disabled until filled; multi-line PEM saved as key) (vitest).

- **GIVEN** a vault user in the create dialog
- **WHEN** they pick the Certificate type
- **THEN** a multi-line "Certificate" field replaces "Secret value", with Private key and Passphrase below it and no Login field
- **AND** Create stays disabled until the Certificate field holds a value
- **AND** the pasted PEM block is saved with its line breaks as the secret's `key`

#### Scenario: Editing a database connection that already has a URL
@e2e exclude Covered by tests/dialogs/SecretEditDialog.typedFields.spec.js 'shows a database URL with its value next to Host, Port and Database' (the edit dialog of a Database secret with a stored url renders URL (optional) with that value beside Host, Port and Database) (vitest).

- **GIVEN** a Database secret whose `url` holds a value
- **WHEN** its owner opens the edit dialog
- **THEN** the URL field is shown with its value next to Host, Port and Database

### Requirement: The create dialog marks the value as required

The create dialog MUST mark the secret's value field as required, with the "(required)" marker the type's own required fields carry and the input's `required` attribute, for every type that shows it, because Create stays disabled without a value.

#### Scenario: Creating a login
@e2e exclude Covered by tests/dialogs/SecretCreateDialog.builtinFields.spec.js 'asks a login for its password, marked as required' (label Password (required), Create disabled until a value) (vitest).

- **GIVEN** a vault user in the create dialog
- **WHEN** they pick the Login type
- **THEN** the value field is labelled "Password (required)"
- **AND** Create stays disabled until it holds a value

### Requirement: Built-in field values keep a fixed name

The system MUST store a built-in type's extra field values in the encrypted additional fields under the field's fixed English name ("Private key", "Passphrase", "API secret", "Host", "Port", "Database"), whatever the user's language, and MUST show them with a translated label. An empty extra field MUST NOT be stored.

#### Scenario: A Dutch user saves a private key
@e2e exclude Covered by tests/components/builtinTypeFields.dutch.spec.js 'stores it under "Private key" and shows it as Privésleutel' (with the Dutch catalogue value, the merged additional fields hold the key under 'Private key', the field's displayLabel that the detail sidebar shows is 'Privésleutel', and the edit dialog's typed form labels it 'Privésleutel') (vitest).

- **GIVEN** a vault user whose language is Dutch
- **WHEN** they save a certificate with a private key
- **THEN** the additional fields hold it under "Private key"
- **AND** the detail sidebar and the edit dialog show it under the Dutch label

### Requirement: The detail sidebar shows the fields of the type

The detail sidebar MUST show a multi-line value or extra field with its line breaks once revealed, and MUST show a certificate at once, without a show/hide toggle, because it is public by design, unless its value holds a PEM private key block, as a bundle saved with its key does, or the item asks for the master password again before a reveal; then it MUST be masked behind a toggle, in the sidebar and in the create and edit dialogs alike. It MUST show the type's extra fields in the value's box, below the value and in the type's order, and MUST mask a masked or multi-line one until it is revealed, as it masks the value. Only the additional fields the type does not define MUST be listed under "Additional fields", below the type's fields, each as a label above the value, keeping its line breaks.

#### Scenario: Opening a certificate
@e2e exclude Covered by tests/components/SecretDetailSidebar.builtinFields.spec.js 'shows a certificate at once and masks its private key and passphrase' (certificate multi-line and always shown, private key multi-line and masked, passphrase masked, only owner fields under Additional fields) (vitest).

- **GIVEN** a Certificate secret with a private key and a passphrase
- **WHEN** its owner opens it in the detail sidebar
- **THEN** the certificate is shown with its line breaks and no show/hide toggle
- **AND** the private key and passphrase are shown below it in the same box, masked until they are revealed, and the private key keeps its line breaks once revealed
- **AND** "Additional fields" lists only the fields the owner added themselves

#### Scenario: Opening a certificate saved with its private key
@e2e exclude Covered by tests/components/SecretDetailSidebar.builtinFields.spec.js 'masks a certificate that holds a private key, as one saved before it had its own field' and tests/dialogs/SecretEditDialog.typedFields.spec.js 'masks a certificate saved with its private key, as the sidebar does' (masked in sidebar and edit dialog) (vitest).

- **GIVEN** a Certificate secret whose value holds the certificate and a `-----BEGIN PRIVATE KEY-----` block
- **WHEN** its owner opens it in the detail sidebar or in the edit dialog
- **THEN** the value is masked until they choose Show

### Requirement: A request always asks for the required fields of its type

The request dialog MUST list a type's fields with the type's own labels, for a fresh request by the picked type and for any other request by the secret's type. A required value field of a type in the table above MUST be ticked and locked, so the request always asks for it; a field the secret already holds stays unlocked on a plain request, so the dialog never compels an overwrite. Left-out fields MUST NOT be offered.

#### Scenario: Requesting a new certificate
@e2e exclude Covered by tests/dialogs/SecretRequestCreateDialog.spec.js 'asks for a certificate with the certificate ticked and locked' (Certificate ticked and locked, Private key and Passphrase unticked, no Login) (vitest).

- **GIVEN** a vault user creating a fresh request
- **WHEN** they pick the Certificate type
- **THEN** "Certificate" is listed ticked and cannot be unticked
- **AND** Private key and Passphrase are listed unticked, and Login is not listed

### Requirement: The fill page shows the fields of the requested type

The public request answer MUST name the type of the secret the request fills when it is a system type, and nothing else about it. A custom type's name is free text its owner chose and the fill page has no form for it, so the answer MUST NOT name it. The fill page MUST label each requested field as the request dialog did, render a multi-line field as a text area that keeps line breaks, and mask a masked field, in the inputs and in the summary after submitting.

#### Scenario: Filling a certificate request
@e2e exclude Covered by tests/views/SecretRequestFill.spec.js 'asks for a certificate in text areas that keep its lines' (Certificate and Private key are text areas with those labels; the pasted PEM blocks are encrypted and posted with their line breaks, the key inside the additional-fields blob under 'Private key') (vitest).

- **GIVEN** a request for a certificate's Certificate and Private key fields
- **WHEN** the recipient opens the fill link
- **THEN** both fields are text areas labelled "Certificate" and "Private key"
- **AND** the PEM blocks they paste are delivered with their line breaks
