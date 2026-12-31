## ADDED Requirements

### Requirement: A deleted account takes its team folders with it

When a Nextcloud account is deleted, the account-deletion cascade MUST delete every team folder the user owned together with all member rows of those folders, and MUST delete every direct membership row of the user in other users' team folders. The copies of secrets that members already hold are detached from the deleted owner by the share cascade and stay in the members' own vaults.

#### Scenario: Team folders go with their owner
- **GIVEN** a user who owns two team folders, one shared with a member
- **WHEN** the account is deleted
- **THEN** no team folder row and no membership row of those folders remains
- **AND** the user's own membership rows in other team folders are deleted
