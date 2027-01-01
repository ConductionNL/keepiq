# demo-vault Specification

## Purpose
A demo vault for a named demo account, so a demo instance shows Keepiq's screens instead of the lock screen. Created by the change example-set-demo-vault (archived 2026-10-30). Holds two requirements: a demo vault is minted only for a named cast account, and it holds only demo secrets.

## Requirements

### Requirement: A demo vault is minted only for a named cast account

The system MUST mint a vault with the demo master password only for an account named in `demo_vault_owners` when `demo_vault_master_password` is set, the account exists, is not an administrator and has no encryption suite of any status. It MUST NOT change, extend or replace an existing suite.

#### Scenario: The demo employee gets a vault

- **GIVEN** the example set wrote `demo_vault_owners = pieter` and a demo master password
- **AND** pieter has no vault
- **WHEN** the repair steps run
- **THEN** pieter has one active suite that opens with the demo master password
- @e2e exclude covered by tests/Unit/Repair/SeedDemoVaultsTest.php::testANamedAccountGetsTheDemoVault (phpunit; the suite is minted with the configured demo master password)

#### Scenario: An existing vault is left alone
@e2e exclude covered by tests/Unit/Repair/SeedDemoVaultsTest.php::testAnExistingVaultIsNeverTouched (pieter already has a suite: no suite is minted, inserted, updated or deleted and no secret is seeded) (phpunit)

- **GIVEN** pieter already has a vault
- **WHEN** the repair steps run
- **THEN** pieter's suites and secrets are unchanged

#### Scenario: An administrator is refused

- **GIVEN** `demo_vault_owners` names an administrator
- **WHEN** the repair steps run
- **THEN** no suite is minted for that account
- @e2e exclude covered by tests/Unit/Repair/SeedDemoVaultsTest.php::testAdministratorsAndUnknownAccountsAreRefused (phpunit)

### Requirement: A demo vault holds only demo secrets

A demo vault MUST hold only the folders and secrets of `lib/Settings/demo-vault.json`, and every secret value there MUST be made up and say it is a demo value.

#### Scenario: The demo vault lists the demo secrets

- **GIVEN** pieter's demo vault was just minted
- **WHEN** pieter unlocks it with the demo master password
- **THEN** the vault lists the demo secrets in the folders Gemeentebreed, Koppelingen and Webbeheer
- @e2e exclude covered by tests/Unit/Repair/SeedDemoVaultsTest.php::testTheDemoVaultHoldsOnlyDemoValues and ::testANamedAccountGetsTheDemoVault (phpunit; the seeded set is exactly the shipped demo-vault.json in those three folders)
