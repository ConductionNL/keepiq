# vault-encryption-details Specification

## Purpose
Show the user, on screen, which algorithms and key sizes protect their vault: the cipher for secret values, how the private key is wrapped under the master password, and what protects backups and link shares.

## Requirements

### Requirement: The user sees what protects the vault

The Encryption section of the user settings MUST state, in plain words with the technical names alongside: the algorithm, hash and key size that encrypt secret values; the algorithm and key derivation, with its iteration count, that protect the private key with the master password; how attachments are encrypted; and the key derivation and cipher that protect encrypted backups, link shares and sends. Every value shown MUST come from the parameters the crypto code exports, not from separate text.

#### Scenario: A security officer fills in a supplier questionnaire
@e2e exclude Covered by tests/components/VaultEncryptionDetails.spec.js 'names the algorithms, key sizes and iteration counts of the code' and tests/components/App.userSettingsRender.spec.js 'shows the active suite and opens the revoke confirmation from its button' (user settings render the encryption details for the active suite, naming RSA-OAEP/SHA-256/4096, AES-256-GCM with PBKDF2-SHA256 at 600,000 iterations, and Argon2id memory/iterations/parallelism for backups and link shares) (vitest).

- **GIVEN** a vault user with an active encryption suite
- **WHEN** the user opens the user settings and the Encryption section
- **THEN** the section says secret values are encrypted with RSA-OAEP, SHA-256, 4096-bit keys
- **AND** it says the private key is protected with AES-256-GCM under a key derived with PBKDF2-SHA256 at 600,000 iterations
- **AND** it names Argon2id with its memory, iterations and parallelism for backups and link shares

#### Scenario: The screen follows the code
@e2e exclude Covered by tests/components/VaultEncryptionDetails.spec.js 'follows a changed parameter without other edits' and tests/vitest/crypto-parameters.spec.js 'follows a changed parameter without other edits' (a raised PBKDF2 iteration count shows as 1,200,000 with no other edit) (vitest).

- **GIVEN** a developer who raises the PBKDF2 iteration count in the crypto code
- **WHEN** the web app is rebuilt
- **THEN** the Encryption section shows the new count without any other edit

### Requirement: The vault certificate shows its key and signature algorithm

The certificate inventory MUST include the key type, key size and signature algorithm of each vault certificate, read by the server from the certificate. The certificates page MUST show them next to the subject and expiry. No private key material MUST be read or shown.

#### Scenario: A vault user inspects their certificate
@e2e exclude Covered by tests/views/CertificateInventoryView.rendered.spec.js 'shows the vault certificate key type, size and signature algorithm' (the /certificates table row shows 'RSA, 4096-bit' and sha256WithRSAEncryption under Key and Signature algorithm) and tests/Unit/Service/CertificateLifecycleServiceTest.php::testParseCaCertificateReadsKeyAndSignatureAlgorithm (the server reads RSA, 4096 and the algorithm from the certificate, no private key) (vitest, phpunit).

- **GIVEN** a vault user on the certificates page at /certificates
- **WHEN** the vault encryption certificates table renders
- **THEN** the user's certificate row shows key type RSA, key size 4096 and its signature algorithm
