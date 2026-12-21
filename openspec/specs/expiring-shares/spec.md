# expiring-shares Specification

## Purpose
An owner gives a share, group share or team-folder membership an end date. From that date the server serves the copy on no read path, and a background job removes it.

## Requirements

### Requirement: Shares and memberships can carry an end date

The system MUST let the owner set, change or clear an end date on a user share, a group share and a team-folder membership, and MUST refuse a date in the past. The end date MUST be materialised on each recipient copy as `access_expires_at`; a copy reached through several grants MUST take the latest end date, and a grant without an end date MUST win. The recipient MUST NOT be able to change it.

#### Scenario: A replacement during leave
@e2e exclude Covered by tests/dialogs/BulkShareDialog.items.spec.js "sends the picked 'Access ends on' date with the recipient's copy" (the end date leaves the browser as expiresAt, end of that day) (vitest), DirectShareRegistrarTest::testAMixedBatchReportsEveryRowAndStoresTheShareRows (the share row stores it) and ShareRestrictionResolverTest::testASingleGrantIsMaterialised (the recipient's copy carries it as access_expires_at) (phpunit).

- **GIVEN** a vault owner sharing "Payroll portal" with Carla, who covers during a colleague's leave
- **WHEN** they set "Access ends on" to the colleague's return date
- **THEN** Carla's copy MUST carry that `access_expires_at`

#### Scenario: A past date is refused
@e2e exclude API-only refusal; covered by UseOnlyShareRefusalTest::testAPastEndDateIsABadRequest (phpunit).

- **GIVEN** a vault owner in the share dialog
- **WHEN** they submit an end date in the past
- **THEN** the system MUST reject the request with a bad-request response

### Requirement: The server stops serving an expired copy at its end date

Every read path that serves a recipient's secrets (the secret list and detail, the extension match, unified search and the offline manifest) MUST exclude a copy whose `access_expires_at` has passed, using the database clock.

#### Scenario: Access ends on time
@e2e exclude Server-side read path; covered by ExpiredCopyReadPathsTest::testTheListLeavesTheExpiredCopyOut and ::testTheDetailReadAnswersTheExpiredCopyAsUnknown (phpunit).

- **GIVEN** Carla's copy with an end date of today at 17:00
- **WHEN** she opens the secret list at /secrets at 17:01
- **THEN** "Payroll portal" MUST NOT be listed
- **AND** `GET /api/v1/secrets/{id}` for her copy MUST answer as for an unknown secret

### Requirement: A background job removes expired access

A background job running every 15 minutes MUST revoke expired share targets through the existing revocation path, remove expired team-folder memberships through the existing removal path, and recompute the flags of copies still covered by another grant.

#### Scenario: The copy is deleted after its end
@e2e exclude Background job with no UI surface; covered by ShareExpiryTest::testAnExpiredDirectShareIsRevokedAsTheOwner (phpunit).

- **GIVEN** an expired share target
- **WHEN** the job runs
- **THEN** the share target and Carla's copy MUST be deleted

### Requirement: An expiring copy cannot be shared onward

The system MUST refuse any share whose source is a copy with an end date, by every path that creates a share, and MUST leave such copies out of team-folder fan-out. A delegate shares onward only on a grant that is itself unrestricted: a grant past its end date counts for nothing, even before the expiry job removes it, and an expiring grant cannot mint a full copy even when another grant on the same copy is permanent but use-only.

#### Scenario: Carla cannot extend her own access
@e2e exclude API-only refusal; covered by UseOnlyShareRefusalTest::testAnExpiringCopyCannotBeSharedOnward (phpunit).

- **GIVEN** Carla's expiring copy
- **WHEN** she tries to share it with her personal account
- **THEN** the system MUST refuse and create no copy

### Requirement: People are told before and when access ends

The recipient MUST be notified a day before the end date and when access ends. The owner MUST be notified when access ends; for a share that was not use-only the notice MUST suggest rotating the value because the recipient could see it.

#### Scenario: Owner gets a rotation hint
@e2e exclude Notification from a background job; covered by ShareExpiryTest::testHolderAndOwnerAreToldWhenAccessEnded (phpunit).

- **GIVEN** a non-use-only share to Carla that just expired
- **WHEN** the job removes it
- **THEN** the owner MUST receive a notification that Carla's access ended and that Carla could see the password

### Requirement: Offline copies respect the end date

The offline manifest MUST carry each copy's `accessExpiresAt`, and the offline client MUST refuse to decrypt a copy past it and drop it at the next sync.

#### Scenario: An offline snapshot past the end date
@e2e exclude Covered by tests/store/offlineEndedCopy.spec.js 'decrypts nothing, asks the server nothing and says the access ended' (opening the ended copy from the offline snapshot throws 'Your access to this secret has ended' with no decrypt) and 'still opens a copy whose end is ahead from the same snapshot' (vitest).

- **GIVEN** Carla's offline snapshot holding a copy whose end date has passed
- **WHEN** she unlocks offline and opens it
- **THEN** the web app MUST NOT decrypt it and MUST say her access ended
