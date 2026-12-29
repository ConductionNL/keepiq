# Folder Permission Grades Specification

**Status**: done

**OpenSpec changes:**
- `folder-permission-grades` (2026-07-17) — Read/write permission grades on team-folder membership: a `write` grade authorizes a non-owner to update a folder secret for all recipients via the existing client-side re-encrypt-for-all sync path, server-authorized on the grant; owner keeps membership management; grade changes and non-owner writes audited. Depends on `team-folder-sharing`.

## Purpose

`team-folder-sharing` makes every folder member read-only: a member holds a per-recipient RSA copy and can view it, but only the folder owner (or a delegate) can push a new value to the whole team. Real teams need shared **editable** credentials — rotating a shared service password or CI token — without funnelling every rotation through the owner.

This feature adds a permission grade (`read` default, or `write`) to each team-folder membership. A `write` grade authorizes the member to update a folder secret's value for all recipients. Because Keepiq is zero-knowledge (ADR-003), a `write` grade is **not** a shared key: the writer's browser re-encrypts the new value under every recipient's public certificate and pushes it through the existing sync path, and the server accepts the fan-out only because the writer holds a `write` grant. Envelope crypto is unchanged; the server holds zero plaintext. The owner alone manages membership and grades.

## Requirements

### Requirement: Team-folder membership carries a read, write or manage grade

The system MUST record a `read` (default), `write` or `manage` grade on every team-folder membership, shown in the interface as Viewer, Editor and Manager. A `read` grade MUST grant exactly the access team-folder-sharing grants today. A `write` grade MUST additionally authorize value updates that propagate to all recipients. A `manage` grade MUST include everything `write` allows and MUST authorize membership management within the limits of the requirement "Only the owner governs managers and the folder itself". Only the folder owner, or a member whose effective grade on the folder is `manage`, MUST be able to set or change a grade. Any other member's request MUST be refused as forbidden with `error: manager_only` and the reason, with HTTP status 428 for the same reason as `owner_only`: Nextcloud's OCS layer turns a 403 of an OCS controller into an HTTP 200 envelope.

#### Scenario: New membership defaults to read
<!-- @e2e exclude membership-grade contract on the team-folder API (default grade, 428 refusal, PATCH) -->

- **GIVEN** an owner shares a folder without specifying a grade
- **WHEN** the membership is created
- **THEN** the system MUST set the grade to `read` and the member MUST NOT be able to push a value update to the team

#### Scenario: Non-owner cannot change a grade
<!-- @e2e exclude membership-grade contract on the team-folder API (default grade, 428 refusal, PATCH) -->

- **GIVEN** a member of a shared folder who is not its owner and whose effective grade is `read` or `write`
- **WHEN** they attempt to change any member's grade
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: manager_only`)
- **AND** the member's grade MUST stay as it was

#### Scenario: A manager promotes a viewer to editor
<!-- @e2e exclude membership-grade contract on the team-folder API (default grade, 428 refusal, PATCH) -->

- **GIVEN** a member Olga with grade `manage` on a team folder, and a member Bob with grade `read`
- **WHEN** Olga calls `PATCH /api/v1/team-folders/{id}/members/{memberId}` for Bob with grade `write`
- **THEN** Bob's grade MUST become `write`

### Requirement: A write-grade member may update a folder secret for all recipients
The system MUST allow a `write`-grade member to update a folder secret such that the change reaches the source and every local recipient in one share-save on the copy-editor path. The value MUST be re-encrypted under each holder's public certificate by the writer's client; the server MUST NOT decrypt, re-encrypt, or hold plaintext. Partner shares stay with the owner's next save. A member whose effective grade is `read` holds a view-only copy (user-sharing, "View-Only Copies"): they MUST NOT change its value, neither for every holder nor for their own copy alone.

#### Scenario: Write-grade member rotates a shared credential
<!-- @e2e exclude server-side fan-out transaction over encrypted blobs and its refusals on the secrets API -->
- GIVEN user W holds a `write` grade on a folder containing secret S shared to recipients R
- WHEN W submits a share-save for their copy of S with one re-encrypted blob for the source and for each other copy
- THEN the system MUST update the source and every recipient's copy in one transaction without decrypting any blob

#### Scenario: Read-grade member cannot write
<!-- @e2e exclude covered by tests/Unit/Service/GroupMemberWritesForEveryoneTest.php::testATeamReadMemberCannotSyncAValueUpdate (phpunit: a team folder member with only the read grade sends a value update for every copy; syncUpdate refuses it before any write and no copy is written) and tests/Unit/Service/ShareSync/ShareSyncGuardsTest.php::testAssertWritableRefusesAReadOnlyCopy (phpunit: a read-only copy refuses a write). A server-side refusal on the secrets API with no browser path of its own -->
- GIVEN user V holds a `read` grade on a folder containing secret S
- WHEN V attempts a value update that would propagate to recipients
- THEN the system MUST reject the request and change no recipient's copy

#### Scenario: Read-grade member cannot change their own copy
<!-- @e2e exclude server-side fan-out transaction over encrypted blobs and its refusals on the secrets API -->
- GIVEN user V holds a `read` grade on a folder containing secret S
- WHEN V sends `PUT /api/v1/secrets/{id}` for their copy of S with a new value
- THEN the system MUST answer 428 with `error` `view_only` and leave V's copy unchanged

### Requirement: Effective grade is the highest grade along the ancestor folder chain

The system MUST compute a member's effective grade for a secret or a team folder as the highest grade granted by any ancestor team folder, with `manage` above `write` above `read`. A subfolder MAY raise the grade; it MUST NOT lower it below any ancestor's grade.

#### Scenario: Subfolder raises the effective grade
<!-- @e2e exclude server-side resolution of the effective grade along the folder chain -->

- **GIVEN** folder F grants member M `read`, and subfolder T of F grants M `write`
- **WHEN** the effective grade for a secret in T is resolved for M
- **THEN** it MUST be `write`

#### Scenario: An ancestor manager outranks a subfolder editor
<!-- @e2e exclude server-side resolution of the effective grade along the folder chain -->

- **GIVEN** folder F grants member M `manage`, and subfolder T of F grants M `write`
- **WHEN** the effective grade for T is resolved for M
- **THEN** it MUST be `manage`

### Requirement: Grade changes and non-owner writes are audited
The system MUST dispatch a typed event when a grade changes, and when a membership's use-only flag or end date changes, through a grade change or by adding the member again; the event names the grade, the use-only flag and the end date after the change. The system MUST attribute every non-owner write to the writer. Events MUST carry only identifiers and dates — never key material or plaintext.

#### Scenario: A changed end date is audited
<!-- @e2e exclude audit events dispatched on the server -->
- GIVEN Olga, a manager, and Bob, a Viewer whose membership ends next month
- WHEN Olga adds Bob again with an end date of next week
- THEN a grade-changed audit event MUST be dispatched with the actor set to Olga and Bob's grade, use-only flag and new end date

#### Scenario: Non-owner write attributed to the writer
<!-- @e2e exclude audit events dispatched on the server -->
- GIVEN a `write`-grade member W (not the owner) updates a folder secret
- WHEN the fan-out is accepted
- THEN a secret-updated audit event MUST be dispatched with the actor set to W

### Requirement: Managers keep the membership current

A member with an effective `manage` grade MUST be able to add users and groups as Viewers or Editors (other than a membership that covers a manager, see Only the owner governs managers and the folder itself), remove Viewers and Editors, change a member between `read` and `write`, approve a group join, and run reconcile, on the team folder and its subtree. When a manager adds a member, the manager's browser MUST encrypt each folder secret for the new users from the manager's own recipient copies and post only ciphertext; the system MUST accept those rows under the existing subtree and not-the-owner checks. Secrets the manager holds no copy of MUST be skipped and reported, and MUST appear as missing in the owner's reconcile.

#### Scenario: A manager adds a colleague while the owner is away
@e2e exclude Covered by tests/Unit/Service/TeamFolderServiceTest.php::testAManagersActionsCarryTheManagerAsActor (Olga adds Bob, and the member addition is audited with Olga as actor) (phpunit) and tests/store/teamFolder.fanOut.golden.spec.js "reads a manager's own copy once per source and names an unknown refused source by its id" and 'fans out to one member only when asked' (the new member gets a copy of every secret, decrypted from the manager's own copies and encrypted in her browser) (vitest).

- **GIVEN** a team folder owned by Anna, with Olga as Manager and three secrets that Olga holds copies of
- **WHEN** Olga adds Bob as a Viewer in the team folder dialog
- **THEN** Bob MUST receive a recipient copy of all three secrets, encrypted in Olga's browser
- **AND** the audit trail MUST record Olga as the actor of the member addition

#### Scenario: A missing copy is reported, not faked
<!-- @e2e exclude covered by TeamFolderServiceTest::testAManagerReconcilesFromItsOwnCopies and testAMissingManagerCopyIsReportedToTheOwnerAsMissing (phpunit) -->

- **GIVEN** a manager who holds no copy of one folder secret
- **WHEN** they add a new member
- **THEN** that secret MUST be listed as skipped to the manager
- **AND** the owner's reconcile MUST list the pair as missing

### Requirement: Only the owner governs managers and the folder itself

The system MUST refuse, for a member who is not the owner, setting or clearing the `manage` grade, removing or changing a member whose grade is `manage` (its grade, use-only flag or end date, whether through a grade change or by adding that member again), changing or removing the owner, stopping sharing of the folder, and deleting the team folder. It MUST also refuse, for a member who is not the owner, adding or changing a membership that covers a manager, the caller included: a manager's user membership, or a membership of a group a manager is in or is a subadmin of (a subadmin can add themselves to it later). The managers that count are those of the team folder, of its ancestor team folders and of the team folders nested under it, because a membership of a folder also covers every folder below it. Grants add up, so any such membership would let a manager keep the folder past the use-only flag or end date the owner set; a manager's access stays with the owner. A manager MAY still remove such a membership, since that only narrows access. A manager MUST NOT approve their own group join; the owner does. Group changes made by a Nextcloud admin, or by a user backend outside Nextcloud such as LDAP, are out of scope: whoever controls group membership already controls who a group membership covers. So is a group membership the owner adds for a group whose subadmins include a manager: the owner decides that, and the manager's join still waits for the owner's approval. Membership past its end date grants nothing, also before the background job removes it, so a manager whose end date has passed no longer manages the folder. Their membership still counts as a manager's for the rule above, though: the owner set that end date, so a membership that would cover them again is the owner's to add. A manager MUST be able to remove their own membership. A manager's request to set the `manage` grade, or to change or remove a manager, MUST be refused as forbidden with `error: owner_only` and the reason. Its HTTP status MUST be 428, because Nextcloud's OCS layer turns a 403 of an OCS controller into an HTTP 200 envelope that the browser would read as a success.

#### Scenario: A manager cannot create another manager
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga with grade `manage` and Bob with grade `read`
- **WHEN** Olga tries to set Bob's grade to `manage`
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: owner_only`) and Bob's grade MUST stay `read`
- **AND** Olga's browser MUST show the refusal

#### Scenario: A manager cannot lift their own end date
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga with grade `manage` on a membership that ends tomorrow
- **WHEN** Olga adds herself again without an end date
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: owner_only`) and her membership MUST still end tomorrow

#### Scenario: A manager cannot end another manager's access
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga and Mia, both with grade `manage`
- **WHEN** Olga adds Mia again with an end date of tomorrow, earlier than the one the owner set
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: owner_only`) and Mia's membership MUST stay as it was

#### Scenario: A manager cannot change a group membership that covers them
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga with grade `manage`, and a use-only group membership with an end date for a group Olga is in
- **WHEN** Olga lifts its use-only flag or end date, through a grade change or by adding the group again, or adds a new membership of a group she is in
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: owner_only`) and the membership MUST stay as it was
- **AND** the owner MUST still be able to make that change

#### Scenario: A manager cannot extend another manager's access through a group
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga and Mia, both with grade `manage`, Mia's membership ending tomorrow, and a group `leads` that Mia is in and Olga is not
- **WHEN** Olga adds `leads` without an end date, or lifts the end date of an existing `leads` membership
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: owner_only`) and nothing MUST change
- **AND** Olga's browser MUST NOT offer to change the role of a membership that covers a manager

#### Scenario: A manager cannot add a group she can join herself
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga with grade `manage`, who is a subadmin of group `ops` but not in it
- **WHEN** Olga adds `ops`
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: owner_only`), because she could add herself to `ops` afterwards

#### Scenario: A manager whose end date has passed no longer manages
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga with grade `manage` on a membership whose end date has passed, not yet removed by the background job
- **WHEN** Olga changes a viewer's grade
- **THEN** the system MUST refuse it as for a member who does not manage the folder (HTTP 428, `error: manager_only`)

#### Scenario: A manager cannot cover a manager whose end date has passed
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga and Mia, both with grade `manage`, Mia's membership past its end date
- **WHEN** Olga adds Mia again, as a Viewer without an end date
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: owner_only`)

#### Scenario: A parent folder's manager cannot cover a nested folder's manager
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** team folder P with Olga as `manage`, and team folder C nested under P with Mia as `manage`, ending tomorrow
- **WHEN** Olga adds Mia to P without an end date
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: owner_only`), because a membership of P also covers C

#### Scenario: A manager does not approve their own join
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga with grade `manage`, who has just joined group `ops`, a member of the folder
- **WHEN** Olga approves her own join
- **THEN** the system MUST reject the request with a forbidden refusal (HTTP 428, `error: owner_only`), and her browser MUST NOT offer it
- **AND** the owner MUST still be able to approve it

#### Scenario: A manager cannot unshare the folder
<!-- @e2e exclude API authorization refusal (HTTP 428 owner_only / manager_only) on the team-folder membership routes -->

- **GIVEN** Olga with grade `manage`
- **WHEN** she calls `DELETE /api/v1/team-folders/{id}`
- **THEN** the system MUST reject the request and the team folder MUST remain

#### Scenario: A manager leaves
<!-- @e2e exclude covered by TeamFolderServiceTest::testAManagerLeavingRevokesHerDerivedCopies (phpunit) -->

- **GIVEN** Olga with grade `manage`
- **WHEN** she removes her own membership
- **THEN** the membership MUST be removed and her derived copies revoked as for any member who leaves

## User Stories

- As a team member trusted with a shared service account, I want to rotate its password so that my whole team gets the new value without waiting for the folder owner
- As a folder owner, I want to grant specific members write access while keeping others read-only, so that only trusted people can change shared credentials
- As a folder owner, I want to keep sole control of who is in the folder and at what grade, so that access management stays with me
- As a security officer, I want every shared-credential change attributed to the person who made it, so that rotations are traceable

## Acceptance Criteria

- [ ] Every team-folder membership carries a `read` (default) or `write` grade
- [ ] Only the folder owner can set or change a member's grade
- [ ] A `read` member behaves exactly as under team-folder-sharing (hold a copy, view only)
- [ ] A `write` member can update a folder secret's value; the change propagates to all recipients as per-recipient RSA copies re-encrypted in the writer's browser
- [ ] The server accepts a non-owner fan-out only when the writer holds a `write` grade on an ancestor team folder
- [ ] The server never decrypts, re-encrypts, or holds plaintext at any step
- [ ] A secret's effective grade is the highest grade any ancestor membership grants; subfolders may raise but not lower it
- [ ] Grade changes re-encrypt nothing
- [ ] Grade changes and non-owner writes are audited with identifiers only; non-owner writes are attributed to the writer

## Notes

- Depends on `team-folder-sharing` (owns the `keepiq_team_folder_members` table this feature adds a `grade` column to).
- Out of scope for v1: a `manage`/co-owner grade (membership management stays owner-only), per-field grades, and narrowing a subfolder's grade below an ancestor's.
- Related ADRs: ADR-001 (own tables), ADR-003 (encryption architecture — write-without-read, public certs server-visible, zero server-side plaintext).
