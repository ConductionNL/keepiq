---
kind: code
---

# Account deletion removes team folders

## Why

Deleting a user removed their secrets, folders and suite but left every team folder they owned, and the member rows of those folders, behind. A local instance showed 68 team folder rows owned by a deleted user, and the one member kept seeing the folder. Story: ConductionNL/keepiq#3148.

## What changes

- The account-deletion cascade deletes the team folders the user owned together with their member rows, and the user's own membership rows in other folders.
- Copies of secrets that members already hold stay in their vaults. The share cascade already detaches them from the deleted owner (gdpr-compliance), so no extra step is needed and no vault is touched.
- The step runs from `AccountShareCleanupService::removeTeamFolders`, called by `AccountDeletionService` before the user's own secrets and folders are deleted.

## Capabilities

### Modified capabilities
- `team-folder-sharing`: new requirement "A deleted account takes its team folders with it".

## Impact

`lib/Service/AccountTeamFolderCleanup.php` (new), `AccountShareCleanupService`, `AccountDeletionService`. No schema change, no API change.
