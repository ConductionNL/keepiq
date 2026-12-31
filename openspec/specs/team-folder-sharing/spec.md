# Team Folder Sharing Specification

**Status**: done

**OpenSpec changes:**
- [team-folder-sharing](../../changes/team-folder-sharing/)

## Purpose

Keepiq can share individual secrets with users and groups, but a team needs to share a whole **folder** (a "team vault") so that every secret inside it — and any added later — is automatically accessible to the team. Because Keepiq's sharing model is per-recipient RSA re-encrypted copies (ADR-003), a team folder is defined as a **membership set** whose changes drive fan-out of the existing per-secret share operation, not a shared symmetric key. Membership propagates with Nextcloud group membership (join → owner-approved add; leave → auto-revoke), and an admin offboarding action cleanly removes a leaver and transfers the secrets they owned. This closes Keepiq's biggest team-collaboration gap versus Bitwarden collections, 1Password shared vaults, Passbolt/Teampass folders, and the long-standing Nextcloud Passwords "share folder / share to group" requests.

## Requirements

### Requirement: Share a folder as a team folder
The system MUST allow a folder's owner — and only the owner — to share an owned folder with Nextcloud users and groups, without creating any shared symmetric key. Access MUST be granted by fanning out per-recipient RSA-encrypted copies of the contained secrets.

#### Scenario: Owner shares a folder


@e2e exclude Covered by tests/Unit/Service/TeamFolderServiceTest.php::testShareFolderCreatesATeamFolderForAnUnsharedFolder (the team-folder record, whose fields hold no folder key) and testRegisterFanOutSharesIdempotent (each copy row carries team_folder_id) (phpunit), and tests/store/teamFolder.fanOut.golden.spec.js 'posts full chunks while encrypting and the rest at the end' (15 secrets x 2 recipients = 30 copies, each encrypted for that recipient's certificate) (vitest).
- GIVEN a user owns a folder containing N secrets
- WHEN the owner shares it with users and groups totalling R eligible recipients
- THEN the system MUST create a team-folder record and up to N×R per-recipient encrypted copies, each linked via `team_folder_id`
- AND no shared symmetric folder key MUST be created

#### Scenario: Non-owner cannot manage the folder
@e2e exclude Server-side refusal; covered by TeamFolderServiceTest::testShareFolderRejectsNonOwner (phpunit).
- GIVEN a recipient of a shared folder who is not its owner
- WHEN they attempt to change its membership
- THEN the system MUST reject the request with a 403/forbidden response

#### Scenario: The fan-out reports every row it skips
@e2e exclude The response shape of the fan-out write; covered by PHPUnit (TeamFolderServiceTest, TeamFolderConfirmationServiceTest).
- GIVEN a fan-out call whose rows include one that cannot be written
- WHEN the server registers the rows
- THEN the response MUST keep `created` and `rows` and add `skipped`, one `{sourceSecretId, targetUserId, reason}` per row not written, so a client can stop retrying it
- AND `reason` MUST be one of `incomplete` (a required field is missing), `not_in_folder` (the source is outside the folder or the target is its owner), `exists` (the share is already there), `not_found` (the source is gone), `no_suite` (the recipient has no active suite), `copy_fields_mismatch` (the row's `encryptedTotp` or `encryptedPasskeys` does not mirror the source's: one the source holds is left out, or one it does not hold is carried) or `not_eligible` (a confirmer's row that fails the confirmer's checks)
- AND a skipped pair stays in the reconcile's missing pairs

### Requirement: Inherited access on add, revoked on removal
The system MUST auto-share a secret to a team folder's current recipients when it is placed in the folder and MUST auto-revoke the folder-derived copies when it is removed or deleted. Fan-out writes MUST be idempotent.

#### Scenario: Add fans out, remove revokes only derived copies
- GIVEN a secret in a shared folder that also has an independent direct share
- WHEN the owner moves the secret out of the folder
- THEN all `team_folder_id`-derived copies MUST be revoked and the independent direct share MUST remain intact

### Requirement: Nested subfolder inheritance
The system MUST share a secret in a subfolder to the union of every ancestor team folder's recipient set. A subfolder MAY widen membership but MUST NOT narrow it below any ancestor's set in v1.

#### Scenario: Subfolder secret inherits ancestor members
@e2e exclude Server-side recipient resolution; covered by TeamFolderServiceTest::testResolveRecipientsUnionsAncestorChain (phpunit).
- GIVEN a shared folder F with members M and a subfolder S of F
- WHEN a secret is added to S
- THEN the secret MUST be shared to all members M of F

### Requirement: Membership propagation with group membership
The system MUST propagate group membership changes to team-folder-derived shares: a user joining a member group MUST require owner approval before inheriting; a user leaving MUST have their team-folder-derived shares auto-revoked.

#### Scenario: Departing member auto-loses access
@e2e exclude Group-membership listener with no UI surface; covered by TeamFolderServiceTest::testGroupLeaveRevokesUnlessStillCovered (phpunit).
- GIVEN user Y holds team-folder-derived shares via membership in group G
- WHEN Y leaves group G
- THEN all of Y's `team_folder_id`-derived shares for that folder MUST be automatically revoked

### Requirement: Approve one waiting member
The team folder owner MUST be able to approve one waiting member at a time (keepiq#747). The team folder dialog MUST list every member who still lacks copies, each with an Approve button next to the bulk "Encrypt and share now". Approve MUST call `POST /api/v1/team-folders/{id}/approve-join` (the owner and coverage check) and then encrypt and share the copies for that member only, so the other waiting members stay held back.

#### Scenario: The owner approves one of two waiting members
@e2e exclude covered by tests/components/TeamFolderDialog.spec.js 'approves one waiting member and holds the other back' (vitest).
- GIVEN members B and C both wait for their copies of team folder T
- WHEN the owner clicks Approve next to B
- THEN `approve-join` MUST be called for B
- AND copies MUST be shared with B only
- AND C MUST still be listed as waiting

### Requirement: Admin offboarding
The system MUST provide a single admin action that, given a leaving user and a successor, revokes the leaver's team-folder-derived shares and transfers the team secrets they owned to the successor via the existing permanent-delegation mechanism. The link shares the leaver holds on a transferred secret pass to the successor with it, in the same transaction; link shares a delegate created stay with that delegate. The system MUST keep the leaver as the maker of a handed-over link share, so a compromise revoke of the leaver still revokes it and one of the successor does not.

#### Scenario: Offboarding revokes and transfers
@e2e exclude An admin operation with no browser check; covered by TeamFolderServiceTest::testOffboardRevokesAndTransfers (phpunit).
- GIVEN a leaving user U who holds derived shares and owns team secrets, and successor S
- WHEN an administrator runs the offboarding action
- THEN every derived share held by U MUST be revoked
- AND each team secret owned by U MUST be transferred to S via a permanent delegation

#### Scenario: The leaver's link shares pass to the successor
- GIVEN a team secret owned by U with a link share U created and a link share delegate D created
- WHEN an administrator offboards U with successor S
- THEN S MUST be able to list and revoke the link share U created
- AND U MUST no longer be able to list or revoke it
- AND the link share D created MUST stay with D
- AND both links MUST keep working for their recipients
- AND a compromise revoke of U MUST revoke the link share U created
- AND a compromise revoke of S MUST NOT revoke it
- @e2e exclude covered by tests/Unit/Db/LinkShareOwnerTransferTest.php::testATransferHandsThePreviousOwnersLinksToTheNewOwner, ::testTheLeaversCompromiseRevokeStillCutsTheLinksTheyMade and ::testTheSuccessorsCompromiseRevokeLeavesTheLinksHandedToThem (offboarding goes through SecretOwnerTransferService: U's link gets S as creator with U as maker, the delegate's link keeps its creator, rows and tokens stay; U's compromise revoke cuts it, S's does not), with tests/Unit/Service/LinkShareServiceTest.php::testListBySecretFiltersByOwner and ::testDeleteByNonOwnerRejected for list and revoke following the creator (phpunit against a real database, run green locally, reassignCreator mutation caught)

### Requirement: Auditable without exposing secret material
The system MUST dispatch typed events for share, unshare, member add, member remove, and offboarding carrying only identifiers — never key material or secret plaintext.

#### Scenario: Fan-out event carries no key material
- GIVEN an owner shares a folder
- WHEN the fan-out completes
- THEN the dispatched event MUST carry only folder id, owner id, member ids, and timestamps
- @e2e exclude covered by tests/Unit/Service/TeamFolderAuditorTest.php::testFolderShared and ::testMemberAdded (the event's metadata is exactly the folder id, or the member type and id; actor and team-folder id as identifiers; no key material) (phpunit, run green locally)

### Requirement: Offboarding removes the leaver's direct team folder memberships

The admin offboarding action (`POST /api/v1/team-folders/offboard`) MUST, after revoking derived shares and transferring owned team secrets, delete every direct `user` membership row of the leaving user in every team folder. It MUST NOT delete a group membership row. The response MUST report the number of removed rows as `membershipsRemoved` and MUST list each group row that still covers the leaver as `stillCoveredByGroups`. The `TEAM_FOLDER_OFFBOARDED` audit event MUST carry the removed row count, the covering group ids and the number of link shares handed to the successor, and no key material.

#### Scenario: Direct membership rows are removed
@e2e exclude An admin operation with no browser check; covered by TeamFolderServiceTest::testOffboardRevokesAndTransfers (phpunit): both direct rows are deleted and membershipsRemoved is 2.

- **GIVEN** leaving user `carol` is a direct member of team folders `Finance` and `Ops`, and successor `dave`
- **WHEN** an administrator runs the offboarding action for `carol` with successor `dave`
- **THEN** no `user` membership row for `carol` MUST remain in `keepiq_team_folder_members`
- **AND** the response MUST report `membershipsRemoved` as 2
- @e2e exclude covered by tests/Unit/Service/TeamFolderServiceTest.php::testOffboardRemovesEveryDirectRowAndCountsThem (carol's two direct rows in two team folders are deleted and membershipsRemoved is 2); the offboarding runs from an admin screen whose UI is covered by the OffboardingSection component specs (phpunit)

#### Scenario: Group coverage is reported, not deleted
@e2e exclude An admin operation with no browser check; covered by TeamFolderServiceTest::testOffboardRemovesDirectRowsAndReportsCoveringGroups (phpunit).

- **GIVEN** leaving user `carol` is also covered by group `finance-team`, which is a member of team folder `Finance`
- **WHEN** an administrator runs the offboarding action for `carol`
- **THEN** the `finance-team` membership row MUST remain
- **AND** the response MUST list `Finance` with group `finance-team` under `stillCoveredByGroups`
- **AND** the "Team offboarding" section MUST show that group as a warning

### Requirement: The fan-out never re-shares to a disabled account

The team folder reconcile (`GET /api/v1/team-folders/{id}/reconcile`) MUST exclude every user whose Nextcloud account is disabled from the recipients and from the missing pairs, even when a membership row still covers that user.

#### Scenario: Disabled leaver in a member group gets no new copy
@e2e exclude Server-side reconcile; covered by TeamFolderServiceTest::testReconcileSkipsDisabledAccount (phpunit).

- **GIVEN** user `carol` is disabled in Nextcloud, still has an active suite, and is covered by group `finance-team` on team folder `Finance`
- **WHEN** the owner of `Finance` opens the team folder dialog and the reconcile runs
- **THEN** the missing pairs MUST NOT contain `carol`
- **AND** the fan-out MUST create no share for `carol`

## User Stories

- As a team lead, I want to share a whole folder with my team so that everyone gets access to all its credentials at once
- As a team lead, I want a secret I add to a shared folder to become available to the team automatically, without re-sharing it manually
- As a team lead, I want to share a folder with a Nextcloud group so that access tracks group membership
- As an owner, I want a new group member's access to require my approval, so I stay in control of who joins
- As an owner, I want a departing group member's inherited access to be cleaned up automatically
- As an administrator, I want a single offboarding action that removes a leaver's access and hands their owned team secrets to a successor

## Acceptance Criteria

- [ ] Only the folder owner can share a folder or change its membership
- [ ] Sharing a folder fans out per-recipient RSA copies of every contained secret — no shared symmetric key
- [ ] Adding a secret to a shared folder auto-shares it; removing it auto-revokes the derived copies only
- [ ] Secrets in subfolders inherit the union of ancestor memberships (widen-only in v1)
- [ ] Joining a member group requires owner approval before inheriting; leaving auto-revokes derived shares
- [ ] Group members without an active EncryptionSuite are skipped silently
- [ ] Fan-out server writes are idempotent; a partial fan-out self-heals on next folder open
- [ ] The admin offboarding action revokes a leaver's inherited access and transfers their owned team secrets via permanent delegation
- [ ] Non-owners cannot manage folders; non-admins cannot offboard (403)
- [ ] Team-folder events are audited with identifiers only — never key material
- [ ] The server never holds plaintext secret material at any step

## Notes

- Introduces `keepiq_team_folders` and `keepiq_team_folder_members` tables plus a nullable `team_folder_id` provenance column on the existing share table (parallel to `group_share_id`).
- Reuses the server-side recipient-copy minting (`DirectShareRegistrar`/`RecipientSecretCopyFactory`), `revokeShare`/`syncUpdate`, `GroupShareService` group-expansion/propagation, and `DelegationService::createDelegation`/`makePermanent` — no new crypto.
- Related ADRs: ADR-001 (own tables), ADR-003 (per-recipient RSA, write-without-read, zero-knowledge).
- Out of scope for v1: shared symmetric folder key, folder co-ownership, per-secret read/write permission grades, subfolder membership narrowing.

### Requirement: A deleted account takes its team folders with it

When a Nextcloud account is deleted, the account-deletion cascade MUST delete every team folder the user owned together with all member rows of those folders, and MUST delete every direct membership row of the user in other users' team folders. The copies of secrets that members already hold are detached from the deleted owner by the share cascade (see the gdpr-compliance spec) and stay in the members' own vaults; no team folder without an owner remains.

#### Scenario: Team folders go with their owner
@e2e exclude An account-deletion cascade with no browser check; covered by tests/Unit/Service/AccountTeamFolderCleanupTest.php::testTheOwnedFoldersTheirMembersAndTheUsersMembershipsAreRemoved (phpunit).
- **GIVEN** a user who owns two team folders, one shared with a member
- **WHEN** the account is deleted
- **THEN** no team folder row and no membership row of those folders remains
- **AND** the user's own membership rows in other team folders are deleted
