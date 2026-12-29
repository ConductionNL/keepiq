# federated-sharing Specification

## Purpose
TBD - created by archiving change sharing-federated-recipients. Update Purpose after archive.

## Requirements

### Requirement: Administrators approve and pin partner instances

The system MUST let an administrator, after Nextcloud password confirmation, add a partner instance by URL, MUST read and show the partner's Keepiq root certificate fingerprint from its discovery document for confirmation, and MUST store the pinned fingerprint with separate outbound and inbound permissions. The system MUST let an administrator re-pin a partner the same way: after Nextcloud password confirmation, it MUST read the partner's discovery document again, MUST show the published fingerprint next to the pinned one with a warning that it replaces the root this server trusts for that partner, MUST ask the administrator to confirm that the partner's administrator confirmed the new fingerprint out of band, and MUST store it only when it is still the one the administrator confirmed and the partner's host has not changed. Reading a discovery document MUST NOT follow a redirect; a redirect MUST be refused as a partner that could not be reached. With no partner, the system MUST NOT offer, send or accept any federated share. On a Nextcloud version below 33 the section MUST explain that federation needs Nextcloud 33 and MUST keep federation off.

#### Scenario: Administrator adds a partner

- **GIVEN** an administrator on the federation section of the Keepiq admin settings on Nextcloud 33
- **WHEN** they add `https://cloud.partner.example`, compare the shown fingerprint with the partner's administrator, and allow outbound and inbound
- **THEN** the partner MUST be stored with the pinned fingerprint and both permissions

#### Scenario: Administrator re-pins a renewed partner root

- **GIVEN** a partner `cloud.partner.example` whose administrator renewed its Keepiq root
- **WHEN** an administrator here chooses Re-pin on that partner, compares the shown new fingerprint with the partner's administrator, and confirms it with their password
- **THEN** the partner MUST be stored with the new fingerprint, keeping its outbound and inbound permissions
- **AND** the audit log MUST record the re-pin with the partner, the old and new fingerprint and the administrator
- **AND** the next save of a secret shared to a user there MUST verify that user's certificate against the new fingerprint

#### Scenario: The published root changed after the preview
@e2e exclude Admin API refusal with no visual check of its own; covered by FederationPartnerTest::testARefusedRepinKeepsThePin, data set 'published root changed after the preview' (phpunit).

- **GIVEN** an administrator who opened Re-pin on a partner and was shown fingerprint A
- **WHEN** the partner publishes fingerprint B before the administrator confirms A
- **THEN** the re-pin MUST be refused and the pinned fingerprint MUST stay as it was

#### Scenario: Nothing to re-pin

- **GIVEN** a partner that still publishes the pinned fingerprint
- **WHEN** an administrator chooses Re-pin on it
- **THEN** the system MUST say the partner still publishes the pinned root and MUST NOT offer to confirm

#### Scenario: No partner, no federation

- **GIVEN** an instance with no partner
- **WHEN** a vault owner opens the share dialog
- **THEN** the dialog MUST NOT offer a federated recipient

### Requirement: Certificate lookup is signed, allowlisted and verified in the browser

The system MUST fetch a federated recipient's certificate only from an outbound partner, as a signed OCM request. A partner MUST answer only signed requests from its own inbound partners about users who allow receiving from other organisations, and MUST answer every other case as for an unknown user. The owner's browser MUST refuse a lookup answer for another cloud id than the one asked for, after applying the server's normalisation of backslashes, `/index.php` and trailing slashes to the requested id and ignoring the scheme and the host's ASCII case on both sides. It MUST refuse a certificate whose chain does not end at the pinned partner root, whose intermediate is self-issued, whose recipient certificate is marked as a CA, or whose common name is not the recipient's cloud id, ignoring only the scheme, trailing slashes and the host's ASCII case, and MUST show the certificate fingerprint before encrypting. These two browser checks, and the recipient's server checking the recipient a pulled share names, MUST split user and remote at the last `@` before the first `/` or `:`, as Nextcloud does, and MUST NOT match a cloud id whose host is empty or ends in `:` (an empty port or a second scheme), whose remote holds an `@` before its path, or that still holds a backslash or `//index.php`. A `/index.php` in the path is kept, where Nextcloud cuts it off; a `//index.php` is refused, as there Nextcloud's cut can reach into the scheme and read another host. The pinned root reaches the browser in the owner's own server's answer, so the browser trusts its own server: that server holds the data and serves the web app, so a pin it can't change would not protect against it.

#### Scenario: A verified remote certificate
@e2e exclude A partner organisation needs a second instance with a pinned CA; the share dialog is mounted with the real verifier on real openssl certificates in tests/components/FederatedShareForm.spec.js 'shows the fingerprint of a verified certificate and sends only ciphertext' (vitest).

- **GIVEN** a vault owner on an instance that pinned `cloud.partner.example`, and `bob@cloud.partner.example` who allows receiving
- **WHEN** the owner enters Bob's cloud id in the share dialog
- **THEN** the browser MUST verify Bob's certificate against the pinned root and show its fingerprint

#### Scenario: A certificate from another root is refused
@e2e exclude A partner organisation needs a second instance with a pinned CA; the share dialog is mounted with the real verifier on real openssl certificates in tests/components/FederatedShareForm.spec.js 'refuses a chain that ends at another root and encrypts nothing' (vitest).

- **GIVEN** a lookup answer whose chain ends at a root other than the pinned one
- **WHEN** the browser checks it
- **THEN** the share dialog MUST refuse to encrypt and say the certificate could not be verified

#### Scenario: An answer for another account is refused
@e2e exclude A partner organisation needs a second instance with a pinned CA; the share dialog is mounted with the real verifier on real openssl certificates in tests/components/FederatedShareForm.spec.js 'refuses an answer for another account, though its certificate names it' (vitest).

- **GIVEN** the owner enters `bob@cloud.partner.example`
- **WHEN** the lookup answers with a verifying certificate for `mallory@cloud.partner.example`
- **THEN** the share dialog MUST refuse to encrypt and say the certificate could not be verified

#### Scenario: A cloud id names the same user everywhere
@e2e exclude A partner organisation needs a second instance with a pinned CA; the share dialog is mounted with the real verifier on real openssl certificates in tests/components/FederatedShareForm.spec.js 'accepts a cloud id whose user holds an @, as Nextcloud reads it' (vitest).

- **GIVEN** the owner enters `alice@example.com@Cloud.Partner.example`
- **WHEN** the lookup answers with a verifying certificate for `alice@example.com@cloud.partner.example`
- **THEN** the browser MUST accept it as the user `alice@example.com` on `cloud.partner.example`, as Nextcloud reads it

#### Scenario: A cloud id whose remote holds an `@` is refused
@e2e exclude A partner organisation needs a second instance with a pinned CA; the share dialog is mounted with the real verifier on real openssl certificates in tests/components/FederatedShareForm.spec.js 'refuses a cloud id whose remote holds an @' (vitest).

- **GIVEN** `bob@cloud.partner.example` who allows receiving, and the owner enters `bob@hostB:443@cloud.partner.example`
- **WHEN** the partner answers with Bob's verifying certificate
- **THEN** the share dialog MUST refuse to encrypt and say the certificate could not be verified

#### Scenario: The path of a cloud id keeps its case
@e2e exclude A partner organisation needs a second instance with a pinned CA; the share dialog is mounted with the real verifier on real openssl certificates in tests/components/FederatedShareForm.spec.js 'keeps the case of a cloud id path' (vitest).

- **GIVEN** the owner enters `bob@cloud.partner.example/nc`
- **WHEN** the lookup answers with a verifying certificate for `bob@cloud.partner.example/NC`
- **THEN** the share dialog MUST refuse to encrypt and say the certificate could not be verified

#### Scenario: A CA certificate as the recipient's is refused
@e2e exclude A partner organisation needs a second instance with a pinned CA; the share dialog is mounted with the real verifier on real openssl certificates in tests/components/FederatedShareForm.spec.js 'refuses a recipient certificate marked as a CA, though it chains and names the account' (vitest).

- **GIVEN** a lookup answer whose chain ends at the pinned root and whose recipient certificate names Bob but is marked `cA=TRUE`
- **WHEN** the browser checks it
- **THEN** the share dialog MUST refuse to encrypt and say the certificate could not be verified

#### Scenario: Directory probing learns nothing
@e2e exclude Server-to-server OCM answer with no UI surface; covered by FederationOcmRequestListenerTest::testEveryRefusalLooksLikeAnUnknownUser (phpunit).

- **GIVEN** an instance that is not an inbound partner of `cloud.partner.example`
- **WHEN** it asks the partner for the certificate of `bob@cloud.partner.example`
- **THEN** the partner MUST answer exactly as it does for a user who does not exist

### Requirement: Federated shares carry only browser-made ciphertext

The owner's browser MUST encrypt the value, login and additional fields, and the `totp` and `passkeys` fields where the partner stores them, for the verified recipient certificate and send only that ciphertext with the plain name and URL. The sending server MUST announce the share over OCM with resource type `keepiq-secret` without the ciphertext. The receiving server MUST store an inbound share as pending and notify the recipient, and only after acceptance MUST pull the ciphertext with the share's shared secret in a signed request and store it as a read-only secret owned by the recipient.

`totp` and `passkeys` are newer than the rest of this exchange, and a partner on an older Keepiq would drop them without a word. Each instance therefore advertises the value fields beyond `key`, `login` and `additionalFields` it stores as `valueFields`: in its certificate lookup answer, which the asking server records on the partner row, and in every pull request it sends. The answer's `valueFields` is not covered by the browser's certificate check, so a change of the recorded list MUST be audited as `federation_partner.value_fields_changed` with the field names only, a dropped field MUST be logged as a warning, and the admin partners API MUST return the recorded list.

#### Scenario: A partner that cannot store a TOTP seed is refused one

@e2e exclude A server-side refusal before any write; covered by PHPUnit (FederatedValueFieldsTest).
- **GIVEN** Bob's partner advertised no `valueFields`
- **WHEN** Alice shares, updates or share-saves a login whose entry for Bob carries a non-null `totp` or `passkeys`
- **THEN** the server MUST answer 409 `partner_upgrade_required` with `requiredVersion` (and `shareId` on a share-save) before anything is written
- **AND** an entry that carries those fields as null, or leaves them out, is accepted

#### Scenario: A new partner share must mirror the source's TOTP seed and passkeys

@e2e exclude A server-side refusal before any write; covered by PHPUnit (FederatedValueFieldsTest).
- **GIVEN** Alice's login holds a `totp` value and no `passkeys`, and Bob's partner stores both fields
- **WHEN** Alice shares it with Bob leaving out `totp`, or carrying a `passkeys` value, or updates the share with a `passkeys` value
- **THEN** the server MUST answer 400 `copy_fields_mismatch` before anything is written or announced
- **AND** for a partner that cannot store `totp`, leaving it out or sending null is accepted

#### Scenario: A pull that does not declare a held field gets the unknown answer

@e2e exclude Server-to-server pull over OCM; covered by PHPUnit (FederatedValueFieldsTest).
- **GIVEN** Alice's share to Bob holds a `totp` value
- **WHEN** Bob's server pulls it without declaring `totp` in `valueFields`
- **THEN** Alice's server MUST answer as for an unknown share, and log a warning naming the partner and the undeclared field

#### Scenario: A left-out field is kept under the same certificate and cleared under a new one

@e2e exclude Ciphertext bookkeeping on the share row; covered by PHPUnit (FederatedValueFieldsTest).
- **GIVEN** Alice's share to Bob holds a `totp` value
- **WHEN** an update for Bob leaves `totp` out
- **THEN** the share MUST keep its `totp` if the browser encrypted for the certificate the share already had
- **AND** it MUST clear it if the certificate changed, so nothing stays encrypted for a key Bob no longer holds
- **AND** if the certificate changed, Alice's login still holds a `totp` value and Bob's partner stores the field, the update MUST be refused with 400 `copy_fields_mismatch` before anything is written, as a new share is

#### Scenario: Bob accepts a shared login

- **GIVEN** a pending federated share from `alice@cloud.city.example` to Bob
- **WHEN** Bob accepts it under "Incoming from other organisations"
- **THEN** his server MUST pull the ciphertext and store a read-only secret in Bob's vault marked as coming from `alice@cloud.city.example`
- **AND** Bob's browser MUST decrypt it with Bob's own key

#### Scenario: A non-partner cannot deliver
@e2e exclude Server-to-server delivery with no UI surface; covered by FederatedShareReceiveTest::testARefusedShareStoresNothingAndTellsNoOne (phpunit).

- **GIVEN** an OCM share of type `keepiq-secret` from an instance that is not an inbound partner
- **WHEN** Bob's server receives it
- **THEN** it MUST reject the share and store nothing

### Requirement: Owner updates reach the remote copy and revocation removes it

When the owner updates a federated shared secret, the owner's browser MUST encrypt the new value for each federated recipient with a freshly verified certificate and send it in the owner's share-save, and the sending server MUST send an OCM `SHARE_UPDATED` notification after which the receiving server pulls the new ciphertext. When the owner changes only the plain name or URL, the sending server MUST send `SHARE_UPDATED` to each live federated recipient without new ciphertext, one notification per recipient, so the copy follows. Revoking MUST send `SHARE_UNSHARED`, after which the receiving server MUST delete the copy. When the shared secret is deleted for good, by purging it from the trash, by the trash retention job or by deleting the owner's account, the sending server MUST revoke each of its partner shares the same way, and keep retrying the `SHARE_UNSHARED` for at least 30 days while the partner cannot be reached (no answer, a 5xx or a 429), with no more than 6 hours between attempts. Only after 30 days without success MAY it drop the share, recording the failure in the audit trail. When the partner refuses it outright, with a 4xx other than 429, at the 6th attempt or any later one, the sending server MUST drop the share at that attempt, recording the failure in the audit trail the same way, and MUST NOT send it again. The same holds for a user's copy of a secret shared with them that is deleted for good together with its share, because the owner revokes that share, trashes or purges the secret, ends the team-folder share or the user leaves the group it came through: the partner shares that user made of the copy MUST be revoked before the copy goes, each `SHARE_UNSHARED` left to the retry job. On such a deletion, a share the recipient declined, and a share whose partner was removed, MUST be removed without a notification and recorded as revoked in the audit trail, except a share already revoked, whose pending `SHARE_UNSHARED` is left to the retry job; a suspended share whose partner is still one is revoked and told like any other. A pending `SHARE_UNSHARED` whose partner was removed after it was queued MUST NOT be sent again: the retry job MUST drop the share and record the failure in the audit trail. When a `SHARE_UNSHARED` arrives for a share the receiving server has already ended, for example because the answer to an earlier one was lost, the receiving server MUST answer it as taken once the shared secret and the partner's signature check out, and MUST NOT count it as a failed request; any other notification for an ended share MUST still be refused. A share whose partner was removed, whose recipient certificate no longer verifies for a reason other than an untrusted root or a certificate not valid at the browser's current time, or whose lookup answers for another cloud id than the share's, MUST be suspended and shown to the owner. When the secret passes to a new owner, its federated shares MUST pass with it in the same transaction, and the sending server MUST NOT serve a federated share whose owner is not the secret's owner.

#### Scenario: A password change reaches Bob

- **GIVEN** a federated share accepted by Bob
- **WHEN** Alice changes the password in her vault
- **THEN** Bob's copy MUST show the new password after his server pulls the update

#### Scenario: A new name reaches Bob

- **GIVEN** a federated share accepted by Bob
- **WHEN** Alice renames the secret or changes its URL, and nothing else
- **THEN** Alice's server MUST send one `SHARE_UPDATED` for Bob's share
- **AND** Bob's copy MUST show the new name or URL after his server pulls the update

#### Scenario: Revocation removes Bob's copy
@e2e exclude Partly covered on Alice's server by tests/Unit/Controller/FederatedShareControllerTest.php::testDestroyRevokesTheShare (revoking asks the service for the owner's share) and tests/Unit/Db/ShareSaveVersionLockTest.php::testTheRetryJobSkipsAnInactiveShareButDeliversARevokesUnshare (the unshare of a revoked share is still delivered); Bob's server deleting the copy needs two instances and is not asserted (phpunit)

- **GIVEN** a federated share accepted by Bob
- **WHEN** Alice revokes it
- **THEN** Bob's server MUST delete the copy from Bob's vault

#### Scenario: Deleting the secret for good removes Bob's copy
@e2e exclude Partly covered on Alice's server by tests/Unit/Service/FederatedNotificationDeliveryGapsTest.php::testADeletedSecretsUnshareWithoutAVersionKeepsRetrying (a deleted secret's SHARE_UNSHARED is scheduled again while Bob's server is unreachable) and tests/Unit/Db/ShareSaveVersionLockTest.php::testAnUnshareDroppedAfterThirtyDaysLeavesARowWrittenMeanwhile (the retry window); the purge triggers and Bob's server deleting the copy are not asserted (phpunit)

- **GIVEN** a federated share accepted by Bob
- **WHEN** Alice's secret is deleted for good, because she purges it from the trash, the retention job purges it or her account is deleted
- **THEN** Alice's server MUST send `SHARE_UNSHARED` for Bob's share, and retry it for at least 30 days while Bob's server cannot be reached
- **AND** Bob's server MUST delete the copy from Bob's vault

#### Scenario: A removed partner is not told
@e2e exclude Background retry with no UI surface; covered by FederatedSourceDeletedTest::testTheRetryJobSendsNoUnshareToARemovedPartner (phpunit).

- **GIVEN** a federated share to Bob, suspended or failed, whose organisation the administrator removed as a partner
- **WHEN** Alice's secret is deleted for good
- **THEN** Alice's server MUST remove the share and record it as revoked in the audit trail
- **AND** Alice's server MUST NOT queue or send a `SHARE_UNSHARED` to Bob's server
- **AND** when Bob's organisation is removed only after a `SHARE_UNSHARED` for one of its shares was queued, the retry job MUST drop that share without sending it, recording the failure in the audit trail

#### Scenario: A received copy deleted for good ends its partner shares
@e2e exclude Server-side cascade with no UI surface; covered by FederatedSourceDeletedTest::testAPartnerSharedCopyDeletedForGoodEndsItsPartnerShare (phpunit).

- **GIVEN** Carol shared a secret with Bob, and Bob shared his full-access copy with a partner recipient
- **WHEN** Bob's copy is deleted for good with its share, because Carol revokes the share, trashes or purges her secret, ends the team-folder share, or Bob leaves the group the share came through
- **THEN** Bob's partner share MUST be revoked before his copy goes, with `SHARE_UNSHARED` pending
- **AND** the retry job MUST send it, so the partner deletes its copy

#### Scenario: An unreachable partner is retried for 30 days
@e2e exclude Background retry with no UI surface; covered by FederatedSourceDeletedTest::testAnUnreachablePartnerIsRetriedForThirtyDaysThenTheShareIsDropped and ::testALateFailedAttemptWaitsTheSixHourCap (phpunit).

- **GIVEN** a federated share accepted by Bob, whose server is down for a day
- **WHEN** Alice's secret is deleted for good
- **THEN** Alice's server MUST keep retrying the `SHARE_UNSHARED`, at most 6 hours apart, and MUST NOT give it up after a fixed number of attempts
- **AND** once Bob's server is back and takes it, Bob's copy MUST be deleted
- **AND** only a share still not taken after 30 days MAY be dropped, with the failure recorded in the audit trail

#### Scenario: A partner that refuses the unshare is not retried for 30 days
@e2e exclude Background retry with no UI surface; covered by FederatedSourceDeletedTest::testAPartnerThatRefusesTheUnshareIsDroppedAfterSixTries (phpunit).

- **GIVEN** a federated share accepted by Bob, whose server answers every `SHARE_UNSHARED` for it with a 400
- **WHEN** Alice's secret is deleted for good
- **THEN** Alice's server MUST drop the share after the 6th refused attempt, with the failure recorded in the audit trail
- **AND** Alice's server MUST NOT send that `SHARE_UNSHARED` again

#### Scenario: A repeated unshare is taken
@e2e exclude Server-to-server notification with no UI surface; covered by FederatedRemoteChangeTest::testARepeatedUnshareIsTakenAndChangesNothing (phpunit).

- **GIVEN** Bob's server deleted his copy after a `SHARE_UNSHARED`, but its answer never reached Alice's server
- **WHEN** Alice's server sends the `SHARE_UNSHARED` again
- **THEN** Bob's server MUST answer it as taken, so Alice's server stops retrying
- **AND** Bob's server MUST NOT count it as a failed request against Alice's server

#### Scenario: Bob's share follows the secret to a new owner
@e2e exclude Ownership passes in the data layer with no screen of its own; covered in part by PartnerShareOwnerTransferTest::testATransferHandsThePartnerSharesToTheNewOwner (Bob's share becomes Dave's, and Dave can then suspend it) and SecretOwnerTransferServiceTest::testTheSecretAndItsSharesChangeOwnerInOneTransaction (phpunit). No test saves the secret again as Dave and reads Bob's share, or checks that Bob's server keeps pulling, so those two ANDs are not asserted.

- **GIVEN** a federated share accepted by Bob
- **WHEN** Alice's secret passes to Dave, through Alice's delegation when her account is deleted or through team offboarding
- **THEN** Bob's share MUST be Dave's, so Dave can revoke or suspend it
- **AND** Dave's next share-save of the secret MUST write Bob's share, whether Dave saves the source or his own copy of it
- **AND** Bob's server MUST keep pulling the share

#### Scenario: A removed partner suspends the share

- **GIVEN** a secret shared with Bob on `cloud.partner.example`
- **WHEN** an administrator removes that partner and Alice then saves a new password
- **THEN** Alice's lookup MUST answer `not_a_partner` with 403
- **AND** the save MUST go through with Bob's share suspended

#### Scenario: A re-added partner takes its shares back
@e2e exclude covered by tests/Unit/Service/PartnerShareAdoptionTest.php::testSharesOfTheRemovedRecordOnTheSameHostNameTheNewPartner (outbound and inbound rows of the removed record on that host name the new partner; the repoint sets only partner_id, so a suspended share stays suspended) and tests/Unit/Service/FederatedShareResumeTest.php::testASuspendedShareResumesWithTheValueEncryptedNow (the owner's resume goes live and delivers SHARE_UPDATED) (phpunit).

- **GIVEN** Alice's share with Bob is suspended because an administrator removed `cloud.partner.example`
- **WHEN** an administrator adds `cloud.partner.example` as a partner again and Alice resumes the share
- **THEN** the share MUST name the new partner record, so Bob's server takes the `SHARE_UPDATED` and pulls the current value
- **AND** on Bob's side, an inbound share from a removed partner MUST name that partner again once it is re-added, so its updates are taken
- **AND** a share stays suspended until its owner resumes it

### Requirement: Remote copies are read-only

Read-only covers the value and the sharing, not where the recipient files the copy. The system MUST refuse, for its owner, any change of a read-only secret's value, login, additional fields, name, URL or type, a sync, onward sharing and link-share creation. The system MUST allow a change of only its folder, and a change of its folder MUST NOT keep a version of it: its versions can never be restored, and the next value the sharing organisation sends overwrites it without one. The web app MUST NOT offer Restore or Compare on a read-only copy's versions, and a restore of one of its versions, through `POST /api/v1/versions/{id}/restore` or a share-save with `restoredFrom`, MUST answer 428 with `error` `forbidden` and change nothing. When the recipient declines a pending share, or moves an accepted copy to the trash or deletes it for good, the receiving server MUST mark the inbound share declined and send OCM `SHARE_DECLINED` to the owner's instance. The owner's share MUST then show as declined, and the sending server MUST NOT serve it or send further notifications for it. Two cases differ: a suspended share MUST stay suspended, and a share whose revocation is still waiting to reach the recipient, or was given up, MUST be removed, because the decline completes that revocation. When the recipient restores a copy whose share they declined by deleting it, the receiving server MUST send OCM `SHARE_ACCEPTED` to the owner's instance. When the owner's instance takes it, the inbound share MUST be accepted again, the owner's share MUST be live again, the copy MUST pull the value the share last received, and the owner's next save MUST reach it. When the owner revoked the share, suspended it, removed it, or shared the secret with the recipient again in the meantime, the copy MUST stay read-only with its last value, the restore MUST say that the share has ended, and the system MUST NOT give the recipient any access the owner did not grant.

#### Scenario: Bob cannot edit or pass it on
@e2e exclude API-only refusal; covered by ReadOnlyFederatedCopyTest::testUpdateIsForbidden, ::testSharingOnwardIsForbidden, ::testAGroupShareIsForbidden and ::testALinkShareIsForbidden (phpunit).

- **GIVEN** a read-only federated copy in Bob's vault
- **WHEN** Bob calls `PUT /api/v1/secrets/{id}` with a new name, value, login or fields, or tries to share it
- **THEN** the system MUST refuse the request with a forbidden response

#### Scenario: Bob files his copy in a folder

- **GIVEN** a read-only federated copy in Bob's vault and a folder of Bob's
- **WHEN** Bob moves the copy to that folder
- **THEN** the system MUST store the new folder and leave the value, name and sharing as the owner sent them
- **AND** the system MUST NOT keep a version of the copy

#### Scenario: Bob deletes his copy
@e2e exclude Server-to-server exchange with no UI surface; covered by FederatedCopyDeclineTest::testTrashingAnAcceptedCopyDeclinesTheShareAndTellsTheOwner (phpunit).

- **GIVEN** a federated share accepted by Bob
- **WHEN** Bob moves his copy to the trash
- **THEN** Bob's server MUST mark the share declined and send `SHARE_DECLINED` to Alice's instance
- **AND** Alice's share MUST show as declined, and her later changes MUST NOT be sent to Bob

#### Scenario: Bob deletes his copy while Alice's revocation is waiting
@e2e exclude Server-to-server exchange with no UI surface; covered by FederatedCopyDeclineTest::testTrashingAnAcceptedCopyDeclinesTheShareAndTellsTheOwner and ::testADeclineFinishesARevocationOnItsWay (phpunit).

- **GIVEN** a share Alice revoked, whose unshare hasn't reached Bob's server yet
- **WHEN** Bob moves his copy to the trash
- **THEN** Alice's share MUST be removed, and no unshare MUST be sent to Bob any more

#### Scenario: Bob declines a pending share
@e2e exclude Server-to-server exchange with no UI surface; covered by FederatedCopyDeclineTest::testDecliningAPendingShareTellsTheOwner and ::testThePendingDeclineEndsTheOwnersShare (phpunit).

- **GIVEN** a pending federated share from Alice under Bob's "Incoming from other organisations"
- **WHEN** Bob declines it
- **THEN** Bob's server MUST send `SHARE_DECLINED` to Alice's instance
- **AND** Alice's share MUST show as declined at once and MUST NOT be retried

#### Scenario: Bob restores his copy
@e2e exclude Server-to-server exchange with no UI surface; covered by FederatedCopyRestoreTest::testRestoringADeclinedCopyTakesTheShareBackAndPullsTheCurrentValue (phpunit).

- **GIVEN** a copy Bob moved to the trash, whose share is declined on both sides
- **WHEN** Bob restores the copy from the trash
- **THEN** Bob's server MUST send `SHARE_ACCEPTED` to Alice's instance and mark the share accepted again
- **AND** Alice's share MUST leave "declined" and her later changes MUST reach Bob
- **AND** Bob's copy MUST show the value the share last received, and Alice's next save MUST reach it

#### Scenario: The owner revoked the share meanwhile
@e2e exclude Server-to-server exchange with no UI surface; covered by FederatedCopyRestoreTest::testAShareTheOwnerRevokedMeanwhileStaysEnded (phpunit).

- **GIVEN** a copy Bob moved to the trash, and Alice revoked the share afterwards
- **WHEN** Bob restores the copy from the trash
- **THEN** the copy MUST come back read-only with the value it had
- **AND** the restore MUST tell Bob that the share has ended
- **AND** Alice's share MUST stay revoked

### Requirement: Users opt in to receiving

Each user MUST have a personal setting "Receive secrets from other organisations", default off, and the certificate lookup MUST treat a user who has not opted in as unknown.

#### Scenario: Opted-out user cannot be found

- **GIVEN** `carol@cloud.partner.example` who has not opted in
- **WHEN** a partner looks up her certificate
- **THEN** the answer MUST be the unknown-user answer

### Requirement: Partner copies change only with the owner's share-save

A partner share's ciphertext MUST change in the same transaction as the owner's row, through a share-save of the secret's owner. The owner's share-save is one made by the user who owns the source, whether they save the source or their own copy of it; a write-grade copy editor who does not own the source MUST NOT write partner shares. Writing a partner share MUST store `SHARE_UPDATED` as its pending notification inside that transaction, and the sending server MUST deliver it only after the commit; a delivery that fails MUST stay queued for the retry job. A partner share revoked meanwhile MUST NOT be written, and its pending `SHARE_UNSHARED` MUST NOT be replaced. A partner share whose certificate fails verification in the browser MUST be suspended in the same transaction when the browser lists it under `suspend`.

#### Scenario: A failed save tells the partner nothing
@e2e exclude Transaction rollback with no UI surface; covered by ShareSaveServiceTest::testAPolicyRefusalOfTheRowRollsBackTheCopiesAndTellsNoPartner and FederatedShareOwnerChangesTest::testAShareSaveWriteQueuesTheNotificationForAfterTheCommit (phpunit).

- **GIVEN** a secret shared with Bob on a partner instance
- **WHEN** Alice's share-save is rolled back
- **THEN** Bob's share MUST keep its old ciphertext and Bob's server MUST NOT be notified

#### Scenario: A delivery that fails is retried
@e2e exclude covered by tests/Unit/Service/ShareSaveServiceTest.php::testAFailedNotificationLeavesTheShareQueued (the save commits, the share stays queued) and tests/Unit/Service/FederatedNotificationDeliveryGapsTest.php::testTheRetrySweepSendsAPendingUpdate (the retry job sends SHARE_UPDATED) (phpunit).

- **GIVEN** Alice's share-save committed a new value for Bob's partner share
- **WHEN** the notification to Bob's server fails
- **THEN** the share MUST stay pending, and the retry job MUST send `SHARE_UPDATED` later

#### Scenario: A copy editor's save leaves partner shares to the owner
@e2e exclude Server-side scope rule; covered by ShareSaveScopeCompletenessTest::testACopyEditorNamesTheSourceButNoPartnerShares (phpunit).

- **GIVEN** Carol holds a write grade on Alice's secret, which is also shared with Bob on a partner instance
- **WHEN** Carol saves a new password
- **THEN** Bob's share MUST keep its old ciphertext
- **AND** Carol MUST be told that partners receive the change with Alice's next save

#### Scenario: The owner's save through their own copy reaches partners
@e2e exclude A partner organisation needs a second instance; covered by ShareSaveServiceTest::testTheOwnerSavingThroughTheirCopyWritesThePartnerShares (409 incomplete names Bob's share, then the partner write lands between lock and commit with the source and copies, ownerOnly false) (phpunit), with the browser's lookup and verification in tests/store/federatedShare.sync.spec.js 'encrypts the whole new value for a verified recipient and sends only ciphertext' (vitest).

- **GIVEN** Dave owns a secret whose source is still encrypted for its previous owner, holds a copy of it, and the secret is shared with Bob on a partner instance
- **WHEN** Dave saves a new password through his copy
- **THEN** the share-save MUST require Bob's share, and Dave's browser MUST look up and verify Bob's certificate and send Bob's new ciphertext
- **AND** Bob's share MUST change in the same transaction as the source and every copy
- **AND** Dave MUST NOT be told that partners receive the change with the owner's next save

### Requirement: An unreachable partner stops the save unless the user saves without them

When the partner certificate lookup for an active partner share answers that the partner can't be reached, that sharing to that partner is turned off (`outbound_disabled`), or a certificate whose chain does not end at the pinned partner root (`untrusted_root`), the owner's browser, in the web app and in the browser extension, MUST save nothing and MUST tell the owner which partners it couldn't save for and why, offering to save without them. Saving without them MUST suspend those partner shares in the same share-save; a suspended share stays suspended until the owner resumes it, revokes it or shares again, and the browser MUST say before the owner confirms that the share stops. When a partner certificate is not valid at the browser's current time (`not_valid_now`), the browser MUST save nothing, MUST ask the owner to check the device's date and time, and MUST NOT offer to save without that partner. An accept from the recipient's server MUST NOT change a suspended share. A decline from the recipient's server MUST end a suspended share as declined and drop its ciphertext, so that neither a later accept nor a resume can make it live again (decision of 25 Nov 2026). A local server error or a lost connection MUST abort the save with an ordinary error and MUST NOT offer to suspend anything. `unknown_recipient`, `not_a_partner` and `bad_chain` count as the share being gone, and `outbound_disabled` as sharing to that partner being turned off, only with the status this server sends them with (404, 403, 502 and 403); with any other status they are a local server error. The lookup, the batch lookup and creating a new partner share MUST answer `outbound_disabled` with 403 when the recipient's host is a partner whose outbound sharing is off. For a host that is no partner, the lookups MUST answer `not_a_partner` with 403 and creating a share MUST answer it with 400. When the lookup is rate-limited, the browser MUST wait as long as the server asks, keep what it already encrypted and continue, and MUST abort with its own error after five minutes of waiting in total. Certificates verified during a failed save MAY be reused for up to five minutes by the save that follows it, and MUST be forgotten when the vault locks.

#### Scenario: Bob's server is down
@e2e exclude covered by tests/store/shareSave.spec.js::stops for a partner whose server is down, and suspends that share only when the user saves without it (nothing saved, the text names the partner and what saving without them does, the save without them suspends the share; vitest).

- **GIVEN** a secret shared with Bob on a partner instance that doesn't answer
- **WHEN** Alice saves a new password
- **THEN** nothing MUST be saved, and Alice MUST be told Bob's instance can't be reached
- **AND** Alice MUST be told that saving without Bob suspends his share until she revokes it or shares again
- **AND** when Alice chooses to save without Bob, the save MUST go through with Bob's share suspended

#### Scenario: Bob's partner renewed its root
@e2e exclude Covered in part by tests/store/federatedShare.sync.spec.js::saves nothing and encrypts nothing while a partner root is not the pinned one (the web app saves nothing, keeps Bob's share and names the partner whose root is not the pinned one) and tests/store/federatedShare.sync.spec.js::encrypts the whole new value for a verified recipient and sends only ciphertext (a save with a verified root goes through) (vitest). The browser extension path and the administrator re-pin itself have no test of their own.

- **GIVEN** a secret shared with Bob on `cloud.partner.example`, whose administrator renewed its Keepiq root after it was pinned here
- **WHEN** Alice saves a new password, in the web app or in the browser extension
- **THEN** nothing MUST be saved, Bob's share MUST stay active, and Alice MUST be told that the partner's certificate no longer matches the one pinned here, that this can mean the partner renewed it, and that an administrator has to check it with the partner
- **AND** when an administrator has re-pinned the partner, Alice's next save MUST go through with Bob's share updated

#### Scenario: Sharing to Bob's partner is turned off
@e2e exclude Partly covered by tests/Unit/Controller/FederationControllerLookupTest.php::testOutboundDisabledIsForbidden (the lookup answers outbound_disabled with 403) and tests/Unit/Controller/FederatedShareControllerTest.php::testCreateAnswers403WhenOutboundSharingIsOff; that nothing is saved, Bob's share stays active and the next save goes through when sharing is turned on again is not asserted (phpunit)

- **GIVEN** a secret shared with Bob on `cloud.partner.example`
- **WHEN** an administrator turns outbound sharing off for that partner and Alice then saves a new password
- **THEN** the lookup MUST answer `outbound_disabled` with 403, nothing MUST be saved, Bob's share MUST stay active, and Alice MUST be told that sharing to that organisation is turned off
- **AND** when the administrator turns outbound sharing on again, Alice's next save MUST go through with Bob's share updated

#### Scenario: A new share to a partner with outbound off

- **GIVEN** a partner `cloud.partner.example` whose outbound sharing is off, while another partner is outbound
- **WHEN** Alice shares a secret with Bob on `cloud.partner.example`
- **THEN** the server MUST answer `outbound_disabled` with 403, no share MUST be created, and the share form MUST say that sharing to that organisation is turned off
- @e2e exclude covered by tests/Unit/Controller/FederatedShareControllerTest.php::testCreateAnswers403WhenOutboundSharingIsOff (phpunit; the service throws before any share row is written) and tests/components/FederatedShareForm.spec.js::says when sharing with the organisation is turned off (vitest)

#### Scenario: Alice's clock is wrong
@e2e exclude Covered by tests/store/shareSave.spec.js::refuses the save and keeps the partner share when this device clock is past the certificate validity (nothing is saved, no partner is offered to leave out, and the text asks Alice to check her device's date and time) (vitest).

- **GIVEN** a secret shared with Bob on a partner instance, and Alice's device clock set a year ahead
- **WHEN** Alice saves a new password in the web app
- **THEN** nothing MUST be saved, Bob's share MUST stay active, and Alice MUST be asked to check her device's date and time
- **AND** Alice MUST NOT be offered to save without Bob

#### Scenario: Bob's server cannot end a suspension
@e2e exclude Server-to-server OCM with no UI surface; covered by FederatedCopyRestoreTest::testAnAcceptForASuspendedShareKeepsItSuspended (the accept is refused and the share stays suspended) and FederatedShareAcceptTest::testEveryRefusedPullGetsTheUnknownAnswer with its 'suspended share' case (the pull is refused) (phpunit).

- **GIVEN** Alice's share with Bob is suspended
- **WHEN** Bob's server sends `SHARE_ACCEPTED` for it
- **THEN** Alice's share MUST stay suspended, and Bob's server MUST NOT be able to pull it

#### Scenario: A decline while suspended ends the share

- **GIVEN** Alice's share with Bob is suspended
- **WHEN** Bob's server sends `SHARE_DECLINED` for it, and later `SHARE_ACCEPTED`
- **THEN** Alice's share MUST be declined and MUST hold no ciphertext any more
- **AND** the accept MUST be answered "share not found", and Bob's server MUST NOT be able to pull the share
- **AND** Alice MUST NOT be able to resume it; she shares again if Bob still needs it
- **AND** Alice's audit trail MUST record Bob's decline, marked as made while the share was suspended

#### Scenario: A local error never suspends a partner

- **GIVEN** a secret shared with Bob on a partner instance
- **WHEN** Alice's own server answers the certificate lookup with an error
- **THEN** the save MUST fail with an ordinary error and Bob's share MUST stay active

#### Scenario: A gone reason with another status is a local error

- **GIVEN** a secret shared with Bob on a partner instance
- **WHEN** a proxy in front of Alice's server answers the certificate lookup with a 500 whose message is `not_a_partner` or `outbound_disabled`
- **THEN** the save MUST fail with an ordinary error and Bob's share MUST stay active

#### Scenario: Many partner shares wait out the lookup limit
@e2e exclude covered by tests/store/shareSave.spec.js::waits out the lookup limit for 250 partner shares and saves them in one share-save (batches of 100, a wait on the limit, one final share-save carrying all 250) and tests/dialogs/SecretEditDialog.shareSave.spec.js::says so while the save waits on the partner lookup limit (vitest).

- **GIVEN** a secret shared with 250 partner shares, looked up in batches of 100
- **WHEN** Alice saves a new password and the lookup is rate-limited before the third batch
- **THEN** the dialog MUST say it is waiting, and the save MUST go through in one share-save once the limit allows the remaining batch

### Requirement: The owner resumes a suspended partner share

The owner MUST be able to resume their own suspended partner share from the sharing sidebar (keepiq#1262). A resume MUST carry the current value, encrypted in the owner's browser for the recipient certificate it looked up and verified again, and the version of the secret it was encrypted from. The server MUST take it only while the share is still suspended and only for the secret's current version, checked under the secret's row lock; it MUST make the share live and store the value in one transaction, record `federated_share.resumed`, and tell the recipient's server after the commit. A resume from an older version MUST be refused as `stale_source` with the current version, and the web app MUST read and encrypt the secret again, at most three times. A share that isn't the caller's, or isn't suspended, MUST be answered "share not found". A Resume action MUST be offered only on a suspended share.

#### Scenario: Alice resumes Bob's share once his server is back

- **GIVEN** Alice saved without Bob while his server was down, so his share is suspended with the old value
- **WHEN** Alice chooses Resume on Bob's share
- **THEN** her browser MUST verify Bob's certificate again and encrypt the current value for it
- **AND** Bob's share MUST be active with that value, and Bob's server MUST be told to pull it

#### Scenario: A save that lands during the resume wins
@e2e exclude Covered by tests/Unit/Service/FederatedShareResumeTest.php::testAValueFromAnOlderVersionIsRefused (409 stale_source naming the current version, rolled back with nothing changed) (phpunit) and tests/components/FederatedShareForm.resume.spec.js 'reads and encrypts the secret again when it changed meanwhile' (the web app reads the secret again and resumes with the newer version) (vitest).

- **GIVEN** Alice resumes Bob's share
- **WHEN** a share-save of the secret commits after her browser read it
- **THEN** the resume MUST be refused as `stale_source` with nothing changed
- **AND** the web app MUST read the secret again and resume with the newer value

#### Scenario: A certificate that no longer verifies resumes nothing

- **GIVEN** Bob's share is suspended
- **WHEN** Alice chooses Resume and Bob's certificate does not chain to the pinned partner root
- **THEN** nothing MUST be encrypted or sent, and Alice MUST be told why

#### Scenario: Only a suspended share resumes

- **GIVEN** a partner share that is active, declined, failed or revoked
- **THEN** the sharing sidebar MUST offer no Resume for it
- **AND** a resume request for it MUST be answered "share not found" with nothing changed

### Requirement: The owner looks up their partner shares' certificates in one request

The system MUST offer the owner a batch certificate lookup over their own partner shares, `POST /api/v1/federation/recipient-certificates` with `{shareIds}`, at most 100 distinct share ids per request, counted once against the per-user lookup rate limit. It MUST answer, per share, the certificate, chain, partner root fingerprint and value fields the single lookup answers, asking each distinct recipient's partner once through the same signed, allowlisted lookup. A share id that is unknown, belongs to another user or is not active MUST be refused as `unknown_share` with status 404, the same for all three. A lookup the partner refuses MUST be refused for that recipient's shares only, with the single lookup's status and reason, and MUST NOT fail the other shares. The web app MUST look up the partner shares a share-save has to fill through this lookup, in batches of at most 100, MUST verify every answer in the browser against the pinned partner root exactly as a single answer, and MUST treat each refused share as the single lookup's refusal would have been treated. A share whose certificate a failed save verified MUST NOT be looked up again within the reuse window.

#### Scenario: Seventy partner shares take one lookup
@e2e exclude A partner organisation needs a second instance; covered by tests/store/federatedShare.sync.spec.js 'looks 70 partner shares up in one call and saves them without waiting (#1256)' (one lookup batch, no wait, all 70 in the final share-save) (vitest).

- **GIVEN** a secret shared with 70 partner shares
- **WHEN** Alice saves a new password
- **THEN** the web app MUST look the 70 shares up in one request and MUST NOT wait on the lookup limit
- **AND** the save MUST go through in one share-save

#### Scenario: Another user's partner share is not looked up
@e2e exclude Needs a second user and a partner instance the CI e2e run does not have; covered by tests/Unit/Service/PartnerCertificateBatchServiceTest.php::testOtherSharesAreRefusedAlike, which asserts both refused as unknown_share with 404 and no partner asked (phpunit)

- **GIVEN** Mallory names one of Alice's partner share ids, and a suspended share of her own, in a batch lookup
- **WHEN** the server answers
- **THEN** both MUST be refused as `unknown_share` with status 404, and no partner MUST be asked

#### Scenario: One unreachable partner does not fail the others
@e2e exclude A partner organisation needs a second instance; covered by PartnerCertificateBatchServiceTest::testOneUnreachablePartnerDoesNotFailTheOthers (Carol answered, Bob refused as partner_unreachable with 502) (phpunit) and tests/store/federatedShare.sync.spec.js 'saves nothing while the partner cannot be reached' (Alice is offered to save without Bob) (vitest).

- **GIVEN** a secret shared with Bob, whose instance is down, and with Carol, whose instance answers
- **WHEN** Alice's browser looks up both shares in one request
- **THEN** Carol's certificate MUST be answered and Bob's share MUST be refused as `partner_unreachable` with status 502
- **AND** Alice MUST be offered to save without Bob, as for a single lookup

### Requirement: A partner share the owner does not own stops the save

On every share-save that writes partner shares, an active partner share of the source whose owner is not the source's owner MUST make the server answer 409 with `error: partner_share_owner_mismatch` and change nothing. The server MUST log a warning naming the secret and those shares. The web app and the browser extension MUST show the refusal as an error that says an administrator must repair the partner shares before the change can be saved. The `ReownTransferredPartnerShares` repair step hands such a share to the secret's owner.

#### Scenario: A partner share left with the previous owner
@e2e exclude API-only conflict; covered by ShareSaveServiceTest::testAPartnerShareThePreviousOwnerKeptStopsTheSave (phpunit).

- **GIVEN** Dave owns a secret, and one of its active partner shares is still owned by Alice
- **WHEN** Dave share-saves a new password
- **THEN** the server MUST answer 409 `partner_share_owner_mismatch` and write nothing
- **AND** the server MUST log the secret id and the share id
- **AND** once the repair step handed the share to Dave, the same save MUST write it

### Requirement: A received copy is not shared with a partner

The system MUST refuse to create a partner share whose source is a recipient's copy of another secret, with 400 `not_shareable`, the refusal `register-batch` gives a received copy. This holds for a delegate's copy too. When the caller asks to share their own received copy of a secret they own, as the new owner after a team offboarding or an account deletion does, the system MUST create the partner share on the source that the trusted share row names, not on the copy; it MUST NOT take that source from the request. When the pending quarantine scan cannot judge the share row that would make the secret a copy, the system MUST answer 409 with `error: share_scan_pending` and create nothing. A share row the scan quarantines MUST NOT make its secret a copy.

#### Scenario: Bob may not send his copy to a partner
@e2e exclude Server-side refusal; covered by FederatedShareSendTest::testAReceivedCopyIsNotSharedWithAPartner (phpunit).

- **GIVEN** Bob holds a full copy of Alice's secret
- **WHEN** Bob shares that copy with a user on a partner instance
- **THEN** the system MUST refuse it and create no partner share

#### Scenario: The new owner shares their own copy with a partner
@e2e exclude Server-side routing; covered by FederatedShareSendTest::testTheSourcesOwnerSharesTheirOwnCopy (phpunit).

- **GIVEN** Dave became the owner of Alice's secret through a transfer and works through his copy of it
- **WHEN** Dave shares his copy with a user on a partner instance
- **THEN** the partner share MUST be created on the source, with the source as its source secret
- **AND** the partner share MUST be listed with the partner shares of Dave's copy, next to any made from that copy before such shares were refused, and Dave MUST be able to revoke it there
- **AND** a copy holder who does not own the source MUST see only the partner shares of their own copy
- **AND** when Dave's copy still has an active partner share to that recipient, made before such shares were refused, the system MUST refuse the new one with `already_shared` until Dave revokes it
- **AND** a copy holder who does not own the source MUST still be refused with `not_shareable`, and no partner share created

#### Scenario: The owner's original is still shared
@e2e exclude Server-side routing; covered by FederatedShareSendTest::testTheOwnersOriginalIsStillShared (phpunit).

- **GIVEN** Alice owns a secret that is not a copy of another secret
- **WHEN** Alice shares it with a user on a partner instance
- **THEN** the partner share MUST be created as before

### Requirement: Partner shares made from a copy are reported

A partner share whose source is a copy was made before such shares were refused, and no share-save writes it. A share-save MUST answer, as `federated.notReached`, the number of active partner shares whose source is a copy the save wrote. For the source's owner, on the owner path or through their own copy, that is every copy written, their own included. For a caller who does not own the source it is only their own copy: the partner shares of the other copies MUST NOT be counted for them, because those are other holders' to know, for the same reason the source's partner shares are reported to them only as `ownerOnly`. The source's own partner shares MUST NOT be counted. The answer MUST NOT name those partners or shares. The web app and the browser extension MUST tell the user, when the number is above zero, that this many recipients at partner organisations got the secret from a copy and did not get the change.

#### Scenario: A partner share hanging off Bob's copy
@e2e exclude A partner organisation needs a second instance; covered by ShareSaveServiceTest::testTheOwnersSaveCountsThePartnerSharesOfTheCopiesItWrites (the save commits with notReached and writes no copy's partner share) (phpunit) and tests/store/shareSave.spec.js 'counts %i recipient(s) at partner organisations who got the secret from a copy' (the text Alice is shown) (vitest).

- **GIVEN** Bob shared his copy of Alice's secret with a partner before such shares were refused
- **WHEN** Alice share-saves a new password
- **THEN** the save MUST commit and answer `federated.notReached: 1`
- **AND** the partner share of Bob's copy MUST keep its old ciphertext
- **AND** Alice MUST be told that one recipient at a partner organisation got the secret from a copy and did not get the change

#### Scenario: A copy editor is told only about their own copy
@e2e exclude API-only response count; covered by ShareSaveServiceTest::testACopyEditorsSaveCountsOnlyThePartnerSharesOfTheirOwnRow (phpunit).

- **GIVEN** Bob and Carol each shared their copy of Alice's secret with a partner before such shares were refused
- **AND** Bob may write Alice's secret but does not own it
- **WHEN** Bob share-saves a new password through his copy
- **THEN** the save MUST commit and answer `federated.notReached: 1`, for the partner share of Bob's own copy
- **AND** the partner share of Carol's copy MUST NOT be counted in Bob's answer

#### Scenario: The extension tells the user on every path that saves an item
@e2e exclude The notification bar and the passkey window are extension surfaces a Nextcloud Playwright run cannot open, and a partner organisation needs a second instance; covered by browser-extension/entrypoints/notification/bar.test.ts::says what an update left to partner shares, as the popup words it, and keeps Close (the bar), browser-extension/entrypoints/popup/views/PasskeyWindow.test.tsx::shows what the save to a login left to partner shares instead of closing, until Close (saving a passkey) and ::shows what the counter save left to partner shares instead of closing, through a vault change, until Close (signing in, with a paused partner share) (extension vitest, run with npm test in browser-extension).

- **GIVEN** Bob shared his copy of Alice's login with a partner before such shares were refused
- **WHEN** Alice updates the login's password from the notification bar, saves a passkey to the login, or signs in with a passkey of the login, whose counter save is a share-save
- **THEN** the bar or the passkey window MUST say that one recipient at a partner organisation got the login from a copy and did not get the change, in the words of the popup's item note
- **AND** it MUST stay open until Alice closes it, instead of closing on its own
- **AND** the bar and the passkey window MUST also show the partner shares the save suspended or paused

#### Scenario: A non-owner editor hears of the owner's next save from the extension, except on a sign-in
@e2e exclude The notification bar and the passkey window are extension surfaces a Nextcloud Playwright run cannot open, and a partner organisation needs a second instance; covered by browser-extension/entrypoints/notification/bar.test.ts::says what an update left to partner shares, as the popup words it, and keeps Close (the owner's next save on an update), browser-extension/src/passkey/create.test.ts::keeps the owner's next save on the note of a write-grade editor's save to a login, unlike a sign-in, and browser-extension/src/passkey/sign.test.ts::lets the window close on a counter save whose only note is the owner's next save and ::leaves the owner's next save out of a counter save's note that also names partner recipients left behind (the sign-in) (extension vitest, run with npm test in browser-extension).

- **GIVEN** Carol is the delegate of Alice, and Alice's login is shared with a partner organisation
- **WHEN** Carol updates the login's password from the notification bar, or saves a passkey to the login
- **THEN** the bar or the passkey window MUST say that recipients at partner organisations get the change when the owner next saves it, and stay open until Carol closes it
- **AND** when Carol signs in with an imported passkey of the login, the window MUST NOT say so, since the counter save is no change of hers; it MUST show only a count of recipients who got the login from a copy and the partner shares the save suspended or paused, and close as before when there are none

### Requirement: A renewed root is announced to partners

When an instance renews its Keepiq root, it MUST sign the new root's DER with the previous root's key (RSA with SHA-256) in the same transaction, MUST publish in its discovery document the new root, the previous root, the time of the renewal and that signature, MUST add the same announcement to its certificate lookup answers next to the chain, and MUST send every partner with inbound sharing on a signed OCM notification of its own type, tied to no share, that carries only the fact that this server announced a renewal. The notification MUST be retried when it fails, as share notifications are. The announcement MUST be published until 30 days after the renewal; from then on the discovery document and the lookup answers MUST NOT carry it. An instance whose root was never renewed MUST publish no announcement. When the previous root's key can no longer be read, for example after the instance secret changed, the renewal MUST still go ahead: the new root MUST be stored without a signature, no announcement MUST be published and no notification sent, a warning MUST be logged, and the administrator who renewed MUST be told that every partner has to re-pin the new root by hand after comparing its fingerprint out of band, and MUST be shown that fingerprint. Wherever the admin settings show this instance's own root fingerprint, they MUST show the new root's from then on.

#### Scenario: The partner renews its root

- **GIVEN** `cloud.partner.example` is a partner of `cloud.example`, which pinned its root
- **WHEN** the administrator of `cloud.partner.example` renews its Keepiq root
- **THEN** its discovery document and its certificate lookup answers MUST carry the new root, the previous root and the previous root's signature over the new root
- **AND** `cloud.example` MUST receive a notification that a renewal was announced, carrying no certificate

#### Scenario: A root whose key cannot be read is renewed unannounced
@e2e exclude An admin CA operation with no browser check; covered by CertificateAuthorityServiceTest::testAnUnreadableOldRootKeyRenewsWithoutAnnouncing (phpunit).

- **GIVEN** `cloud.partner.example`, whose current root key can no longer be decrypted
- **WHEN** its administrator renews the Keepiq root
- **THEN** a new root MUST be stored without a signature, and no announcement MUST be published or sent
- **AND** the administrator MUST be told that each partner, such as `cloud.example`, has to re-pin it by hand after comparing the fingerprint out of band
- **AND** the administrator MUST be shown the new root's fingerprint, and the admin settings MUST show it as this instance's own root fingerprint without a page reload

### Requirement: An announced renewal is offered to administrators after its signature checks out

On a renewal notification from a listed partner, whether outbound sharing is on or off, or a certificate lookup answer from it that carries an announcement not already offered, the system MUST read the partner's discovery document the same way as when the partner was added, and MUST offer the renewal only when the previous root is the pinned one, the previous root's signature over the new root verifies, the new root is the root the document publishes, the new root is a CA certificate valid now, it differs from the pin, and the renewal time is not in the future and less than 30 days ago. Each root MUST be read from exactly one certificate block, and every check MUST use that one certificate. Otherwise it MUST offer nothing and notify no one, and MUST withdraw an offered renewal for that partner, unless the discovery document could not be read. The system MUST NOT take any certificate or fingerprint from the notification or the lookup answer itself, and MUST NOT change a pin without an administrator's acceptance. An offered renewal MUST be shown on the partner in the federation admin settings with the new fingerprint, the note that the previous root signed it, the date until which it can be accepted, and the note that accepting replaces the root this server trusts for that partner. Whoever may add or re-pin a partner may accept it: the members of the Nextcloud `admin` group and every user delegated Keepiq's general admin settings. Each of them MUST get a Nextcloud notification to accept the renewed certificate, once, also when they are in more than one of those groups, and the same for each reminder. The offer's notifications MUST be removed for everyone when the offer is accepted, withdrawn, replaced by a newer one or expires, when the partner is re-pinned by hand and when the partner is removed. A notification from a host that is not a listed partner MUST be ignored and logged. Accepting MUST require Nextcloud password confirmation, MUST read the discovery document again and repeat the checks before storing, and MUST store the pin through the administrator re-pin, writing its audit entry. A newer valid announcement MUST replace an offered one, also when it is found while accepting, and any re-pin MUST clear it. A partner that publishes no announcement MUST keep only the manual re-pin.

#### Scenario: An administrator accepts a verified renewal

- **GIVEN** `cloud.partner.example` renewed its root and announced it, and the previous root it publishes is the one pinned at `cloud.example`
- **WHEN** `cloud.example` receives the notification
- **THEN** its administrators MUST be notified to accept the renewed certificate
- **AND** when an administrator accepts it with their password, the partner MUST be stored with the new fingerprint and the audit log MUST record the re-pin

#### Scenario: A delegated administrator is told

- **GIVEN** Dana, who is not in the `admin` group, is in a group delegated Keepiq's general admin settings, and Erik is in both
- **WHEN** a renewal from `cloud.partner.example` is offered
- **THEN** Dana and Erik MUST each get one notification to accept it, and the same for each reminder

#### Scenario: The notifications go when the offer goes

- **GIVEN** a renewal offered for `cloud.partner.example`, about which the administrators were notified
- **WHEN** an administrator accepts it, the partner's discovery document stops checking out, a newer announcement replaces it, the 30 days end, or the partner is re-pinned by hand or removed
- **THEN** the notifications about that offer MUST be removed for every administrator
- **AND** a replacing offer MUST be notified anew

#### Scenario: A renewal signed by another root
@e2e exclude Server-to-server notice with no UI surface; covered by PartnerRootRenewalTest::testTheNoticeMustBeSignedByTheListedPartnerItNames and ::testANoticeNoListedPartnerSignedIsIgnoredAndLogged (phpunit).

- **GIVEN** a notification from `cloud.partner.example` whose discovery document publishes a renewal signed by a root that is not the pinned one
- **WHEN** `cloud.example` receives it
- **THEN** no renewal MUST be offered, no administrator MUST be notified, and the pin MUST stay as it was

#### Scenario: The announcement changes before it is accepted
@e2e exclude Admin API refusal; covered by PartnerRootRenewalTest::testAcceptingAnAnnouncementThatNoLongerPassesIsRefusedAndWithdrawsTheOffer and ::testAcceptingWhenAnotherRenewalIsAnnouncedOffersThatOneAndRefuses (phpunit).

- **GIVEN** a renewal offered for `cloud.partner.example` with fingerprint A
- **WHEN** the partner's discovery document publishes another announcement, or none, before an administrator accepts A
- **THEN** accepting A MUST be refused and the pin MUST stay as it was

#### Scenario: A partner without announcements renews
@e2e exclude covered by tests/Unit/Federation/PartnerRootRenewalTest.php::testALookupAnnouncingThePinnedRootOrNothingStartsNoCheck (no announcement: no check, nothing offered) and tests/Unit/Controller/FederationPartnerControllerTest.php::testRepinAnswersThePartnerAndWhetherItChanged (the administrator re-pins by hand) (phpunit).

- **GIVEN** a partner on a Keepiq version that publishes no announcement
- **WHEN** it renews its root
- **THEN** no renewal MUST be offered here, and an administrator MUST re-pin it by hand after comparing the fingerprint out of band

### Requirement: An offered renewal expires after 30 days, with reminders

An offered renewal MUST stay acceptable until 30 days after the renewal time the partner publishes. While no administrator has accepted it, administrators MUST be reminded 7, 5, 3 and 1 day before the 30 days end, each reminder once. When the 30 days end, the offered renewal MUST be withdrawn, and the partner MUST offer only the manual re-pin with its out-of-band comparison.

#### Scenario: No one accepts in time
@e2e exclude Background reminders with no screen of their own; covered by PartnerRootRenewalTest::testRemindersGoOutSevenFiveThreeAndOneDayBeforeTheEndOnceEach (phpunit).

- **GIVEN** a renewal offered for `cloud.partner.example` that no administrator accepts
- **WHEN** 30 days pass after the renewal
- **THEN** administrators MUST have been reminded 7, 5, 3 and 1 day before the end, once each
- **AND** after the end, Accept MUST no longer be offered, and the manual re-pin MUST remain
