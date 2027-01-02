# User Sharing Specification

**Status**: in-progress

**OpenSpec changes:**
- `implement-user-sharing` (2026-03-31) — Full implementation: user/group sharing, sync-on-update, notifications, share requests, delegation

## Purpose

A user can share a secret with another Nextcloud user or with a Nextcloud user group. Because encryption is asymmetric, sharing works by creating an encrypted copy of the secret using the recipient's public certificate. Both the original and all shared copies stay in sync: when the owner, a delegate or a recipient who holds a write grade on it updates the secret, the change is written back to all copies. Any other recipient's copy is view-only.

Group sharing expands statically to individual shares at share time. When new members join a group, the owner is notified and asked to approve adding those who don't hold a copy yet. When members leave a group, their group-derived shares are automatically revoked. A direct share is never created or removed by a change in group membership. What its holder may do with their copy does follow membership, though: a holder who is in a group the secret is shared with in full saves for everyone, also when they joined that group after their copy was made. The owner is then told, with nothing to approve (see `sharing-group`).

## Data Model

### ShareTarget (user-to-user)

Stored in `keepiq_share_targets` and carried by the `ShareTarget` entity. The first drafts of this spec called it `SecretShare`; no class has carried that name since.

| Field | Type | Encrypted | Notes |
|-------|------|-----------|-------|
| `id` | UUID | No | Primary key |
| `source_secret_id` | FK | No | The original secret being shared |
| `target_user_id` | string | No | Nextcloud user ID of the recipient |
| `secret_id` | FK | No | The encrypted copy in the recipient's vault — server-minted, owned by the recipient, and unique across shares |
| `group_share_id` | FK | No | Nullable — set if this share was created from a GroupShare; null for direct shares |
| `created_at` | datetime | No | |

The recipient's copy is itself a full `Secret` row, encrypted with the recipient's EncryptionSuite. The `ShareTarget` links the two. The copy is minted by the server when the share is registered — its owner is always the recipient — so `secret_id` is never a client-supplied value, and a unique index on the column keeps any two shares from pointing at the same copy.

A `group_share_id` allows the system to identify which shares originated from a group share, enabling automatic revocation when a user leaves the group and targeted notifications when a new member joins.

### GroupShare

Tracks that a secret has been shared with a Nextcloud user group. One record per secret-group combination.

| Field | Type | Encrypted | Notes |
|-------|------|-----------|-------|
| `id` | UUID | No | Primary key |
| `secret_id` | FK | No | The secret being shared with the group |
| `group_id` | string | No | Nextcloud group ID |
| `created_by` | string | No | Nextcloud user ID of the owner who created the share |
| `created_at` | datetime | No | |

### SecretDelegation

Tracks ownership delegation of a secret. Multiple active delegations per secret are allowed; all delegates hold co-owner rights simultaneously.

| Field | Type | Encrypted | Notes |
|-------|------|-----------|-------|
| `id` | UUID | No | Primary key |
| `secret_id` | FK | No | The secret being delegated |
| `original_owner_id` | string | No | Nextcloud user ID of the original owner |
| `delegated_to` | string | No | Nextcloud user ID of the delegate |
| `delegated_at` | datetime | No | When delegation was created |
| `initiated_by` | string | No | User ID of who created the delegation (may differ from original_owner_id for admin power grabs) |
| `is_permanent` | bool | No | false = temporary (owner can reclaim); true = permanent (owner's suite was revoked/deleted) |
| `made_permanent_at` | datetime | No | Null while temporary |

## Requirements

### Requirement: Share a Secret
The system MUST allow a user to share a secret they own with another Nextcloud user who has an active EncryptionSuite. The secret's owner or an ACTIVE delegate of it (SecretDelegation) MAY create the share; no one else can. `register-batch` and group-share create apply the same owner-or-delegate check, so a delegate can create both a direct share and a group share, and a plain recipient can create neither. Delegation does not widen who may share: only an active delegate qualifies.

Both paths share only an ORIGINAL secret as the source. A received copy — a secret that is itself some share target's recipient secret — MUST be refused as a source, which enforces at creation the "Recipients MUST NOT be able to share a secret directly" rule below: a recipient who owns their copy still cannot re-share it. The one exception is a caller who holds the copy and is an active delegate of its source: the copy resolves to the source, and every minted row hangs on the source. A delegate shares with the owner's authority but keeps their own copy's limits, whether they name their copy or the source: when that copy is use-only, expiring or read-only, or when they hold no copy of the source (revoked or expired) or more than one, the direct, group and link paths MUST refuse, so a restricted or ended grant can never mint a full, unrestricted copy. A delegate other than the owner needs at least one grant on the copy that is on its own neither use-only nor expiring; grants are not combined for this, so a full grant that ends plus a permanent use-only one cannot mint a full copy, and a grant past its end date counts for nothing even before the expiry job removes it. The same rules guard changing a restriction: a delegate whose own copy may not be shared onward MUST NOT change any share's restriction (`PATCH /shares/{id}`), and a delegate MUST NOT change a share made to themselves or the restriction of a group share that reaches them. On the link path a delegate may name only their own copy; another recipient's copy is not found. This creation-time refusal covers `register-batch`, group shares, link shares, delegations (Ownership Delegation) and partner shares; on the partner path it has no delegate exception and answers 400 `not_shareable` (see `federated-sharing`). The team-folder fan-out does not apply it yet, so a plain recipient can still send their full copy out through it (a follow-up).

#### Scenario: Share with valid recipient
@e2e tests/e2e/workflows/user-sharing.spec.ts
- GIVEN user A owns a secret and user B has an active EncryptionSuite
- WHEN user A shares the secret with user B
- THEN the system MUST create an encrypted copy of the secret in user B's vault using user B's public certificate
- AND create a ShareTarget linking the original to the copy

#### Scenario: Active delegate creates a share
@e2e exclude Server-side registration; covered by DirectShareRegistrarTest::testAnActiveDelegateMayRegisterAShare and GroupShareServiceTest::testCreateGroupShareAllowsAnActiveDelegate (phpunit).
- GIVEN user A owns a secret and user D holds an active delegation on it
- WHEN user D registers a direct share or a group share of the secret
- THEN the system MUST create the share exactly as it would for the owner, minting each recipient's copy server-side
- AND when D names their own received copy of the secret, the share MUST be created on A's secret, so the minted row's source is A's secret
- AND a user who is neither the owner nor an active delegate MUST be refused on both paths

#### Scenario: A recipient may not re-share their copy
@e2e exclude Server-side refusal on every path; covered by DirectShareRegistrarTest::testAReceivedCopyMayNotBeSharedOnward, GroupShareServiceTest::testCreateGroupShareRefusesAReceivedCopyAsSource and FederatedShareSendTest::testAReceivedCopyIsNotSharedWithAPartner (phpunit).
- GIVEN user B holds a shared copy of A's secret and is neither the owner nor an active delegate
- WHEN B uses that copy as the source of a direct share, a group share or a partner share
- THEN every path MUST refuse it, because a received copy is never a share source

#### Scenario: A delegate's restricted copy cannot mint a full copy
@e2e exclude Server-side refusal on every path; covered by DirectShareRegistrarTest::testADelegateWithARestrictedCopyIsRefused, GroupShareServiceTest::testCreateGroupShareRefusesADelegateWithARestrictedCopy and LinkShareServiceTest::testADelegateNamingTheSourceIsJudgedOnTheirOwnRestrictedCopy (phpunit).
- GIVEN user D holds an active delegation on A's secret but D's own copy of it is use-only, expiring or read-only, or D holds no copy of it, or two, or none of the grants reaching D's copy is unrestricted on its own (for example a full share that ends plus a permanent use-only group share)
- WHEN D creates a direct share, a group share or a link share of the secret
- THEN all three paths MUST refuse the share as restricted, so a restricted or ended grant cannot mint a full copy

#### Scenario: A delegate cannot lift a restriction to escape their own
- GIVEN user D holds an active delegation on A's secret and a use-only copy of it, and user B holds a use-only share of it
- WHEN D changes the restriction of their own share, or of B's share, through `PATCH /shares/{id}`
- THEN both changes MUST be refused and both copies MUST stay use-only
- AND when D's copy is full, D MAY change B's restriction but still MUST NOT change their own
- @e2e exclude covered by tests/Unit/Service/ShareServiceTest.php::testADelegateCannotLiftTheirOwnUseOnlyShare, ::testADelegateWithAUseOnlyCopyCannotLiftAnotherRecipientsShare, ::testADelegateCannotChangeAShareMadeToThem and ::testADelegateWithAFullCopyMayChangeAnotherRecipientsShare (phpunit)

#### Scenario: Share with user without EncryptionSuite
@e2e tests/e2e/workflows/user-sharing-ui.spec.ts
- GIVEN user B has never opened Keepiq and has no EncryptionSuite
- WHEN user A attempts to share a secret with user B
- THEN the system MUST return an error indicating the recipient has no encryption suite

#### Scenario: A copy must carry the source's TOTP seed and passkeys
@e2e exclude A server-side refusal of a register-batch row; covered by PHPUnit (DirectShareRegistrarTest).
- GIVEN user A's secret holds a `totp` value and no `passkeys`
- WHEN a direct share or a group share row for user B leaves out `encryptedTotp`, or carries an `encryptedPasskeys`
- THEN that row MUST be reported with status `copy_fields_mismatch` and no copy or share row is written
- AND the other rows of the batch are handled as usual, as with any other per-row status

### Requirement: Sharing With A New Party Requires A Verified Key Proof
A session alone MUST NOT be able to add a new party who then receives a secret and every later value of it through sync (keepiq#818). The risky sharing shapes MUST carry a verified vault-key proof (a signature with the caller's active suite key over a single-use, purpose-bound challenge), enforced by `#[VaultKeyProofRequired]` and VaultKeyProofMiddleware:

- `POST /api/v1/shares/register-batch` (purpose `share-register-batch`), on every call. This is the only route that creates a user-to-user share: it mints the recipient's copy server-side, so there is no per-recipient exemption — every share carries a proof.
- `POST /api/v1/secrets/{secretId}/delegations` (purpose `delegation-create`, bound to `secretId` and `delegatedTo`) and `POST /api/v1/secrets/{secretId}/delegations/handover` (purpose `delegation-handover`, bound to `secretId`).

A missing or invalid proof MUST be refused with `428` and `error: key_proof_required` before the share or delegation is written (not `403`: Nextcloud's OCS layer turns a `403` of an OCS controller into an HTTP `200` envelope, so a refused first share read as a success), and audited as `KEY_PROOF_REFUSED`. The web client asks for the master password through one app-wide prompt, checks it against the session's key envelope, and asks once per bulk run.

#### Scenario: Batch registration and delegations always need a proof
@e2e exclude Covered by PHPUnit SharingKeyProofGuardTest and vitest on BulkShareDialog and the delegation store.
- GIVEN any user with an unlocked vault
- WHEN they register a batch of shares, create a delegation or take over a secret as vault admin without a vault-key proof
- THEN the request MUST be refused with `428` and `error: key_proof_required`
- AND no share target or delegation MUST be written

### Requirement: Recipient Shareability Lookup
Sharing requires the recipient's public certificate, so a client MUST be able to
learn, before it attempts a share, which of a set of candidate users can receive
one. The system MUST expose a lookup taking a caller-supplied list of user ids
and returning, for each, whether that user has an active EncryptionSuite and if
so their certificate.

The lookup MUST be a probe, never an enumeration: it MUST answer only about ids
the caller names, and the system MUST NOT expose any endpoint listing the users
who hold a suite. Certificates are public keys and safe to distribute, but the
set of users holding one is a membership disclosure gated by no sharing
permission.

A user who does not exist and a user with no active EncryptionSuite MUST be
reported identically, so the lookup cannot be used as a user-existence oracle.

Where a user has more than one active suite — which is normal for the duration
of a compromise-recovery migration — the lookup MUST return the NEWEST, matching
single-recipient resolution. Returning the older one would hand back the
certificate the owner is migrating away from, producing a copy the recipient
cannot open.

The number of DISTINCT recipients one lookup may cover MUST be bounded, and a
request exceeding the bound MUST be refused rather than truncated. The bound
counts recipients, not submitted entries: a list naming the same person twice
asks about one person. Deduplication MUST NOT be quadratic in the number of
entries, so that reaching the bound check costs work proportional to what was
actually asked.

Results MUST carry the user id they describe, and callers MUST correlate by
that id rather than by position: duplicate and malformed entries are dropped,
so the result may be shorter than the request. Returning the surviving ids in
first-seen order is a convenience, not a positional guarantee.

#### Scenario: Mixed candidates answered in one request
@e2e exclude Machine-to-machine lookup with no UI surface of its own; covered by ShareControllerTest.
- GIVEN user B has an active EncryptionSuite and user C does not
- WHEN a client looks up both B and C
- THEN the response MUST report B as shareable with their certificate
- AND report C as not shareable, without a certificate

#### Scenario: Unknown user is indistinguishable from one without a suite
@e2e exclude Machine-to-machine lookup with no UI surface of its own; covered by ShareControllerTest.
- GIVEN no user "nobody" exists and user C exists without an EncryptionSuite
- WHEN a client looks up both
- THEN both MUST be reported not shareable with the same reason

#### Scenario: Newest suite wins during a migration
@e2e exclude Machine-to-machine lookup with no UI surface of its own; covered by EncryptionSuiteMapperTest.
- GIVEN user B has two active EncryptionSuites from an in-flight compromise recovery
- WHEN a client looks up B
- THEN the certificate returned MUST be that of the most recently created suite

#### Scenario: Results are correlated by id, not position
@e2e exclude Machine-to-machine lookup with no UI surface of its own; covered by ShareControllerTest.
- WHEN a client submits a list containing duplicate and empty entries
- THEN each result MUST name the user it describes
- AND the result list MAY be shorter than the submitted list

#### Scenario: Oversized request refused
@e2e exclude Machine-to-machine lookup with no UI surface of its own; covered by ShareControllerTest.
- WHEN a client submits more ids than the bound allows
- THEN the request MUST be refused, and no lookup performed

### Requirement: Recipient Search Marks Who Cannot Receive a Share
The share dialog's recipient field MUST search Nextcloud users through Nextcloud's own sharee search, so it offers exactly the users the instance lets the owner share with. Each result MUST be marked when that user cannot receive a share yet because they hold no active EncryptionSuite (keepiq#37).

The marks MUST come from an endpoint that takes the search term and the user ids of one result page (at most 25) and answers, per id, whether that user holds an active suite. The endpoint MUST rerun the sharee search for the term as the caller and MUST answer only about ids that search returns: an id the caller could not have found through sharee search is left out of the answer and is never looked up. There MUST NOT be an endpoint that lists the users who hold a suite.

#### Scenario: Users without a vault are marked
@e2e tests/e2e/workflows/user-sharing-recipient-marks.spec.ts
- GIVEN user A searches "al" and the sharee search returns alice, who has a suite, and albert, who does not
- WHEN the share dialog shows the results
- THEN alice MUST be selectable
- AND albert MUST be shown as not able to receive a share yet, and MUST NOT be selectable

#### Scenario: No answer about a user the search does not return
@e2e exclude Refusal of a crafted request; covered by RecipientStatusControllerTest::testAnswersNothingForUsersTheSearchDoesNotReturn.
- GIVEN user carol holds a suite but the sharee search for "al" does not return her for user A
- WHEN user A asks the endpoint about "carol" with the term "al"
- THEN the answer MUST NOT contain carol
- AND the system MUST NOT look up carol's suite

#### Scenario: More than one page is refused
@e2e exclude Input bound; covered by RecipientStatusControllerTest::testRefusesMoreThanOnePageOfUsers.
- GIVEN a request naming 26 distinct user ids
- WHEN it reaches the endpoint
- THEN the system MUST refuse it with 400

### Requirement: Sync on Update
When the owner, or a recipient allowed to write the source, updates the value, login or additional fields of a shared secret, the change MUST reach every copy in the same request, through `PUT /api/v1/secrets/{id}/share-save`. The browser MUST encrypt the change for each holder's certificate; the server MUST NOT decrypt or re-encrypt anything. Any other recipient's copy is view-only (see "View-Only Copies").

#### Scenario: Owner updates shared secret
@e2e tests/e2e/workflows/share-save.spec.ts
- GIVEN a secret is shared with one or more users
- WHEN the owner updates the secret's value
- THEN the browser MUST encrypt the updated value for each recipient and send it with the owner's own change in one share-save
- AND each recipient's copy MUST hold the new value once the request succeeds

#### Scenario: Recipient updates shared secret
@e2e tests/e2e/workflows/share-save.spec.ts
- GIVEN a secret has been shared with user B, who holds a write grade on it: a `write` or `manage` team-folder grade, or membership of a group the secret is shared with in full (not use-only)
- WHEN user B updates their copy of the secret
- THEN the browser MUST encrypt the updated value for the original owner and all other recipients and send it in one share-save
- AND a recipient without a write grade MUST NOT be able to change the value of their copy (see "View-Only Copies")

#### Scenario: Only the changed fields reach the copies
@e2e tests/e2e/workflows/share-save.spec.ts
- GIVEN a shared secret with a login and additional fields
- WHEN the owner changes only the password
- THEN each copy MUST receive only the new password, and its login and additional fields MUST stay as they were

### Requirement: View-Only Copies
A received copy is view-only for its holder unless they may write its source: as its owner or a delegate, with an effective `write` or `manage` grade on a team folder that holds it, or as a member of a group the source is shared with through a full group share that has not expired (see `sharing-group`). A team-folder Viewer (`read`), a recipient of a direct share only, and a member of a group whose share is use-only or expired hold view-only copies. The system MUST refuse a change of the value, login or additional fields of a view-only copy and change nothing, whether it comes through `PUT /api/v1/secrets/{id}`, `POST /api/v1/versions/{id}/restore`, `PUT /api/v1/secrets/{id}/share-save` or a fill of a secret request for that copy. A field sent with the value already stored is not a change. The update and the restore MUST answer HTTP 428 with `code` and `error` set to `view_only` and the message "Shared with you to view only. Ask its owner for edit rights to change it." A change of any other field, such as the folder, MUST still save. A suite migration re-seals the copy under its holder's new key with values encrypted in their browser; the server can't tell a re-seal from a new value, so it doesn't check it.

The web app MUST read the copy's write-context to tell a view-only copy apart. On a view-only copy it MUST NOT offer Edit, a version restore, a version comparison or asking for new values, MUST say "Shared with you to view only. Ask its owner for edit rights to change it.", and MUST keep moving it to a folder, starring, archiving, tagging and deleting it. Its edit dialog MUST NOT save, so the web app offers no way to change its name or URL either, as on a read-only copy from another organisation. A share-save of a view-only copy MUST be refused in the browser before anything is sent.

#### Scenario: A direct-share recipient cannot change the value
@e2e tests/e2e/workflows/share-save.spec.ts
- GIVEN a secret Alice shared directly with Bob
- WHEN Bob sends `PUT /api/v1/secrets/{id}` for his copy with a new value
- THEN the system MUST answer 428 with `error` `view_only` and leave Bob's copy, Alice's secret and every other copy unchanged

#### Scenario: A view-only holder still files their copy
@e2e tests/e2e/workflows/share-save.spec.ts
- GIVEN a secret Alice shared directly with Bob, and a folder of Bob's
- WHEN Bob moves his copy to that folder and archives it
- THEN the system MUST store the new folder and the archive, and the value MUST stay as Alice saved it

#### Scenario: A team-folder Viewer sees no Edit
@e2e exclude Covered by tests/Unit/Service/ShareSync/ShareWriteContextTest.php::testReadOnlyTeamGradeWinsOverAReadCopy (a read team-folder grade is the copy's effective grade) (phpunit) and tests/components/SecretDetailSidebar.viewOnlyCopy.spec.js 'with grade read shows the note and no edit, restore or new request' (no Edit, no version restore, no Ask for new values, and 'Shared with you to view only.') (vitest).
- GIVEN user V holds a `read` grade on a team folder containing secret S
- WHEN V opens their copy of S
- THEN the detail view MUST NOT show Edit, Restore or "Ask for new values"
- AND it MUST say that the secret is shared with V to view only

### Requirement: A value change of a shared secret goes through the share-save
The plain update `PUT /api/v1/secrets/{id}` and the version restore `POST /api/v1/versions/{id}/restore` write one row. They MUST refuse a change of `key`, `login`, `additionalFields`, `totp` or `passkeys` and change nothing when the row is a received copy, or when it is a source with a live copy or an active partner share. Such a change goes through `PUT /api/v1/secrets/{id}/share-save`, which writes every copy in the same transaction; a restore does so with `restoredFrom`. A field sent with the value already stored is not a change, nor is a TOTP or passkeys a restored version does not hold, and a change of any other field, such as the name or the folder, MUST still save. The refusal MUST answer 409 with `error` and `code` set to `share_save_required`, and a message the user can act on: "This item is shared, and every copy must change with it. Update the app, or make the change in the web app." A share row of the row, or of one of its copies, that the share quarantine scan cannot judge yet MUST be refused with `share_scan_pending`. A copy whose holder may only view it keeps the `view_only` refusal of "View-Only Copies". A fill of a secret request writes values sealed to the requester alone and is outside this requirement. The web app, the browser extension and the mobile apps send every value change through the share-save (keepiq#1300).

#### Scenario: An owner's plain update of a shared secret's value
@e2e exclude API-only refusal; covered by ShareSaveRequiredGuardTest::testAValueChangeOfASourceWithACopyIsRefused and SecretUpdateControllerTest::testAValueChangeOfASharedSecretAnswers409ShareSaveRequired (phpunit).
- GIVEN a secret Alice shared with Bob
- WHEN Alice sends `PUT /api/v1/secrets/{id}` for her secret with a new `key`
- THEN the system MUST answer 409 with `error` `share_save_required` and leave Alice's secret and Bob's copy unchanged

#### Scenario: A plain update of a secret shared only with a partner organisation
@e2e exclude API-only refusal; covered by ShareSaveRequiredGuardTest::testOnlyAnActivePartnerShareRefusesTheValueChange (phpunit).
- GIVEN a secret Alice shared with nobody in her organisation and with a partner recipient, whose partner share is active
- WHEN Alice sends `PUT /api/v1/secrets/{id}` with a new `login`
- THEN the system MUST answer 409 with `error` `share_save_required` and change nothing

#### Scenario: A team-folder Editor's plain update of their copy
@e2e exclude API-only refusal; covered by ShareSaveRequiredGuardTest::testAValueChangeOfAWritersCopyIsRefused (phpunit).
- GIVEN user E holds a `write` grade on a team folder containing secret S
- WHEN E sends `PUT /api/v1/secrets/{id}` for their copy of S with a new `login`
- THEN the system MUST answer 409 with `error` `share_save_required` and leave every row of S unchanged

#### Scenario: A restore of a shared secret's older value
@e2e exclude API-only refusal; covered by SecretVersionServiceTest::testARestoreOfASharedSourcesValueIsRefusedUntouched and SecretVersionControllerTest::testARestoreOfASharedValueAnswers409ShareSaveRequired (phpunit).
- GIVEN a secret Alice shared with Bob, with an older version holding another `key`
- WHEN Alice sends `POST /api/v1/versions/{id}/restore` for that version
- THEN the system MUST answer 409 with `error` `share_save_required`, snapshot nothing and leave every row unchanged

#### Scenario: A plain update of an unshared secret or of a name
@e2e exclude API-only acceptance; covered by ShareSaveRequiredGuardTest::testAnUnsharedValueOrANameStillSaves (phpunit).
- GIVEN a secret Alice shared with nobody, and a secret she shared with Bob
- WHEN Alice changes the first one's `key`, and the second one's name, through `PUT /api/v1/secrets/{id}`
- THEN both changes MUST save

#### Scenario: The stored value sent again with a new name
@e2e exclude API-only acceptance; covered by ShareSaveRequiredGuardTest::testUpdateAloneGuardsOnlyAChangedValue (phpunit).
- GIVEN a secret Alice shared with Bob
- WHEN Alice sends `PUT /api/v1/secrets/{id}` with a new name and the `key` ciphertext already stored
- THEN the name MUST save

#### Scenario: A copy the share quarantine scan has not judged yet
@e2e exclude API-only refusal; covered by ShareSaveRequiredGuardTest::testACopyTheScanCannotJudgeWaitsForTheScan (phpunit).
- GIVEN a secret Alice shared with Bob, whose share row the share quarantine scan cannot judge yet
- WHEN Alice sends `PUT /api/v1/secrets/{id}` with a new `key`
- THEN the system MUST answer 409 with `share_scan_pending` and change nothing

### Requirement: Share with Group (Static Expansion)
The system MUST allow a secret owner to share a secret with a Nextcloud user group. At the moment of sharing, the system MUST create an individual ShareTarget (with `group_share_id` set) for each current member of the group who has an active EncryptionSuite. A GroupShare record MUST be created to track the relationship.

Members without an active EncryptionSuite are skipped at expansion time. No error is returned for skipped members.

#### Scenario: Share with group
@e2e tests/e2e/workflows/user-sharing.spec.ts
- GIVEN a user owns a secret and a Nextcloud group G has N members with active EncryptionSuites
- WHEN the owner shares the secret with group G
- THEN N ShareTargets MUST be created (one per eligible member), each with `group_share_id` referencing the GroupShare
- AND a GroupShare record MUST be created for the secret-group pair

### Requirement: New Group Member — Owner Notification
When a new user joins a Nextcloud group that has a GroupShare for one or more secrets, the secret owner MUST be notified for each affected secret and asked to approve adding the new member, unless the new member already holds a copy of that secret (see below).

This follows the same pattern as the share request mechanism: the owner approves or denies; the system acts on their decision.

Notification content:
- Body: "User *{X}* joined group *{G}* — share *{secret}* with them?"
- Actions: Approve / Deny

On approval: a new ShareTarget is created for X (with `group_share_id` set), and X is notified of the new share.
On denial: no share is created. The GroupShare remains active for future members.

A user who already holds a copy of the secret when they join, for example through a direct share, gets no second share and the owner is not asked to approve anything. When joining lets their copy save for everyone, as `sharing-group` requires from the moment they are in the group, the owner MUST instead get the `group_member_gained_write` notification, without Approve or Deny: "*{X}* joined the group *{G}* and can now change *{secret}* for everyone it is shared with. Revoke their share to stop this." It follows the owner's `notify_security` setting, not `notify_group_shares`. When joining gives them nothing, for example because the group share or their copy is use-only, or when they already save for everyone as a delegate or through a team-folder write grade, the owner MUST NOT be notified. A team-folder write grade that comes through the group just joined counts as already granting too. Another group's share MUST NOT count as already granting, even a full, live one, so when one directory sync or a nested group adds the holder to several shared groups at once, the owner MUST be notified for each of them unless an exemption above applies.

#### Scenario: A copy holder who joins a shared group can now change the secret
@e2e exclude Notification with no screen of its own; covered by GroupMemberWritesForEveryoneTest::testACopyHolderWhoJoinsASharedGroupLaterSavesForEveryone and KeepiqNotifierTest::testGroupMemberGainedWriteSaysWhatChangedAndHasNoActions (phpunit).


- GIVEN group G has a full GroupShare for a secret owned by A, and A shared the secret directly with X
- WHEN user X joins group G
- THEN A MUST receive a `group_member_gained_write` notification saying X can now change the secret for everyone, with no actions
- AND no second ShareTarget MUST be created for X

#### Scenario: A copy holder who already saves through another group joins a second shared group
@e2e exclude Notification with no screen of its own; covered by GroupMemberWritesForEveryoneTest::testACopyHolderWhoAlreadySavesThroughAnotherGroupTellsTheOwner (phpunit).


- GIVEN groups G and H both have a full GroupShare for a secret owned by A, and X holds a copy and is in group H
- WHEN user X joins group G
- THEN A MUST receive a `group_member_gained_write` notification for group G

#### Scenario: A team-folder writer or delegate who holds a copy joins a shared group
@e2e exclude Absence of a notification; covered by GroupMemberWritesForEveryoneTest::testATeamFolderWriterWithACopyWhoJoinsASharedGroupTellsTheOwnerNothing and ::testADelegateWithACopyWhoJoinsASharedGroupTellsTheOwnerNothing (phpunit).


- GIVEN group G has a full GroupShare for a secret owned by A, and X holds a copy and is a delegate of A or holds a team-folder write grade on the secret
- WHEN user X joins group G
- THEN A MUST NOT receive a notification
- AND when X holds only a team-folder read grade instead, A MUST receive the `group_member_gained_write` notification

#### Scenario: New member joins group
@e2e tests/e2e/workflows/user-sharing.spec.ts
- GIVEN group G has a GroupShare for a secret owned by A
- WHEN user X joins group G
- THEN A MUST receive a Nextcloud notification for each affected secret asking to approve the share
- AND on approval, a ShareTarget MUST be created for X referencing the GroupShare
- AND X MUST receive a notification that the secret was shared with them

### Requirement: Member Leaves Group — Auto-Revocation
When a user leaves a Nextcloud group, all ShareTargets for that user originating from a GroupShare for that group MUST be automatically revoked (deleted), along with the encrypted copies in the user's vault.

Direct shares (where `group_share_id` is null) are not removed: leaving a group does not remove access granted independently of the group, though the holder loses the right to save for everyone that the group gave them (see `sharing-group`).

#### Scenario: Member leaves group
@e2e tests/e2e/workflows/user-sharing.spec.ts
- GIVEN user Y has a ShareTarget for secret S with `group_share_id` referencing GroupShare for group G
- WHEN Y leaves group G
- THEN Y's ShareTarget and encrypted copy MUST be automatically deleted
- AND if Y also has a direct ShareTarget for S (group_share_id = null), that share MUST remain intact

### Requirement: Revoke Group Share
The secret owner MUST be able to revoke a GroupShare. On revocation, all ShareTargets originating from that GroupShare MUST be cascade-deleted.

#### Scenario: Owner revokes group share
@e2e tests/e2e/workflows/user-sharing.spec.ts
- GIVEN a GroupShare exists for group G and secret S, with M derived ShareTargets
- WHEN the owner revokes the GroupShare
- THEN all M ShareTargets with that `group_share_id` MUST be deleted
- AND the GroupShare record MUST be removed
- AND direct shares for the same secret (group_share_id = null) are unaffected

### Requirement: Notification on Share Received
When a secret is shared with a user, the recipient MUST receive a Nextcloud notification.

Notification content:
- Body: "*{User A}* shared a secret with you"
- Action link: opens the shared secret in the recipient's vault

#### Scenario: Secret shared with user
@e2e tests/e2e/workflows/user-sharing.spec.ts
- GIVEN user A shares a secret with user B
- WHEN the share is created
- THEN B MUST receive a Nextcloud notification

### Requirement: Share Request (Recipient-Initiated)
Recipients MUST NOT be able to share a secret directly with a third party. Instead, a recipient MAY submit a share request to the original owner, asking them to share the secret with another Nextcloud user.

The share request flow:
1. Recipient B submits a request: "Please share *{secret}* with user C"
2. The original owner A receives a Nextcloud notification
3. A approves → the system creates a new `ShareTarget` directly from A to C (identical to A having shared it themselves)
4. A denies → the request is dropped
5. B receives a Nextcloud notification of the outcome (accepted or denied) — no further detail

This keeps all shares flat (A→B, A→C, A→D, …), preserves owner control, and avoids sync and revocation complexity from re-share trees.

#### Scenario: Recipient requests a share
@e2e tests/e2e/workflows/user-sharing.spec.ts
- GIVEN user B holds a shared copy of A's secret
- WHEN B submits a share request for user C
- THEN a Nextcloud notification MUST be sent to A
- AND B MUST receive a notification when A approves or denies

#### Scenario: Owner approves share request
@e2e tests/e2e/workflows/user-sharing.spec.ts
- GIVEN A receives a share request from B for user C
- WHEN A approves it
- THEN the system MUST create a ShareTarget from A to C as if A initiated it directly

#### Scenario: Owner denies share request
@e2e tests/e2e/workflows/user-sharing.spec.ts
- GIVEN A receives a share request from B for user C
- WHEN A denies it
- THEN no share is created and B is notified of the denial

### Requirement: Share Visibility
Only the original owner of a secret MUST be able to see the full list of users the secret is shared with. Recipients MUST NOT see who else has access.

#### Scenario: Owner views share list
- GIVEN user A owns a secret shared with B and C
- WHEN A views the secret
- THEN A MUST see the full list of recipients

#### Scenario: Recipient views shared secret
- GIVEN user B holds a shared copy of A's secret
- WHEN B views the secret
- THEN B MUST NOT see the list of other recipients

### Requirement: EncryptionSuite Revocation — Share Cleanup
When a recipient's EncryptionSuite is **revoked** (deliberate decommissioning), all ShareTarget records targeting that suite MUST be automatically cascade-deleted, including the encrypted copies in the recipient's vault. The original owner's copy is unaffected.

#### Scenario: Recipient's suite is revoked
@e2e exclude A suite revocation has no browser check; the share-record sweep is covered by EncryptionSuiteRevokedListenerTest::testHandleSweepsAndPromotesForUserSuite and ShareTargetMapperQueriesTest::testSuiteDeleteNarrowsThroughASubquery (phpunit): the delete touches only keepiq_share_targets, so the owners' secrets stay. The recipient's encrypted copies are deleted and the owners' secrets stay, covered by ShareRevocationServiceSuiteCopiesTest::testTheRecipientsCopiesUnderTheSuiteAreDeleted and EncryptionSuiteRevokedListenerTest::testTheRecipientsSharedCopiesAreDeletedForAUserSuite.
- GIVEN user B holds shared copies of one or more secrets
- WHEN B's EncryptionSuite is revoked
- THEN all ShareTarget records where B is the recipient and whose copy is sealed under that suite MUST be deleted
- AND all encrypted `Secret` copies in B's vault that those ShareTarget records name MUST be deleted, and never a `Secret` that a record does not name
- AND the original secrets owned by their respective owners remain intact
- @e2e exclude covered in part by tests/Unit/Listener/EncryptionSuiteRevokedListenerTest.php::testHandleSweepsAndPromotesForUserSuite (revoking a user's suite deletes that user's share targets sealed under it, once, with the user and the suite named) and ::testHandleSkipsApplicationSuites (an application suite sweeps nothing) (phpunit). The listener sweeps ShareTarget rows through ShareTargetMapper::deleteByTargetUserAndSuite; no test asserts that the SecretShare records and the copies in the recipient's vault go with them, or that the owners' secrets are left alone, so those two clauses are not covered.

### Requirement: EncryptionSuite Compromise — Shared Copy Migration and Owner Notification
When a recipient's EncryptionSuite is **replaced due to compromise**, the suite migration process (see encryption-suites spec) MUST cover all `Secret` rows encrypted with the old suite — including shared copies held by the recipient. Those copies MUST be re-encrypted with the new suite and flagged `possibly_compromised_at` as part of the standard migration.

The additional responsibility of User Sharing is: when a shared copy is flagged `possibly_compromised_at` during migration, the **original owner of the secret MUST be notified** that the secret may have been compromised and its value should be replaced. The notification MUST point at the SOURCE secret, which the owner can open, not at the recipient's copy.

The SOURCE secret MUST itself be stamped `possibly_compromised_at` (when not already stamped) and carry a `suite_compromise` rotation flag. It is not sealed under the recipient's suite, so nothing else in the migration marks it, and without the stamp it does not appear in the owner's rotation and compliance views. The same holds when the recipient's suite is force-revoked as compromised (see encryption-suites: Administrator Force-Revocation).

A shared copy whose source no longer exists falls back to the copy and its holder. Any other failure to resolve the source MUST be logged, and a failure to mark one secret MUST NOT stop the cascade for the others.

When the owner replaces the secret value, sync-on-update (see Requirement: Sync on Update) propagates the new value to all copies, including the migrated copy in the recipient's new suite. Updating the value MUST unset `possibly_compromised_at` on all copies.

#### Scenario: Shared copy flagged during migration
@e2e exclude A suite migration after a compromise has no browser step to drive; covered by tests/Unit/Listener/SuiteCompromiseListenerTest.php::testHandleNotifiesSourceOwnerForSharedCopy (phpunit: the flagged copy warns alice about her source src-1, and the source is stamped and flagged for rotation alongside the copy).
- GIVEN user B holds a shared copy of a secret owned by A
- WHEN B's EncryptionSuite is replaced due to compromise and the copy is migrated
- THEN the copy MUST be flagged `possibly_compromised_at` (per encryption-suites migration)
- AND A MUST receive a Nextcloud notification: "A secret you shared may have been compromised — please replace its value", pointing at A's source secret
- AND A's source secret MUST be stamped `possibly_compromised_at` and flagged for rotation

#### Scenario: Shared copy on a force-revoked compromised suite
@e2e exclude covered by tests/Unit/Service/CompromiseContainmentServiceTest.php::testACopyOnTheSecondSuiteWarnsItsSourceOwner (compromise force-revoke with the real revoke listener: copy and source stamped and flagged, the source owner notified about the source; phpunit).
- GIVEN user B holds a shared copy of a secret owned by A
- WHEN an administrator force-revokes B's EncryptionSuite with `markCompromised: true`
- THEN both the copy and A's source secret MUST be stamped `possibly_compromised_at` and flagged for rotation
- AND A MUST be notified about the source secret

#### Scenario: Source secret is gone
- GIVEN a compromised shared copy whose source secret has been deleted
- WHEN the compromise cascade runs
- THEN the copy's holder MUST be notified about the copy
- AND nothing is logged as an error
- @e2e exclude Server-side cascade; covered by CompromiseContainmentServiceTest::testACopyWhoseSourceIsGoneWarnsItsHolderQuietly (phpunit).

#### Scenario: Owner replaces possibly-compromised secret value
@e2e exclude Server-side propagation and flag lifecycle; covered by ShareServiceTest::testSyncUpdateWritesEveryCopyAndClearsCompromise (every copy written, the copy's flag cleared) and SecretServiceTest::testReplacingTheValueClearsPossiblyCompromised (the original's flag cleared) (phpunit).
- GIVEN A's secret (and its shared copies) is flagged `possibly_compromised_at`
- WHEN A updates the secret value
- THEN sync-on-update MUST propagate the new value to all copies
- AND `possibly_compromised_at` MUST be unset on the original and all copies

### Requirement: Ownership Delegation
The system MUST allow a secret's ownership to be delegated to one or more other users, granting them co-owner rights (share management, full recipient visibility, value updates). Multiple active delegations for the same secret MUST be allowed simultaneously.

**Who can create a delegation:**
- **Admin power grab**: a vault administrator can create a delegation for any secret that has already been shared with them. No owner consent is required.
- **User self-delegation**: the secret owner can create a delegation for their own secret to any user who already holds a share of that secret.

In both cases the delegatee MUST already hold a share — the delegation promotes their existing copy to co-owner status.

Both paths delegate only an ORIGINAL secret. A received copy MUST be refused and no delegation stored, even though its recipient owns it: only the source's owner delegates. When the pending quarantine scan cannot judge the share row naming the secret, the request MUST be refused as waiting for the scan (`share_scan_pending`, 409) until the scan has judged it.

**Mechanics:** the delegate's copy is promoted to co-owner status; the original owner's copy is demoted to a regular share for the duration of the delegation. The existing sync-on-update mechanism ensures all copies remain consistent regardless of which co-owner updates the value.

#### Scenario: Admin creates delegation (power grab)
@e2e exclude Service-level record; covered by DelegationServiceTest::testCreateDelegationAdminHandoverPromotesAdminCopy (phpunit), which asserts is_permanent false.
- GIVEN a vault administrator holds a share of secret S (owned by A)
- WHEN the admin creates a delegation for S
- THEN a SecretDelegation record MUST be created with `is_permanent = false`
- AND the admin gains co-owner rights: share management, full recipient visibility, value updates

#### Scenario: Owner self-delegates
@e2e exclude Service-level record; covered by DelegationServiceTest::testCreateDelegationPersistsTemporary (phpunit), which asserts is_permanent false.
- GIVEN user A owns secret S and user B holds a share of S
- WHEN A creates a delegation to B
- THEN a SecretDelegation record MUST be created with `is_permanent = false`
- AND B gains co-owner rights for S

#### Scenario: Delegatee does not hold a share
@e2e exclude Server-side refusal; covered by DelegationServiceTest::testCreateDelegationRejectsDelegateWithoutPreExistingShare (phpunit).
- GIVEN user C does not hold a share of secret S
- WHEN a delegation to C is attempted
- THEN the system MUST return an error — delegation requires a pre-existing share

#### Scenario: A received copy is not delegated
@e2e exclude Server-side refusal; covered by DelegationServiceTest::testCreateDelegationRefusesAReceivedCopy and ::testCreateAdminHandoverRefusesAReceivedCopy (phpunit).
- GIVEN user B holds a received copy of user A's secret S
- WHEN B delegates that copy, or a vault administrator holding a share of it takes it over
- THEN the system MUST refuse it
- AND no SecretDelegation record is stored

#### Scenario: A copy whose share row waits for the scan
@e2e exclude API-only refusal; covered by DelegationServiceTest::testCreateDelegationOfACopyAwaitingTheScanAnswersScanPending (phpunit).
- GIVEN user B's copy of S is named by a share row the pending quarantine scan cannot judge
- WHEN B delegates that copy
- THEN the system MUST answer `share_scan_pending` (409)
- AND no SecretDelegation record is stored

### Requirement: Reclaim Delegation
The original owner MUST be able to reclaim ownership at any time while delegations are temporary, revoking all active delegations simultaneously.

#### Scenario: Owner reclaims
@e2e exclude Service-level removal; covered by DelegationServiceTest::testReclaimDelegationRemovesOnlyTemporaryOwnedRows and DelegationControllerTest::testReclaimForwardsTheSecretIdAndSessionOwnerAndReturnsTheRemovedCount (phpunit).
- GIVEN secret S has one or more active temporary delegations
- WHEN the original owner reclaims
- THEN ALL active SecretDelegation records for S MUST be removed
- AND all delegates are demoted back to regular share recipients
- AND the original owner is sole owner again

### Requirement: Permanent Transfer on Suite Revocation
When the original owner's EncryptionSuite is revoked or deleted, all temporary delegations for their secrets MUST automatically become permanent, except on an administrator's compromise force-revoke, which revokes them (keepiq#817, ADR-005).

#### Scenario: Original owner's suite revoked or deleted
@e2e exclude Listener with no UI surface; covered by EncryptionSuiteRevokedListenerTest::testNonCompromiseRevokeStillPromotes (phpunit).
- GIVEN secret S has one or more active temporary delegations (is_permanent = false)
- WHEN the original owner's EncryptionSuite is revoked or deleted
- THEN all SecretDelegation records for S MUST have `is_permanent` set to true and `made_permanent_at` set to now
- AND the original owner's (now inaccessible) copy MUST be deleted
- AND the delegates retain co-owner rights permanently — reclaim is no longer possible

#### Scenario: Original owner's suite force-revoked as compromised
@e2e exclude Listener with no UI surface; covered by EncryptionSuiteRevokedListenerTest::testCompromiseRevokeRevokesTemporaryDelegationsInsteadOfPromoting (phpunit).
- GIVEN the original owner has created one or more temporary delegations (is_permanent = false)
- WHEN an administrator force-revokes the owner's EncryptionSuite with `markCompromised: true`
- THEN every temporary SecretDelegation the owner created MUST be deleted instead of promoted
- AND each removal MUST be audited as `share.delegation_reclaimed` with the administrator as actor
- AND permanent delegations MUST NOT be touched

### Requirement: Revoke Share
The system MUST allow the original owner to revoke a share, removing the recipient's copy.

#### Scenario: Revoke share
- GIVEN a share exists between user A and user B
- WHEN user A revokes the share
- THEN the recipient's Secret copy MUST be deleted when it is owned by the share's target
- AND a linked copy that is not owned by the target MUST be left untouched, as a defence-in-depth guard against a mis-linked share
- AND the ShareTarget record MUST be removed in either case

#### Scenario: Revoking a quarantined share is an explicit error
@e2e exclude API-only refusal; covered by ShareRevocationServiceTest::testRevokingAQuarantinedRowIsAnExplicitError and ShareControllerTest::testRevokingAQuarantinedShareAnswers409 (phpunit).
- GIVEN a share row the GHSA-m5p9 scan quarantined
- WHEN its source's owner or an active delegate revokes it
- THEN the system MUST answer `409` with `error: share_quarantined` and touch neither the row nor its copy
- AND anyone else MUST get the same not-found answer as for a missing share

### Requirement: Planted Share Rows Are Quarantined
Before GHSA-m5p9-6pw7-pf3g was fixed, a client could link a share row to any secret id, including a secret the target already owned. Rows planted that way MUST be quarantined; the scan never deletes a row or a secret. A quarantined row keeps `quarantined_at` and a `quarantine_reason`, and no runtime lookup of share rows returns it, so it cannot read, write, delete, sync, delegate or alert through its copy. Only the admin tooling, the scan, the revoke refusal, the GDPR export and backups read quarantined rows.

The scan considers only rows whose copy was created in an earlier second than the row or has a `secret.created` audit entry, and quarantines such a row on the first of three signals that holds, checked in this order:
- its copy was the source of a share to anyone, created no later than the row, found in `share_targets` or in a `share.granted` audit entry naming the copy as its object (register-batch grants): the attacker learned the copy's id because it was shared with them or an accomplice, and a server-minted copy cannot have been a share source before its row;
- its copy has a `secret.created` audit entry (object type `secret`), so it was created as a secret of its own, which no server-minted copy is. This applies whatever the timing, so it catches a row planted in the same second as its copy, for example on a secret the attacker contributed to a team folder;
- its copy was created more than 5 seconds before the row. Every first-party client mints a copy in the same request as its row, which takes well under a second, so the window only absorbs a second boundary or a slow request. A row it catches by mistake comes from a legacy two-step API client, and an admin releases it.

The scan runs once from the upgrade migration and then from the `ShareQuarantineScanJob` background job until one full pass completes. Completion is recorded per scan generation: `share_quarantine_scan_generation` holds the current generation and `share_quarantine_scan_completed` the generation whose pass completed, and the scan is complete only while the two match. A failed pass, or a pass during which the scan was reopened, MUST record nothing and log the reason, so the job retries every 15 minutes and skips rows already quarantined; the upgrade itself MUST NOT fail because of the scan. While the scan is pending, the admin overview MUST show a setup-check warning that planted rows are not quarantined yet and can still be used against other users' secrets. While it is pending, every path that deletes or changes a share row's copy (revoke, the cascade from deleting its source, a group revoke, a member leaving the group, sync, a restriction change and the account-deletion tombstone) MUST first judge a candidate row on the spot, as the scan would. A row a signal catches is quarantined and audited there, and from then on behaves as any quarantined row; so does a row found quarantined when it is judged, even when it was quarantined after the caller loaded it. A candidate no signal catches is handled normally. Judging runs in its own transaction, or a savepoint inside the caller's, so a failed judging query never aborts the caller's operation. When judging fails, the failure is logged as an error and the row's copy MUST NOT be deleted, written, restricted or tombstoned. An owner's request that would touch it answers `409` with `error: share_scan_pending` and changes nothing: revoking the row, changing its restriction, changing its group share's restriction by sharing again, revoking its group share, and deleting (trashing) its source. These requests judge every row before they change anything and run the rest in one transaction, so a judging that fails partway rolls the whole request back; the quarantines the up-front judging made are kept. Only a member leaving the group and a delete nobody can refuse (the trash purge job, request-placeholder cleanup, rolling back a failed request) remove an unjudged row and keep its copy, which then has no share row. A share minted in the same request (`register-batch`, the team-folder fan-out) is never judged: its copy takes its restriction inside the mint transaction, so a use-only or expiring share never gets a full copy. A restriction change of an existing row that cannot be refused (the expiry job, a team-folder membership change) skips a row it cannot judge and sets `share_quarantine_scan_resolve_pending`; once the scan completes, `ShareQuarantineScanJob` resolves every live copy's restriction again and clears the key only after that succeeds and only when no other skip was recorded meanwhile, so a failed or interrupted run leaves it set for the next one. How a runtime path follows a share row, while the scan is pending and after it completes, is set out in Runtime Paths Follow Only Judged Share Rows.

A restore whose archive holds share rows MUST reopen the scan in a new generation before it writes them and MUST run the scan directly after the tables are written, before the attachment blobs and while maintenance mode is still on; a scan that does not complete MUST NOT fail the restore and stays pending for the job. A released row keeps its reason and is never quarantined again.

An admin manages quarantined rows with `occ keepiq:share-quarantine list|release <id> [--force]|drop <id> [--clear-restrictions]`. `list` shows who holds each copy, the copy's use-only flag and access end date and the row's own end date, since a planted row may have written those restrictions onto the target's own secret. `release` restores the row as a live share and MUST be refused while a live share for the same source and target exists. Even with `--force` it MUST be refused for a team-folder row whose folder no longer exists, whose recipient the folder no longer covers, or whose recipient's account is disabled, since the fan-out never shares to a disabled account and offboarding leaves a leaver whom a group still covers in the folder. Without `--force` it MUST only release a row whose copy is gone or is held by the row's creator, as every legacy two-step copy was; a copy held by anyone else may be that person's own secret, which a released row would make look like a received copy again. It MUST also be refused unless `--force` is passed for a row quarantined because its copy was shared before the row, for a row whose copy belongs to the recipient (whatever the reason, since revoking the released share would delete it), for a row whose copy is the source of a live share, which a share copy may no longer be, and for a row whose share, linked group share or copy carries an access end date, because the expiry job revokes an ended share and deletes its copy; the refusal lists every reason at once, with the earliest end date. `drop` removes the row and keeps its copy; with `--clear-restrictions` it also clears the copy's `use_only` and `access_expires_at` when the row's recipient holds the copy. A legitimately shared use-only copy looks the same, so on a row quarantined by mistake this leaves the recipient a full copy nobody can revoke. Each quarantine is audited as `share.quarantined`, with the system as actor and the row's source, recipient, copy, reason and the copy's restrictions, and forwarded to the SIEM sinks; each release as `share.quarantine_released`, recording whether it was forced; each drop as `share.quarantine_dropped`, recording whether the copy's restrictions were cleared. A cascade that removes rows by source, target or group share removes quarantined rows too, without touching their copies, and the account-deletion report counts the received rows it removes, quarantined ones included.

#### Scenario: A planted row is inert after the upgrade
@e2e exclude Server-side invariant with no visual surface; covered by QuarantinedRowIsInertTest (phpunit): revoke, delete, sync, delegate, read, write context and share of V each leave V and the attacker's source apart.
- GIVEN a quarantined row `{source: S_a, target: victim, secret: V}` where V is the victim's own secret
- WHEN the owner of S_a revokes, syncs, delegates or flags S_a as honey, or the victim edits, reads or shares V
- THEN V MUST be neither deleted nor written through the row, the victim's edits MUST NOT reach S_a, no alert MUST be raised on S_a, and the victim MUST be able to share V as an original

#### Scenario: A failed scan is retried
@e2e exclude Background job with no UI surface; covered by ShareQuarantineScannerTest::testAFailedRunStaysPendingAndTheJobsNextRunCompletesIt and ::testAPassThatFailsPartWayResumesWhereItStopped, and ShareQuarantineScannerPassTest::testAFailingPassStaysPending (phpunit).
- GIVEN the quarantine scan throws during the upgrade
- WHEN the next cron run executes `ShareQuarantineScanJob`
- THEN the scan MUST run again over the rows not yet quarantined and record completion only after a full pass

#### Scenario: A planted row is judged on the spot while the scan is pending
@e2e exclude Server-side judging with no visual surface; covered by PendingScanHoldsBackSuspectsTest (phpunit): testRevokingAPlantedRowQuarantinesItWhileTheScanIsPending, testDeletingTheSourceAuditsThePlantAndKeepsVWhileTheScanIsPending, testRestrictingThePlantedRowDoesNotRestrictVWhileTheScanIsPending, testAMemberLeavingTheGroupKeepsVAndTheRowWhileTheScanIsPending, testDeletingTheAttackersAccountDoesNotTombstoneVWhileTheScanIsPending, testRestrictingAGroupShareQuarantinesAPlantAndGoesOn and testASyncNamingVTwiceDoesNotWriteVWhileTheScanIsPending.
- GIVEN the quarantine scan has not completed, and a planted row `{source: S_a, target: victim, secret: V}` that a signal catches
- WHEN S_a's owner revokes the row, deletes S_a, saves it or changes its restriction, the victim leaves the row's group, or S_a's owner deletes their account
- THEN the row MUST be quarantined and audited as `share.quarantined` on the spot, and V MUST be neither deleted, written, restricted nor tombstoned
- AND the revoke and a restriction change of the row (`PATCH /shares/{id}`) MUST answer `409` with `error: share_quarantined`
- AND a restriction change of the row's group share by sharing again MUST go on without the quarantined row, leaving V untouched
- AND a sync that names V a second time MUST be refused, so V is never written

#### Scenario: A legitimate row is handled normally while the scan is pending
@e2e exclude Server-side judging with no visual surface; covered by PendingScanHoldsBackSuspectsTest::testALegitimateCandidateIsRevokedWhileTheScanIsPending and ::testDeletingTheSourceDeletesALegitimateCandidatesCopyWhileTheScanIsPending (phpunit).
- GIVEN the quarantine scan has not completed, and a share whose copy was minted in the second before its row, with no signal against it
- WHEN its source's owner revokes the share or deletes the source
- THEN the share MUST be revoked and the copy deleted as usual, and nothing MUST be quarantined

#### Scenario: A row the pending scan cannot judge is held back
@e2e exclude Server-side refusal with no visual surface; covered by PendingScanHoldsBackSuspectsTest (phpunit): testARowThePendingScanCannotJudgeWaitsForIt, testRestrictingAnUnjudgedRowWaitsForTheScan, testRestrictingAGroupShareWithAnUnjudgedRowWaitsForTheScan, testRevokingAGroupShareWithAnUnjudgedRowWaitsForTheScan, testTrashingTheSourceWithAnUnjudgedRowWaitsForTheScan, testAMemberLeavingDropsAnUnjudgedRowAndKeepsItsCopy and testDeletingTheSourceDropsUnjudgedRowsAndKeepsTheirCopies.
- GIVEN the quarantine scan has not completed and judging a candidate row fails
- WHEN its source's owner revokes it, changes its restriction, changes or revokes its group share, or trashes the source
- THEN the system MUST answer `409` with `error: share_scan_pending` and change nothing
- AND when the member leaves the row's group, or the trash purge job deletes the source, the row MUST be removed and its copy kept

#### Scenario: A use-only share minted while judging fails is still use-only
@e2e exclude Server-side minting with no visual surface; covered by PendingScanHoldsBackSuspectsTest::testAUseOnlyShareMintedWhileJudgingFailsGetsAUseOnlyCopy and ::testATeamFolderCopyMintedWhileJudgingFailsTakesItsMembershipsRestriction (phpunit).
- GIVEN the quarantine scan has not completed and judging fails
- WHEN the owner shares a secret use-only through `register-batch`, or a team-folder fan-out mints a copy for a use-only membership
- THEN the recipient's copy MUST be use-only when the request commits

#### Scenario: Releasing a row caught on the strong signal needs --force
@e2e exclude An occ command with no browser surface; covered by ShareQuarantineCommandTest::testReleasingARowCaughtOnTheStrongSignalNeedsForce (phpunit).
- GIVEN a row quarantined because its copy was shared before the row
- WHEN an admin runs `occ keepiq:share-quarantine release <id>` without `--force`
- THEN the release MUST be refused, the row MUST stay quarantined and nothing MUST be audited
- AND with `--force` the row MUST be released and the audit entry MUST record `forced: true`

#### Scenario: A restore sets the scan pending again
@e2e exclude An occ restore with no browser surface; covered by RestoreCommandTest::testRestoringShareRowsReopensAndRunsTheQuarantineScan, ::testAFailedBlobReplacementStillScansTheRestoredRows and ShareQuarantineScannerTest::testReopenSetsACompletedScanPendingAgain (phpunit).
- GIVEN the quarantine scan has completed
- WHEN an admin restores an archive that holds share rows
- THEN the completion key MUST be cleared before the rows are written and the scan MUST run directly after them, while maintenance mode is still on, also when replacing the attachment blobs fails afterwards

#### Scenario: Releasing a row whose copy anyone but its creator holds needs --force
@e2e exclude An occ command with no browser surface; covered by ShareQuarantineCommandTest (phpunit): testReleasingARowWhoseCopyPredatesItNeedsForceWhenTheRecipientHoldsIt, testReleasingARowWhoseCopyAThirdPartyHoldsNeedsForce, testReleasingARowWhoseCopyIsALiveSharesSourceNeedsForce, testReleasingARowWhoseCopyPredatesItAndIsHeldByTheSharerNeedsNoForce and testReleasingARowWhoseCopyIsGoneNeedsNoForce.
- GIVEN a quarantined row whose copy belongs to its recipient, to a third party, or is the source of a live share, whatever its quarantine reason
- WHEN an admin releases it without `--force`
- THEN the release MUST be refused, because the copy may be the holder's own secret, which the released row would delete or link to the attacker's source
- AND a legacy row whose copy is still held by the row's creator, or whose copy is gone, with no other reason, MUST release without `--force`

#### Scenario: A same-second plant on a secret of its own is quarantined


@e2e exclude Background scan with no visual surface; covered by ShareQuarantineScannerTest::testASameSecondPlantOnAContributedSecretIsQuarantinedOnTheFirstSignalThatHolds (phpunit, both signals: the minted copy names it REASON_COPY_SHARED_BEFORE_ROW, the secret.created entry alone REASON_COPY_CREATED_AS_SECRET) and testQuarantinesARowWhoseCopyWasCreatedAsASecret.
- GIVEN member A contributed secret T to a team folder owned by B, and a row `{source: S_a, target: B, secret: T}` was created in the same second
- WHEN the quarantine scan runs
- THEN the row MUST be quarantined, on the first signal that holds: a member's copy minted from T in that second makes it the first, T's `secret.created` audit entry the second

#### Scenario: A team-folder row of a disabled recipient is not released, even with --force
@e2e exclude An occ command with no browser surface; covered by ShareQuarantineReleaseTest::testARowOfADisabledMemberIsNotReleasedEvenWhenForced (phpunit).
- GIVEN a quarantined row from a team folder whose recipient a group still covers, and whose account is disabled
- WHEN an admin runs `occ keepiq:share-quarantine release <id> --force`
- THEN the release MUST be refused and the row MUST stay quarantined

#### Scenario: A release that would let the expiry job delete the copy needs --force

@e2e exclude background job or trigger: it runs server-side on a schedule or an event, with no page to drive

- GIVEN a quarantined row whose share, linked group share or copy carries an access end date
- WHEN an admin releases it without `--force`
- THEN the release MUST be refused with a message that names the date and points at `drop --clear-restrictions`

#### Scenario: Dropping a planted row can clear the restrictions it wrote
@e2e exclude An occ command with no browser surface; covered by ShareQuarantineCommandTest::testDropCanClearTheCopysRestrictions (phpunit).
- GIVEN a quarantined row whose recipient holds the copy, and the copy is use-only or has an access end date
- WHEN an admin runs `occ keepiq:share-quarantine drop <id> --clear-restrictions`
- THEN the row MUST be removed, the copy MUST be kept with `use_only` and `access_expires_at` cleared, and the drop audit MUST record that the restrictions were cleared

### Requirement: Runtime Paths Follow Only Judged Share Rows
A share row links a copy to its source. Every runtime path that follows a share row, from a copy to its source, from a source to its copies, or from a source and a target to the target's copy, MUST read the row through one judged lookup: the row's target must hold the copy it names, and while the quarantine scan is pending the row is judged on the spot first, as Planted Share Rows Are Quarantined describes. A share row MUST be followed only when its target holds the copy it names and the pending scan does not hold it back. A row that the scan quarantines is no copy: the secret it names is its holder's own. A row whose target does not hold its copy is never followed either: a save through it saves the holder's own row and a link share through it is refused, while a check that refuses copies still counts the secret as a copy. For a row the scan cannot judge, a path that can refuse its caller and would otherwise leave a copy on its old value MUST answer `409` with `error: share_scan_pending` and write nothing; every other path treats the row as held back, and a check that refuses copies keeps refusing until the row has been judged, answering the secret's own holder with `409` and `error: share_scan_pending`. In particular:
- a copy holder's save goes through a row to its source (the write context and share-save) only when the row may be followed; through a row the scan cannot judge, the write context names no source and no owner certificate, and share-save answers `409` with `error: share_scan_pending` and writes nothing;
- share-save judges the row of every copy it would write the same way: a copy whose row the pending scan quarantines is neither required nor written, and a copy whose row it cannot judge refuses the whole share-save with `409` and `error: share_scan_pending`, so no copy is left on the old value;
- the write context of a secret that is itself shared, asked by its holder while the row naming it as a copy cannot be judged, answers `409` with `error: share_scan_pending` instead of the `404` of an unknown id;
- a team-folder confirmer or manager has no copy of a folder secret through a held-back row, so that pair is left out and the secret the row names is never decrypted or re-encrypted for other members;
- a team-folder revoke keeps a row the scan quarantines, with its copy, for an administrator to judge, and deletes a trusted row with its copy. For a row the scan cannot judge, an owner or manager removing someone else's membership and an owner unsharing the folder answer `409` with `error: share_scan_pending` before anything changes; a removal checks only the rows of the users who lose access, and deletes the membership and revokes their rows in one transaction, so a revoke refused after that check changes nothing; a member leaving the folder themselves, a group leave, a membership whose end date passed and offboarding cannot be refused, so they remove the row and keep its copy, as a group leave does;
- an offboarding hand-over delegates a team secret to the successor only through the successor's own row that may be followed; any other secret is reported as skipped;
- sharing onward as a delegate (a direct, group or link share, or a restriction change) needs the caller's own copy through a row that may be followed; through a row the scan cannot judge it answers `409` with `error: share_scan_pending`, and register-batch reports that delegate's row as `share_scan_pending`, whether they name their own copy or its source;
- a delegation or an admin handover needs a row that may be followed; through a row the scan cannot judge, the owner delegating the secret, who may know its rows, and an administrator handing it over to themselves through their own row are answered `409` with `error: share_scan_pending`, and the delegate-to-be is never asked; a delegate's share is re-rooted onto a copy's source, and a copy gives a group-write grade on its source, only through such a row;
- a direct share, a group share, a sync, a link share or a value change of a secret that only a row the scan quarantines names treats that secret as an original. While the scan cannot judge the row, the secret's holder is answered `409` with `error: share_scan_pending` on each of these paths (register-batch reports the row as `share_scan_pending`), and anyone else keeps the refusal of a copy, until the row has been judged;
- a compromise of the suite that seals a secret whose row the scan cannot judge warns about that secret itself and still warns the people its holder shared it with, and counts the row as a failure;
- a honey-credential read alert, the target of a compromise warning, the copies a compromise warns about, the `secret.used` audit of a use-only copy (judged only after the caller is found to hold the live use-only copy), the owner's notice that a holder's access ended, and the org-ownership findings name a source only through a row that may be followed, so a held-back row never sends the holder's identity, address or use to the row's source owner.

#### Scenario: A read through a held-back row raises no alert on its source
@e2e exclude Listener behaviour with no visual surface; covered by HoneyTripwireListenerTest::testAReadThroughAHeldBackRowTripsNothingOnItsSource (phpunit).
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` where V is B's own secret, which the scan quarantines on the spot
- WHEN B reads V
- THEN no read alert MUST name S_a or reach its owner because of V

#### Scenario: A use through a held-back row is not reported to its source
@e2e exclude Audit routing with no visual surface; covered by NoticesFollowOnlyJudgedRowsTest::testAUseThroughAHeldBackRowIsRecordedOnTheSecretItself (phpunit).
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` where V is B's own secret, which the scan quarantines on the spot
- WHEN B uses V
- THEN no use audit MUST name S_a or reach its owner because of V

#### Scenario: A secret named by a held-back row is changed as an original
@e2e exclude Server-side save routing with no visual surface; covered by CopySaveFollowsOnlyAJudgedRowTest::testARowQuarantinedOnTheSpotIsNoCopy and AuthorizationFollowsOnlyJudgedRowsTest::testARowQuarantinedOnTheSpotDoesNotMakeVACopy (phpunit).
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` where V is B's own secret, which the scan quarantines on the spot
- WHEN B edits V
- THEN B MUST be able to change V as an original, and the edit MUST NOT reach S_a

#### Scenario: A secret named by a held-back row is shared as an original
@e2e exclude Server-side share routing with no visual surface; covered by AuthorizationFollowsOnlyJudgedRowsTest::testAHeldBackRowIsNoShareToDelegateGradeOrReRootOn (phpunit).
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` where V is B's own secret, which the scan quarantines on the spot
- WHEN B shares V with a user or a group
- THEN the share MUST be made as the share of an original, and MUST NOT be re-rooted onto S_a

#### Scenario: A secret named by a held-back row is link-shared as an original


@e2e exclude Server-side link-share routing with no visual surface; covered by AuthorizationFollowsOnlyJudgedRowsTest::testARowQuarantinedOnTheSpotDoesNotMakeVACopy (phpunit): assertMayReshare, the one guard LinkShareService::create applies, lets B link-share V as an original while its row is quarantined on the spot.
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` where V is B's own secret, which the scan quarantines on the spot
- WHEN B link-shares V
- THEN the link share MUST be made as the link share of an original

#### Scenario: A secret named by a held-back row is synced as an original
@e2e exclude Server-side sync routing with no visual surface; covered by AuthorizationFollowsOnlyJudgedRowsTest::testASyncFromVIsRefusedOnlyWhileItsRowIsACopy (phpunit).
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` where V is B's own secret, which the scan quarantines on the spot
- WHEN B syncs V
- THEN the sync MUST go on as the sync of an original, and S_a MUST NOT be written

#### Scenario: Removing a team-folder member leaves a secret named by a held-back row alone
@e2e exclude Server-side revoke with no visual surface; covered by TeamFolderFollowsOnlyJudgedRowsTest::testEveryRevokeKeepsAQuarantinedRowAndItsCopy (phpunit), revokeForMember and releaseForMember delete nothing.
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` in S_a's team folder where V is B's own secret, which the scan quarantines on the spot
- WHEN B is removed from S_a's team folder
- THEN V MUST NOT be deleted
- AND no ended-access notice MUST name S_a or reach its owner because of V

#### Scenario: Unsharing a team folder leaves a secret named by a held-back row alone
@e2e exclude Server-side revoke with no visual surface; covered by TeamFolderFollowsOnlyJudgedRowsTest::testEveryRevokeKeepsAQuarantinedRowAndItsCopy (phpunit), revokeForTeamFolder deletes nothing.
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` in S_a's team folder where V is B's own secret, which the scan quarantines on the spot
- WHEN S_a's owner unshares the folder
- THEN V MUST NOT be deleted
- AND no ended-access notice MUST name S_a or reach its owner because of V

#### Scenario: A held-back row gives no standing on its source
@e2e exclude Authorization with no visual surface; covered by AuthorizationFollowsOnlyJudgedRowsTest::testAHeldBackRowIsNoShareToDelegateGradeOrReRootOn (phpunit).
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` where V is B's own secret, which the scan quarantines on the spot
- WHEN S_a's owner delegates S_a to B
- THEN B MUST NOT become a delegate of S_a
- AND B MUST NOT gain a grade on S_a through V

#### Scenario: A compromise does not warn a source through a held-back row
@e2e exclude Listener behaviour with no visual surface; covered by SuiteCompromiseListenerTest::testAHeldBackRowDoesNotTurnTheWarningToItsSource and NoticesFollowOnlyJudgedRowsTest::testACompromiseDoesNotPivotThroughAHeldBackRow (phpunit).
- GIVEN the quarantine scan has not completed, and a row `{source: S_a, target: B, secret: V}` where V is B's own secret, which the scan quarantines on the spot
- WHEN the suite of B, or of S_a's owner, is revoked as compromised
- THEN no compromise warning MUST name S_a or reach its owner because of V
- AND V MUST NOT be deleted

#### Scenario: A copy holder's write context does not go through a row the pending scan cannot judge
@e2e exclude API-only write context; covered by CopySaveFollowsOnlyAJudgedRowTest::testAnUnjudgedRowLeadsTheHoldersSaveNowhere (phpunit).
- GIVEN the quarantine scan has not completed, judging a row `{source: S_a, target: B, secret: V}` fails, V is B's own secret, and S_a is shared with a group B is in
- WHEN B asks for the write context of V
- THEN the write context MUST name no source and no owner certificate

#### Scenario: A copy holder's share-save waits for a row the pending scan cannot judge
@e2e exclude API-only refusal; covered by CopySaveFollowsOnlyAJudgedRowTest::testAnUnjudgedRowLeadsTheHoldersSaveNowhere (phpunit), which asserts the scan-pending refusal and that neither V nor S_a is written.
- GIVEN the quarantine scan has not completed, judging a row `{source: S_a, target: B, secret: V}` fails, V is B's own secret, and S_a is shared with a group B is in
- WHEN B share-saves V
- THEN the share-save MUST answer `409` with `error: share_scan_pending`, and neither V nor S_a MUST be written

#### Scenario: A row whose target does not hold its copy is never followed
@e2e exclude Server-side save routing; covered by CopySaveFollowsOnlyAJudgedRowTest::testARowWhoseTargetDoesNotHoldTheCopyNeverPivots (phpunit).
- GIVEN B holds V, and a row `{source: S_a, secret: V}` names V as its copy while the row's target does not hold V
- WHEN B saves V, whether or not the quarantine scan has completed
- THEN the row MUST NOT lead B's save to S_a

#### Scenario: The holder of a secret a foreign row names waits while the scan cannot judge the row
@e2e exclude API-only refusal; covered by AuthorizationFollowsOnlyJudgedRowsTest::testAForeignRowTheScanCannotJudgeTellsTheHolderItWaits and LinkShareControllerTest::testCreateAnswersScanPendingWithItsOwnCode (phpunit).
- GIVEN the quarantine scan has not completed, B holds V, and a row `{source: S_a, target: M, secret: V}` names V while M does not hold V, and the scan cannot judge the row
- WHEN B syncs, directly shares, group-shares or link-shares V
- THEN B MUST be answered `409` with `error: share_scan_pending`
- AND M MUST keep the refusal of a copy
- AND B's value change of V MUST still save B's own V

#### Scenario: A share-save skips a copy whose row the pending scan quarantines
- GIVEN the quarantine scan has not completed, and S_a has a row `{source: S_a, target: B, secret: V}` where V is B's own secret
- WHEN the owner of S_a share-saves S_a and the scan quarantines the row on the spot
- THEN V MUST be neither required nor written, and S_a and its other copies MUST be saved
- @e2e exclude covered by tests/Unit/Service/ShareSaveServiceTest.php::testTheOwnersSaveLeavesOutACopyWhoseRowThePendingScanQuarantines (phpunit)

#### Scenario: A share-save waits for a copy whose row the pending scan cannot judge
@e2e exclude API-only refusal; covered by ShareSyncGuardsTest::testAssertCopiesJudgedRefusesANamedUnjudgedCopy and ::testAssertCopiesJudgedRefusesAnyUnjudgedCopyInAGroupWrite (phpunit).
- GIVEN the quarantine scan has not completed, and judging the row `{source: S_a, target: B, secret: V}` fails
- WHEN the owner of S_a share-saves S_a
- THEN the share-save MUST answer `409` with `error: share_scan_pending` and write nothing

#### Scenario: A sync waits for a copy the pending scan cannot judge
@e2e exclude API-only refusal; covered by CopySaveFollowsOnlyAJudgedRowTest::testAGroupSyncWaitsForAnUnjudgedCopy and ::testAnOwnerSyncNamingAnUnjudgedCopyWaitsForTheScan (phpunit).
- GIVEN the quarantine scan has not completed, and judging the row of one copy of S fails
- WHEN a member of a group S is shared with syncs S, or S's owner syncs S naming that copy
- THEN the sync MUST answer `409` with `error: share_scan_pending` and write nothing

#### Scenario: A shared secret's write context waits for its own unjudged row
@e2e exclude API-only refusal; covered by CopySaveFollowsOnlyAJudgedRowTest::testAnUnjudgedRowOnASharedSecretAnswersScanPending and ShareControllerTest::testWriteContextAnswersScanPendingWithItsOwnCode (phpunit).
- GIVEN the quarantine scan has not completed, judging a row `{source: S_a, target: B, secret: V}` fails, and V is itself shared by B
- WHEN B asks for the write context of V
- THEN the answer MUST be `409` with `error: share_scan_pending`, naming no source and no owner certificate

#### Scenario: A team-folder confirmer's held-back row hands nothing on
@e2e exclude Server-side hand-on with no visual surface; covered by TeamFolderFollowsOnlyJudgedRowsTest::testAConfirmersHeldBackRowHasNoCopyToHandOn (phpunit).
- GIVEN the quarantine scan has not completed, and B holds a write grade in S_a's team folder through a row `{source: S_a, target: B, secret: V}` that the scan quarantines or cannot judge
- WHEN pending confirmations are served to B, or B's manager reconcile is computed
- THEN no copy of S_a MUST be named for B, and the pair MUST be left out

#### Scenario: A team-folder revoke that can be refused waits for a row the pending scan cannot judge
@e2e exclude Server-side refusal; covered by TeamFolderFollowsOnlyJudgedRowsTest::testARefusableRevokeWaitsForAnUnjudgedRow (phpunit).
- GIVEN the quarantine scan has not completed, and judging B's share row in a team folder fails
- WHEN the folder's owner removes B's membership or unshares the folder
- THEN the system MUST answer `409` with `error: share_scan_pending` and change nothing

#### Scenario: A team-folder revoke that cannot be refused keeps the copy of a row the pending scan cannot judge
@e2e exclude Server-side revoke; covered by TeamFolderFollowsOnlyJudgedRowsTest::testARevokeThatCannotWaitDropsAnUnjudgedRowAndKeepsItsCopy (phpunit).
- GIVEN the quarantine scan has not completed, and judging B's share row in a team folder fails
- WHEN B leaves the folder themselves, leaves the group that made them a member, or B's membership ends
- THEN the row MUST be removed and its copy kept

#### Scenario: A team-folder revoke keeps a row the scan quarantines
@e2e exclude Server-side revoke; covered by TeamFolderFollowsOnlyJudgedRowsTest::testEveryRevokeKeepsAQuarantinedRowAndItsCopy (phpunit).
- GIVEN B's share row in a team folder is quarantined
- WHEN the folder's owner removes B's membership or unshares the folder, B leaves the folder or the group that made them a member, or B's membership ends
- THEN the row MUST be kept with its copy

### Requirement: Use of a privileged login needs an approved time window

The owner of a login MUST be able to mark it as privileged. A recipient of a privileged login MUST then file an access request stating a start, an end and a reason before the server serves their copy. The owner MUST be notified of the request and MUST be able to approve it, optionally narrowed to a shorter window and to one or more IP address ranges (IPv4 or IPv6 CIDR), or deny it. Outside an approved window, or from an address outside an approved range, the server MUST refuse to return the recipient's ciphertext through the web app, the browser extension, the CLI and every other client, and MUST record the refusal in the audit trail. Every request, approval, denial and use MUST be audited with the actor, the window and the address. The owner keeps full access at all times. The check limits who receives the ciphertext; it cannot take back a value a recipient already decrypted, so after a window ends the owner MUST be offered to rotate the login.

#### Scenario: A colleague gets two hours on the production database
@e2e exclude Server-side access control with no visual surface of its own; covered by tests/Unit/Service/PrivilegedAccess/PrivilegedAccessServiceTest.php::testARecipientRequestsAWindow (14:00 to 16:00 with reason 'incident 4711', audited and the owner notified) and testTheOwnerApprovesANarrowerWindowAndRange (approval for 192.0.2.0/24, audited), PrivilegedCopyGateTest::testUseInsideTheWindowAndRangeIsServedAndAudited (the copy is served from 192.0.2.10 inside the window and each use audited) and testUseFromAnotherAddressIsRefusedAndAudited, and AccessWindowTest::testAnApprovalForTheOfficeRangeAllowsOnlyThatRange (phpunit).

- **GIVEN** an owner who marked the shared login "Production database" as privileged, and a colleague holding a copy
- **WHEN** the colleague asks for access from 14:00 to 16:00 today with the reason "incident 4711" and the owner approves it for the office range `192.0.2.0/24`
- **THEN** the colleague can open and fill the login from an address in that range between 14:00 and 16:00
- **AND** the audit trail records the request, the approval and each use

#### Scenario: Use outside the window is refused

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- **GIVEN** an approved window that ended an hour ago
- **WHEN** the colleague opens the login in the web app
- **THEN** the server returns no ciphertext and the detail panel offers to ask for access again
- **AND** the audit trail records the refusal

#### Scenario: Use from another address is refused

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- **GIVEN** an approved window limited to `192.0.2.0/24`
- **WHEN** the colleague fills the login from the browser extension at home, outside that range
- **THEN** the server returns no ciphertext and the extension says the login is not available from this address

### Requirement: A shared secret and every copy save in one transaction
`PUT /api/v1/secrets/{id}/share-save` MUST take the caller's sparse patch with a required `baseUpdatedAt`, the ciphertext for every local copy (`copies`), the whole value for every active partner share (`federated`), and the copies and partner shares left out on purpose (`skipped`, `suspend`). `{id}` MUST be the caller's own row: the source on the owner path, or the caller's copy on the copy-editor path, where `sourceBaseUpdatedAt` is also required. The server MUST write the caller's row, every copy and every partner share in one database transaction, or write nothing. It MUST answer 409 `stale` with the current row as `current` when `{id}` changed since `baseUpdatedAt`, and 409 `stale_source` when the source changed on the copy-editor path. On the copy-editor path both answers MUST carry a source version as `sourceUpdatedAt`: `stale_source` the source's current version; `stale` the source's current version only when the copy was written with it (the source's `updatedAt` equals the copy's), and otherwise the edit's own `sourceBaseUpdatedAt`, so a `stale` answer never names a source change the conflict does not show. A refusal of the caller's own row, such as a vault policy, MUST roll back the copies too. A save on the copy-editor path MUST also be recorded in the audit trail on the source, with the caller as actor and the user ids of the holders whose copies were skipped (the owner's when the source itself was skipped).

#### Scenario: A copy editor's save is audited on the source
@e2e exclude Audit trail write with no screen of its own; covered by ShareSaveServiceTest::testACopyEditorWritesTheSourceAndTheOtherCopiesAndIsAudited (phpunit).
- GIVEN a secret owned by Alice and shared with Bob, who holds a write grade, and with Carol, who has no vault key
- WHEN Bob saves a new password through his copy and skips Carol's copy
- THEN the audit trail of Alice's secret MUST record the update with Bob as actor and Carol's user id as skipped

#### Scenario: Everything is written or nothing is
@e2e exclude Transaction rollback with no visual surface; covered by ShareSaveServiceTest::testAPolicyRefusalOfTheRowRollsBackTheCopiesAndTellsNoPartner (phpunit).
- GIVEN a secret shared with two users and one partner
- WHEN the owner sends a share-save and the write of the owner's row is refused by a vault policy
- THEN no copy and no partner share MUST have changed

#### Scenario: A save from an older version is refused

@e2e exclude pure data rule: what the register stores (schema, seed, import, version), no screen of its own

- GIVEN a shared secret that another browser saved after this editor opened it
- WHEN this editor sends a share-save with the older `baseUpdatedAt`
- THEN the server MUST answer 409 `stale` with the current row and change nothing

#### Scenario: A stale copy does not name a source that moved alone
@e2e exclude API-only conflict body; covered by ShareSaveServiceTest::testAStaleCopyDoesNotNameASourceVersionThatMovedAlone (phpunit).
- GIVEN a copy editor's edit of a copy, and a copy and a source that both moved since, the source later than the copy
- WHEN the copy editor sends a share-save with the older `baseUpdatedAt` and `sourceBaseUpdatedAt`
- THEN the server MUST answer 409 `stale` with the copy as `current` and the edit's own `sourceBaseUpdatedAt` as `sourceUpdatedAt`, and change nothing

#### Scenario: A copy holder without a write grade is refused

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a recipient whose copy is shared with a read grade
- WHEN that recipient sends a share-save for their copy
- THEN the server MUST refuse it and change nothing

### Requirement: A share-save names every copy or is refused
The server MUST answer 409 `incomplete` with the required lists, and change nothing, unless `copies` plus `skipped` name exactly the copies the caller must write and `federated` plus `suspend` name exactly the active partner shares of the source. On the owner path the required copies MUST be every copy of the source that has not expired; on the copy-editor path they MUST be the source and every other copy. Partner shares MUST be required only when the caller owns the source, on the owner path or the copy-editor path; any other copy editor MUST NOT send any, the server MUST answer such a save or stage call with 409 `incomplete` requiring none, and the response MUST say whether partner shares exist that the save couldn't reach. A `no_vault_key` skip MUST be refused when the holder has an active vault key. The check MUST be repeated inside the transaction.

#### Scenario: A recipient added during the save is caught
@e2e tests/e2e/workflows/share-save.spec.ts
- GIVEN an owner who encrypted a change for one recipient
- WHEN a second recipient was added before the owner's share-save arrived
- THEN the server MUST answer 409 `incomplete` naming the second recipient's copy
- AND the browser MUST encrypt for that copy and send the save again

#### Scenario: A skipped holder who has a vault key is refused

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a recipient with an active vault key
- WHEN the share-save lists that recipient's copy as skipped with `no_vault_key`
- THEN the server MUST answer 409 `incomplete` with that copy under `skipRefused`

#### Scenario: The owner saving through a copy must name the partner shares
@e2e exclude API-only conflict; covered by ShareSaveScopeCompletenessTest::testTheOwnerSavingThroughTheirCopyNamesThePartnerShares (phpunit).
- GIVEN Dave owns a secret, saves it through his own copy, and the secret has an active partner share
- WHEN Dave's share-save names no partner shares
- THEN the server MUST answer 409 `incomplete` naming that partner share

#### Scenario: A copy editor who doesn't own the secret names partner shares
@e2e exclude API-only conflict; covered by ShareSaveServiceTest::testACopyEditorWhoDoesNotOwnTheSourceNamingPartnerSharesGetsTheIncompleteAnswer (phpunit).
- GIVEN Carol is a delegate or write-grade editor of a secret she doesn't own, or Dave saved through his own copy, got 409 `incomplete` naming the secret's partner shares, and the secret passed to someone else before his retry
- WHEN their share-save, or any stage call of it, names partner shares to write or suspend
- THEN the server MUST answer 409 `incomplete` requiring no partner shares, naming only the ids they sent as unexpected, and write nothing
- AND their browser MUST drop the partner shares and send the save again as a copy editor

### Requirement: A large share-save is staged in chunks
A call MUST carry at most 100 entries in `copies` plus `skipped` and at most 100 in `federated` plus `suspend` (400 `too_many_entries` otherwise). A larger save MUST be sent as chunks marked `stage: {final: false}`, each answered with 202 and the stage id, followed by one final call that carries the patch and commits the stage with its own entries in one transaction. The server MUST refuse an empty chunk (400 `empty_chunk`) and more chunks than the save can need (400 `too_many_chunks`). A stage MUST belong to one user, row and base version (409 `stage_mismatch` otherwise), MUST be kept after `incomplete` and dropped after a stale answer, MUST expire after 30 minutes (404 `stage_unknown` afterwards), and MUST be removed when its user is deleted.

#### Scenario: A group of 250 receives one change
@e2e exclude A 250-member group is not staged in the shared e2e instance; covered by tests/store/shareSave.spec.js 'looks certificates up 100 users at a time and stages more than 100 copies, each for its own holder' (chunks of at most 100, then one final call with the patch) (vitest), and ShareSaveServiceTest::testALargeSaveIsStagedAndCommittedWithTheFinalCall (nothing is written while staging; every copy and the owner's row commit together) and ::testAPolicyRefusalOfTheRowRollsBackTheCopiesAndTellsNoPartner (a refusal rolls back every copy) (phpunit).
- GIVEN a secret shared with a group of 250 members
- WHEN the owner saves a new password
- THEN the browser MUST send the copies in chunks of at most 100 and finish with one final call
- AND either all 250 copies and the owner's row MUST hold the new password, or none

#### Scenario: A stage of empty chunks is refused

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a secret shared with 3 users
- WHEN the owner sends a chunk without entries, or a second chunk for a save that needs only one
- THEN the server MUST answer 400 and store nothing

#### Scenario: Another user's stage is refused

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a stage created by user A
- WHEN user B sends a chunk or a final call with that stage id
- THEN the server MUST refuse it and change nothing

### Requirement: A restore reaches every copy in the same transaction
A share-save MAY carry `restoredFrom`, the id of a version of `{id}`, on a one-call save or the final call only. The patch and every copy MUST then carry the whole value (`key`, `login` and `additionalFields`), decrypted from that version and encrypted again in the browser. The server MUST refuse a version of another row, or one the caller may not restore, with 400 `version_refused`, and MUST record the restore audit event in the same transaction as the save, after snapshotting the head as on every update. The server can't compare the re-encrypted value with the version, so the version that event records on this path is the one the client says it restored from (`restoredFrom`), not a server-checked value, and the event MUST be marked as coming from the share-save (`via: share-save`).

#### Scenario: A restore that fails leaves everything as it was
- GIVEN a secret shared with a recipient and a prior version `V`
- WHEN the owner restores `V` and the share-save is answered 409 `incomplete`
- THEN neither the owner's row nor the recipient's copy MUST have changed, and no restore MUST be recorded
- @e2e exclude covered by tests/Unit/Service/ShareSaveServiceTest.php::testARestoreAnsweredIncompleteChangesNothingAndRecordsNoRestore (a restore leaving a copy out is answered incomplete naming it; no row or copy written, no commit, no restore recorded or logged) (phpunit, run green locally; mutation-checked)

### Requirement: A share is made from the current version

A share row sent to `POST /api/v1/shares/register-batch` or `POST /api/v1/team-folders/{id}/shares` MAY name, as `sourceUpdatedAt`, the version of the row its ciphertext was encrypted from: the source, or the caller's own copy when a delegate shares from it. The server MUST compare it with that row's version after taking the source's row lock, the lock a share-save takes, inside the transaction that mints the copy, comparing in whole seconds. When it differs, or the row is gone, the server MUST mint nothing for that row and MUST answer it `stale_source` with the current version (`sourceUpdatedAt`, null when gone), while the other rows of the request go on. A `sourceUpdatedAt` that is not a moment MUST be refused as `invalid`. A row without one MUST be accepted as before, until every client sends it. The web app MUST name the version on the rows it encrypts from the source itself or from a delegate's own copy. On a team folder row a manager or member encrypts from their own copy, it MUST name the source's version from that copy's write context, read before the copy is decrypted, so a save in between makes the row stale rather than letting an older value through. It MUST decrypt the row again and send a `stale_source` row once more, at most three times.

#### Scenario: A share made during a save is sent again

@e2e exclude A race between two requests; driven by DirectShareRegistrarTest::testARowFromAnOlderVersionIsStale, TeamFolderFanOutTest::testARowFromAnOlderVersionIsSkippedAsStale and tests/store/share.staleSource.spec.js.

- **GIVEN** Alice opens the share dialog of a login and Carol, who holds a write grade on it, saves a new password through a share-save before Alice confirms
- **WHEN** Alice shares the login with Bob, encrypted from the password she decrypted
- **THEN** the server MUST mint no copy from the old password and MUST answer the row `stale_source` with the new version
- **AND** Alice's browser MUST decrypt the login again and share the new password with Bob

#### Scenario: An older client's share is accepted

@e2e exclude Server-side compatibility; driven by DirectShareRegistrarTest::testARowWithoutAVersionIsNotCheckedAndAMalformedOneIsInvalid.

- **GIVEN** a client that does not send `sourceUpdatedAt`
- **WHEN** it registers a share
- **THEN** the share MUST be created as before

#### Scenario: A manager's fan-out from their own copy is sent again

@e2e exclude A race between two requests; driven by tests/store/teamFolder.staleSource.spec.js.

- **GIVEN** Mo manages a team folder and holds a copy of its login, and the owner saves a new password through a share-save while Mo's browser fans the login out to a new member
- **WHEN** Mo's browser reads the source's version from the write context of Mo's copy, then decrypts the copy
- **THEN** a save that commits between the two reads MUST make the row `stale_source`, and Mo's browser MUST decrypt the copy again and send the new password

## User Stories

- As a user, I want to share a password with a colleague so that we both have access to a shared account
- As a user, I want changes I make to a shared secret to be visible to my colleagues immediately
- As a user, I want to revoke a share when a colleague leaves the team
- As a user, I want to share a secret with an entire team group so that all current members get access at once
- As a user, I want to be notified when a new member joins a group I shared a secret with, so that I can decide whether to give them a copy
- As a user, I want shares derived from a group to be automatically cleaned up when a member leaves the group
- As an administrator, I want to take over management of a secret shared with me so that I can handle sharing when the owner is unavailable
- As a user, I want to delegate ownership of my secret to a trusted colleague so they can manage sharing on my behalf
- As a user, I want to reclaim sole ownership of my secret when I return, revoking all delegations at once

## Acceptance Criteria

- [ ] A secret can be shared with any Nextcloud user who has an active EncryptionSuite
- [ ] The recipient receives an encrypted copy in their own vault
- [ ] The copy is encrypted with the recipient's public certificate — the sender cannot read it after sharing
- [ ] The recipient receives a Nextcloud notification when a secret is shared with them
- [ ] Updates by the owner, a delegate or a recipient who holds a write grade on it propagate to all copies of the shared secret
- [ ] A recipient without a write grade cannot change the value of their copy
- [ ] The original owner can revoke a share at any time
- [ ] Revoking a share deletes the recipient's copy
- [ ] Sharing fails with a clear error if the recipient has no EncryptionSuite
- [ ] Revoking a recipient's EncryptionSuite cascade-deletes all their ShareTarget records and encrypted copies
- [ ] When a shared copy is flagged `possibly_compromised_at` during suite migration, the original owner receives a Nextcloud notification
- [ ] When the owner updates a possibly-compromised secret, sync-on-update propagates the new value to all copies and unsets the flag
- [ ] Recipients cannot share directly — they can only submit a share request to the original owner
- [ ] The original owner receives a Nextcloud notification for incoming share requests
- [ ] Approving a share request creates a new direct share from owner to the requested user
- [ ] The requester (B) is notified of the outcome (accepted or denied), with no further detail
- [ ] Only the original owner can see the full list of recipients; recipients cannot see who else has access
- [ ] A secret can be shared with a Nextcloud user group, creating individual ShareTargets for all current eligible members
- [ ] A GroupShare record tracks each secret-group relationship
- [ ] Each group-derived ShareTarget references its GroupShare via `group_share_id`
- [ ] When a new user joins a group, the secret owner receives a notification and must approve before the share is created
- [ ] When a user leaves a group, all their group-derived ShareTargets are automatically revoked
- [ ] Direct shares (group_share_id = null) are not removed by group membership changes
- [ ] The owner can revoke a GroupShare, cascade-deleting all derived ShareTargets
- [ ] A vault administrator can create a delegation for any secret already shared with them (no owner consent required)
- [ ] A secret owner can create a delegation for their own secret to any user who already holds a share
- [ ] Delegation fails if the delegatee does not already hold a share
- [ ] Multiple active delegations per secret are allowed; all delegates hold co-owner rights simultaneously
- [ ] Delegates can manage shares, see the full recipient list, and update values
- [ ] The original owner can reclaim at any time, revoking all temporary delegations simultaneously
- [ ] When the original owner's EncryptionSuite is revoked or deleted, all temporary delegations automatically become permanent
- [ ] On permanent transfer, the original owner's inaccessible copy is deleted and reclaim is no longer possible

## Notes

- The sync-on-update requirement means that updating a widely-shared secret triggers multiple re-encryption operations. For the initial implementation, this can be synchronous. Async fanout can be explored if performance becomes an issue.
- **Future consideration (flagged for later):** delegation currently requires the delegatee to already hold a share, due to the cryptographic constraint that no one can decrypt a secret they were never given a copy of. This means an admin can only take over a secret if it was proactively shared with them. A team policy should ensure that secrets vital to operations are always shared with a designated admin. Whether a mechanism to enforce this policy (e.g. mandatory admin share on creation) should be added to Keepiq is left for a future exploration session.
- Related ADRs: ADR-003 (encryption architecture — write-without-read property)
