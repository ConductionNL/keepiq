# Design: keepiq share recipient

## D1. The passphrase is always required (Ruben, 14 Dec 2026)
A link share keeps its end-to-end decrypt in the recipient's browser: Argon2id over the passphrase, AES-256 over the snapshot. The server never releases a link share's plaintext. The share dialog only chooses how the passphrase reaches the recipient (told by phone, sent by SMS from the staff member's own device, or by another channel). It is never put in the share mail.

## D2. Metadata is public, the value is not
The page has to say who sent what before the recipient types anything (board CnKqLinkOpen). The public endpoint returns sender name, label, item type, recipient name, environment, expiry and note. These are fields the creator filled in for the recipient to read. A token that is unknown, expired, used or revoked still answers the same generic 404, so the metadata never confirms that a token exists unless it is live.

## D3. Attempts left without a new oracle
A wrong passphrase already counts toward the five-attempt burn. The confirm/serve answer for a live token adds `attemptsLeft`. A burnt token answers the generic 404, like any other dead token.

## D4. Mail
`IMailer` with an `IEMailTemplate`: From the instance's verified sender with display name "Conduction", Reply-To the staff member. Footer values (KvK number, postal address, support phone) are app config keys, empty by default; an empty value leaves its line out. The mail is sent only when the creator names a recipient address.

## D5. One reveal component
The reveal (fields with copy buttons, countdown, "Verberg nu", confirm checkbox) is one Vue component used by `LinkShareAccess.vue` and by the portal handover. Its props are the fields and the timing, and it emits copy, hide and confirm.
