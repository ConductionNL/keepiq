## ADDED Requirements

### Requirement: Keepiq links resolve to cards that never expose a secret

Keepiq SHALL register a reference provider that matches every Keepiq route naming one item (`/secrets/:id`, `/archive/:id`, `/folders/:folderId/:id`, `/folders/:folderId`, `/applications/:id`) and every bearer route (`/send/:token`, `/share/link/:token`, `/share/request/:token`), with or without `/index.php`, on this instance only.

For a viewer who may open the item, the card's title SHALL be the item's name and its description the item's type. No username, password, URL, note, TOTP, passkey or attachment SHALL appear in the reference.

For any other viewer, and for a missing item, the reference SHALL be the `conduction-no-access` card: title "No access", rich object `{"app": "keepiq"}`, identical for hidden and missing items.

A bearer link SHALL get the same card without any read of the send, share or request it names.

Resolving a link SHALL NOT write an audit read event or mark a secret used. The cache prefix SHALL be one per item and the cache key SHALL be the viewer's user id.

#### Scenario: A secret link shows a card to its reader
@e2e exclude a Talk card has no Keepiq screen; asserted by PHPUnit and Newman
- **GIVEN** a secret "Supplier portal" the user may open
- **WHEN** the user pastes its link (`/apps/keepiq/secrets/<id>`) in Talk
- **THEN** the card shows "Supplier portal" and its type, with no username, password, URL, note or attachment

#### Scenario: A secret link to anyone else
@e2e exclude a Talk card has no Keepiq screen; asserted by PHPUnit and Newman
- **GIVEN** the same link
- **WHEN** a user without access resolves it
- **THEN** the reference is the `conduction-no-access` card, the same as for an id that does not exist

#### Scenario: Bearer links are never opened by a preview
@e2e exclude a Talk card has no Keepiq screen; asserted by PHPUnit and Newman
- **GIVEN** a one-time send link `/apps/keepiq/send/<token>` or a link share `/apps/keepiq/share/link/<token>`
- **WHEN** Nextcloud resolves it for a preview
- **THEN** Keepiq matches it and returns the `conduction-no-access` card without reading or consuming the send

#### Scenario: A folder and an application
@e2e exclude a Talk card has no Keepiq screen; asserted by PHPUnit and Newman
- **GIVEN** a folder and a registered application the user may open
- **WHEN** their links are resolved
- **THEN** each shows its name and type
