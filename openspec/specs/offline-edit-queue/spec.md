# Offline edit queue Specification

**Status**: done

**OpenSpec changes:**
- [clients-offline-edits](../../changes/archive/2026-10-02-clients-offline-edits/) _(archived 2026-10-02)_

## Purpose
A user reading the vault from the offline cache can create, edit, move and delete secrets when the administrator allows it. Each change waits in a local queue sealed to the user's own certificate and replays through the online paths when the browser is back online and unlocked, with the recipient fan-out computed at that moment. A secret changed on the server meanwhile is never overwritten without the user's choice. Parity row clients-19.

## Requirements

### Requirement: Offline changes go into a sealed local queue

When the administrator setting `offline_edits_enabled` is true and the vault is served from the offline cache, the web app MUST let the user create, edit, move and delete secrets, and MUST store each change as a queue entry in IndexedDB. Each entry's values and index fields (`name`, `url`, `typeId`, `folderId`) MUST be sealed to the owner's own certificate; only the entry id, the operation, the secret id, `baseUpdatedAt`, `sourceBaseUpdatedAt`, `conflictUpdatedAt` and `conflictSourceUpdatedAt` (the versions a replay's 409 left the conflict on), the queue time and the suite id MAY be stored in plain. The offline manifest MUST carry `sourceUpdatedAt`, the source's version, on every copy row (null for an own secret and when the source is gone), the offline snapshot MUST keep it on each cached row in plain, as it keeps `updatedAt`, and an edit of a copy made offline MUST record it as the entry's `sourceBaseUpdatedAt` (null when the cached row carries none); changes to one secret that are combined into one entry MUST keep the first one recorded. The vault view MUST show queued changes marked as not synced.

#### Scenario: A field worker rotates a password with no signal

- **GIVEN** a vault owner reading their vault offline with offline edits enabled
- **WHEN** they edit the password of the secret "Pump station router" in the secret list at /secrets and save
- **THEN** the secret MUST show the new value marked "Not synced yet"
- **AND** the IndexedDB queue MUST hold one entry whose stored form contains neither the new password nor the name "Pump station router" in plain

#### Scenario: Offline edits disabled keeps the cache read-only
@e2e exclude Store-level refusal; covered by tests/store/offlineQueue.spec.js 'refuses with an explanation when offline edits are off, and queues nothing' (read-only offline message) (vitest).

- **GIVEN** offline edits are disabled by the administrator
- **WHEN** a vault owner reading offline tries to edit a secret
- **THEN** the action MUST be prevented with an explanation that Keepiq is read-only offline

#### Scenario: An offline edit of a copy records the source version it was made from
@e2e exclude Queue logic; covered by tests/vitest/offline-queue.spec.js 'keeps the first source version recorded in an update chain' and tests/store/offlineQueue.spec.js 'keeps the source version it was made from and replays with it, so a source that moved meanwhile is a conflict' (vitest).

- **GIVEN** a team-folder member reading offline, from the snapshot of their last online unlock, a copy whose manifest row carried the source's `sourceUpdatedAt`
- **WHEN** they change its password and later its login, both before reconnecting
- **THEN** the queue MUST hold one entry whose `sourceBaseUpdatedAt` is that `sourceUpdatedAt`, the version the first change was made from

### Requirement: Sharing and membership actions stay online-only

The web app MUST keep sharing, unsharing, link shares, sends, team-folder membership, folder create and delete, and attachment actions unavailable while the vault is served from the offline cache, whatever the offline edits setting, and MUST explain why.

#### Scenario: Share is disabled offline

- **GIVEN** a vault owner reading offline with offline edits enabled
- **WHEN** they open the share dialog for a secret
- **THEN** the share action MUST be disabled with an explanation that sharing needs a connection

### Requirement: Replay runs through the online paths with a fresh fan-out

When the browser is online and the vault is unlocked, the web app MUST replay queued entries oldest first through the same create, update and delete actions an online edit uses. For a secret with recipients it MUST fetch the write context at replay time and encrypt the new value for each recipient certificate returned at that moment. The queue MUST NOT contain, and replay MUST NOT send, recipient ciphertext made before the replay.

#### Scenario: A recipient added while offline receives the change
@e2e exclude Replay logic; covered by tests/store/offlineQueue.spec.js 'saves a value edit with every copy in one share save, encrypted for the recipients of replay time' (vitest).

- **GIVEN** a vault owner who edited a shared secret offline, and a second recipient added to that secret by a co-owner in the meantime
- **WHEN** the owner reconnects and unlocks
- **THEN** the replay MUST encrypt the new value for both the original and the new recipient using certificates fetched at replay time
- **AND** both recipients MUST see the new value

### Requirement: Concurrent server changes are never overwritten silently

`PUT /api/v1/secrets/{id}` and `DELETE /api/v1/secrets/{id}` MUST accept an optional `baseUpdatedAt`; when it is present and differs from the stored `updatedAt`, the server MUST change nothing and answer `409 Conflict` with the current row. A `PUT` without `baseUpdatedAt` is not compared with a client base, but a change that lands between the server's read of the secret and its write MUST NOT be overwritten: the server MUST apply the update once more to the secret as it is now, which keeps that change as a version, and when the secret changes again during that second attempt, change nothing and answer `409 Conflict` with the current row. On a 409 the web app MUST stop that entry and let the user keep their offline version or the server version.

#### Scenario: The secret changed online meanwhile
@e2e exclude Covered by SecretServiceTest::testUpdateWithAStaleBaseChangesNothing and SecretUpdateControllerTest::testAStaleBaseAnswers409WithTheCurrentRow (a stale baseUpdatedAt answers 409 with the current row and changes nothing) (phpunit), tests/store/offlineQueue.spec.js 'a 409 keeps the entry for the user, and "keep mine" replays on the server version' (vitest) and tests/components/OfflineEdits.spec.js 'the conflict dialog' '%s applies the choice' (both versions shown, keep mine / keep server applied) (vitest).

- **GIVEN** a vault owner who edited a secret offline, and the same secret changed from another browser after the snapshot was taken
- **WHEN** the owner reconnects and the replay sends the update with the snapshot's `baseUpdatedAt`
- **THEN** the server MUST answer 409 and leave the secret unchanged
- **AND** the web app MUST show both versions and apply the owner's choice

#### Scenario: Clients without the precondition are unaffected
@e2e exclude Server-side update path; covered by SecretServiceTest::testUpdateWithAMatchingOrAbsentBaseUpdates (phpunit).

- **GIVEN** an online client that sends `PUT /api/v1/secrets/{id}` without `baseUpdatedAt`
- **WHEN** the request is processed and no other save changes the secret while it is processed
- **THEN** the server MUST update the secret as it did before this change

#### Scenario: A save that lands during an update without a base is kept
@e2e exclude Server-side update path; covered by SecretUpdateControllerTest::testAnUpdateWithoutABaseRunsOnceMoreOnTheCurrentRow (version snapshot kept, update applied to the current row) and SecretUpdateControllerTest::testAnUpdateWithoutABaseThatMovesTwiceAnswers409 (409 with the current row) (phpunit).

- **GIVEN** an owner's share-save of a shared secret that is still writing its copies
- **WHEN** the browser extension sends `PUT /api/v1/secrets/{id}` for that secret without `baseUpdatedAt`, read before the share-save committed
- **THEN** the server MUST keep the share-save's value as a version and apply the update to the secret as the share-save left it
- **AND** when the secret changes again during that second attempt, the server MUST answer 409 with the current row and leave the secret unchanged

### Requirement: Failed entries are kept, never dropped silently

A replay answered with 403 or 404, a share-save refused with 400, a share-save stopped by a partner (one that can't be reached, whose certificate no longer matches the root pinned here, or to which outbound sharing is turned off), by the partner lookup limit or by a partner certificate this device's clock rejects, or a share-save of a copy the user may only view (user-sharing, "View-Only Copies") MUST move the entry to a failed list where the user can copy their values (decrypted in the browser) or discard the entry, with the reason shown next to it, also after a reload. For a share-save stopped by partners, the entry MUST keep each partner's cloud id with its own reason and name each partner with that reason. Offline the web app doesn't know a copy's grade, so it lets the user edit any copy; the replay MUST refuse a value change of a view-only copy in the browser, before anything is sent. An entry stopped by a partner, the lookup limit or this device's clock MUST also offer to try again; one refused as view-only MUST NOT, as no retry can save it. A 423 or a network error MUST keep the entry queued. A failed entry MUST NOT stop the replay of the entries after it.

#### Scenario: Write grade removed while offline
@e2e exclude Replay logic; covered by tests/store/offlineQueue.spec.js 'an edit of a copy without a write grade fails with its reason, sends nothing, is not retried, and the queue goes on' (vitest).

- **GIVEN** a team-folder member who edited a folder secret offline, and whose grade was lowered to read meanwhile
- **WHEN** the replay runs
- **THEN** the replay MUST send nothing for the entry and write neither the member's copy, the source nor any other copy
- **AND** the entry MUST move to the failed list with the reason that the secret is shared with the member to view only, with copy and discard actions and without one to try again

#### Scenario: A refused share-save is kept
@e2e exclude Replay logic and the sync panel; covered by tests/store/offlineQueue.spec.js 'a share save the server refuses with 403 fails the entry and keeps it, and the queue goes on' and 'a share save the server refuses as malformed fails the entry with its reason' (403 and 400), and tests/components/OfflineSyncPanel.spec.js 'lists a refused share save under the changes that could not sync, with copy and discard' (vitest).

- **GIVEN** a queued edit of a shared secret
- **WHEN** the replay's share-save is refused with 403 or 400
- **THEN** the entry MUST appear under "Changes that could not sync" with copy and discard actions

#### Scenario: An unreachable partner doesn't hold up the queue
@e2e exclude Replay logic; covered by tests/store/offlineQueue.spec.js 'an unreachable partner fails the entry with its reason, and the queue goes on' (vitest).

- **GIVEN** two queued edits, the first of a secret shared with a partner instance that doesn't answer
- **WHEN** the replay runs
- **THEN** the first entry MUST move to the failed list with the reason that the partner can't be reached
- **AND** the second entry MUST be replayed

#### Scenario: A partner certificate the clock rejects doesn't hold up the queue
@e2e exclude Replay logic; covered by tests/store/offlineQueue.spec.js "a partner certificate this device's clock rejects fails the entry with the clock text, and later entries are not held" (vitest).

- **GIVEN** two queued edits, the first of a secret shared with a partner whose certificate this device's clock places outside its validity
- **WHEN** the replay runs
- **THEN** the first entry MUST move to the failed list with the reason that the partner's certificate is not valid by this device's clock, with copy, discard and try-again actions
- **AND** the second entry MUST be replayed

#### Scenario: Each partner keeps its own reason
@e2e exclude A partner organisation needs a second instance; covered by tests/store/offlineQueue.spec.js 'names each partner with its own reason, also after a reload' (Bob with the certificate reason, Carol with outbound sharing off, before and after the queue is read again) (vitest).

- **GIVEN** a queued edit of a secret shared with Bob on `cloud.partner.example`, whose certificate no longer matches the root pinned here, and with Carol on `cloud.other.example`, to which outbound sharing is turned off
- **WHEN** the replay runs
- **THEN** the entry MUST move to the failed list naming Bob's organisation with the certificate reason and Carol's with the reason that sharing to it is turned off
- **AND** after a reload the entry MUST still name both with their reasons

### Requirement: Pending changes block logout and rotation

The web app MUST warn before logout while entries are pending, MUST refuse to start a suite rotation while entries are pending, and after a rotation made on another device MUST ask once for the previous master password to reopen the entries with the cached old suite envelope, or let the user discard them.

#### Scenario: Rotation waits for the queue
@e2e exclude Store-level refusal; covered by tests/store/offlineQueue.spec.js 'refuses a compromise recovery rotation while changes are pending' (vitest).

- **GIVEN** a vault owner with two pending offline changes
- **WHEN** they start a compromise recovery rotation
- **THEN** the web app MUST refuse and ask them to sync or discard the changes first

### Requirement: Administrators control offline edits

The system MUST provide an admin setting `offline_edits_enabled`, default false, shown next to `offline_cache_enabled` and carried in the offline manifest. When offline caching is disabled, the next online unlock MUST replay the queue before purging the cache and the queue.

#### Scenario: Administrator enables offline edits

- **GIVEN** an administrator on the offline cache section of the Keepiq admin settings
- **WHEN** they turn on offline edits and a user next syncs online
- **THEN** the offline manifest MUST report `offlineEditsEnabled` true and the user's offline view MUST allow edits

### Requirement: Replay saves value changes through the share-save

A queued update that changes a value, login or additional fields MUST be replayed as one share-save with the `baseUpdatedAt` stored in the entry (and, on a copy, the source version stored with it, or the source version of replay time when none was stored), encrypted for the copies and partner shares the server names at replay time. A 409 `stale` or `stale_source` MUST become a conflict the user resolves. Keeping their change MUST replay it on the versions of that conflict, the same before and after a reload: the row version a `stale` 409 returned and, on a copy, the source version the 409 named as `sourceUpdatedAt`, which a share-save of a copy carries with both `stale` and `stale_source`, so no read follows the 409. The entry MUST store them with the conflict as `conflictUpdatedAt` and `conflictSourceUpdatedAt`, apart from the `baseUpdatedAt` and `sourceBaseUpdatedAt` the edit was made from, and a version the conflict gave none of MUST stay the one the edit was made from. An edit that merged request-filled pending blobs MUST name them in its sealed body by their SHA-256, which the replay never sends. Keeping the change MUST send as its `mergedPending` count only the leading blobs of the pending list the `stale` 409's row returned that the edit merged, stored with the conflict, and no count when that row returned no pending list, so a blob filled after the edit is never dropped. An entry left from before this change whose owner row saved but whose recipient sync did not MUST be saved again through share-save when the row still holds the entry's ciphertext, without its `mergedPending` count, and MUST be dropped when the row changed since.

#### Scenario: A shared secret edited offline reaches every copy
@e2e exclude Replay logic; covered by tests/store/offlineQueue.spec.js 'saves a value edit with every copy in one share save, encrypted for the recipients of replay time' and 'a failed share save writes nothing and keeps the whole entry queued' (vitest).

- **GIVEN** an owner who changed the password of a shared secret offline
- **WHEN** the owner reconnects and unlocks
- **THEN** the replay MUST save the owner's row and every copy in one share-save, or save nothing

#### Scenario: Keeping mine after the source moved

- **GIVEN** a queued edit of a copy whose replay was refused with 409 `stale_source`
- **WHEN** the user keeps their change
- **THEN** the replay MUST send the source version that 409 named, and save when the source has not moved again
- **AND** after a reload, the replay MUST send the same version, stored with the conflict, not the source version the edit was made from
- @e2e exclude covered by tests/store/offlineQueue.spec.js::keeps the source version it was made from and replays with it, so a source that moved meanwhile is a conflict (keep mine sends the source version the 409 named, and saves once the source holds still) and ::after a reload, "keep mine" on a stale source replays with the source version that 409 named, and saves (vitest, run green locally)

#### Scenario: Keeping mine after the copy moved

- **GIVEN** a queued edit of a copy whose replay was refused with 409 `stale`, because the owner saved the secret meanwhile
- **WHEN** the user keeps their change, before or after a reload
- **THEN** the replay MUST send the copy version and the source version that 409 named, and save when neither has moved again
- **AND** when the copy was written after its source, such as by a change of only its folder, the 409 names the source version the edit was made from, so keeping the change MAY first be refused with 409 `stale_source` and cost the user one more choice before it saves
- @e2e exclude covered by tests/store/offlineQueue.spec.js::"keep mine" on a stale copy replays on the copy and source versions that 409 named (before and after a reload) and ::"keep mine" on a stale copy keeps the source version that 409 named, so a source that moved right after it is refused again, not saved over (vitest, run green locally)

#### Scenario: Keeping mine keeps a request fill that came after another device merged

@e2e exclude It takes a second device's merge and a request fill while one browser is offline, which the e2e instance cannot stage; tests/store/offlineQueue.spec.js "request fills merged by an offline edit (keepiq#1268)" replays it through the real stores, and tests/vitest/offline-queue.spec.js checks the recount.

- **GIVEN** a queued edit of the additional fields that merged two request-filled blobs, and another device that merged and saved them meanwhile, after which a new fill arrived
- **WHEN** the replay is refused with 409 `stale` and the user keeps their change, before or after a reload
- **THEN** the replay MUST send no `mergedPending` count, so the new fill stays pending for the next open
- **AND** when the server still holds some of the merged blobs at the head of its list, the replay MUST send their number as the count

#### Scenario: A pending sync from before the change is finished
@e2e exclude Replay logic; covered by tests/store/offlineQueue.spec.js 'an entry left at "sync" is saved with its copies while the row still holds it, without the merge count' (one share save on the unchanged row's version with the queued ciphertext, no mergedPending, queue emptied) (vitest).

- **GIVEN** a queued entry whose owner row saved but whose recipient sync was still pending, and an owner row that hasn't changed since
- **WHEN** the replay runs
- **THEN** it MUST send one share-save for that row's ciphertext without a `mergedPending` count
