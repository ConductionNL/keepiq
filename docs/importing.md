# Importing secrets into Keepiq

Keepiq can import an existing vault from other password managers. The whole
import runs **in your browser**: the file you pick is parsed locally, every
sensitive value is encrypted with your vault's key before anything is sent, and
the plaintext never reaches the server. You must **unlock your vault** before
importing — the encryption needs your key in the browser session.

Open the import wizard from the **Import** button in the vault toolbar.

## Supported formats

| Source | What to export | Notes |
| --- | --- | --- |
| **Generic CSV** | Any CSV with a header row | Columns are auto-detected (`name/title`, `url/uri`, `username/login`, `password/pass`, `notes`, `folder/group`, `totp/otp`) and you can remap any column before importing. A `totp` column (Authenticator key) goes on the login's one-time code; a value that is not an `otpauth://totp/` link or base32 secret stays an additional field. Keepiq's own CSV export writes this column; it has no column for passkeys, so they are not in a CSV. |
| **Bitwarden** | *Tools → Export vault* → `.json` or `.csv` | Login items are imported with their username, password, URL and notes; the one-time code (TOTP seed) and passkeys stay on the login, not as separate items. Folders and collections become Keepiq folders. From a JSON export, cards and identities import as Card and Identity items, without their folder; a card without a number, or an identity with no name, email, phone or SSN, appears in the rejected list. Secure notes and other item types in a JSON export appear in the rejected list; in a CSV export, rows of type `note` import as notes. |
| **KeePass 2.x** | *File → Export → KeePass XML (2.x)* | Group nesting becomes the folder hierarchy; a one-time code (`otp` or `TimeOtp-Secret-Base32`) goes on the entry's login; other custom string fields become additional fields; the entry `History` is ignored. |
| **Nextcloud Passwords** | *Settings → Backup → Export* (format "Predefined JSON") | Recommended path: it preserves folders, custom fields, and notes. CSV from the Passwords app also works via the generic CSV path. |
| **Passwork** | A vault's or folder's *Export data* (or *Settings → Export*) → format **JSON** | The vault name becomes the top folder and the Passwork folder tree sits beneath it, each name kept as one folder (a `/` in a name, which a Keepiq folder name may not hold, becomes `-`), empty vaults and folders included. Name, login, password, URL and note import as usual; a custom field of type TOTP goes on the login's one-time code; a custom field of type password becomes an additional field that is masked until you reveal it; tags become Keepiq tags; all other custom fields become additional fields, and a field Keepiq does not recognise is kept as an additional field rather than dropped. Passwork leaves attachments out of every export: a password that had one gets the note "attachment not included in the Passwork export", so you know to move the file by hand. A Passwork CSV export works through the generic CSV path but loses the folder structure. |
| **FIDO Credential Exchange (CXF)** | A `.cxf` or `.json` export from a manager that supports CXF 1.0 | Each CXF item becomes one secret. A TOTP or passkey in an item goes on that item's login (or on its note or key when it has no login; an item with only a TOTP or passkeys becomes a login with an empty password). A TOTP with an algorithm or digit count Keepiq cannot generate, a second different TOTP and an incomplete passkey appear in the rejected list. Keepiq's own CXF export writes a login's one-time code and passkeys in that login's item. |
| **Keepiq backup** | A `.doriath-backup` file | Restore an encrypted Keepiq backup with its passphrase, including each login's one-time code and passkeys. |

### KDBX is not supported

Keepiq does **not** read `.kdbx` files. KDBX is an encrypted binary container,
not an interchange format — supporting it would mean asking you to type your
KeePass master password into Keepiq, which is exactly the phishing pattern we
refuse to teach. Instead, in KeePass choose **File → Export → KeePass XML (2.x)**
and import the resulting XML. The wizard detects a `.kdbx` file and shows this
guidance.

## The wizard

1. **Pick** — choose the source format and the file. KDBX files are rejected
   here with guidance.
2. **Mapping preview** — see the first rows and which source field maps to which
   Keepiq field. Sensitive cells are masked; reveal them per cell. For generic
   CSV you can remap each column.
3. **Folders** — source folders are created beneath your vault, preserving their
   hierarchy. Existing folders with the same name are reused. You can also import
   everything under one new folder.

   For a Passwork export with **Import each Passwork vault as a team folder**
   on, this step shows a table with one row per vault: its name, its number of
   passwords, where it will land and its members. Keepiq proposes a destination
   for each vault:

   - **Existing**, for example "Existing: Algemeen", when you can write to a team folder with the vault's
     name. Its current members are shown and cannot be changed here. The
     vault's passwords are moved into that team folder after the import.
   - **New**, for example "New: Backoffice", when no team folder has that name. You can change the name
     and pick the members (users and groups). The export holds no member
     information, so members are always picked by hand.

   Open a row's destination to pick another existing team folder, to make a new
   one with a name of your own, or to choose **Do not share**: the vault then
   stays a folder in your own vault. Rows that point at the same place are
   named above the table.
4. **Duplicates** — rows that match an existing secret (same name + URL) are
   listed. The default is **skip**; you can choose **import as copy** (the copy
   gets an "(imported)" suffix) per row or in bulk. Keepiq never overwrites an
   existing secret.
5. **Commit** — accepted rows are encrypted and uploaded in batches with a
   progress bar.
6. **Summary** — how many were imported, skipped as duplicates, rejected (with
   reasons), and how many folders were created. For a Passwork import with team
   folders, it says per vault where it went, and which vaults could not be
   shared or moved; their passwords stay in your own vault. You can download the rejected
   rows as a CSV (generated locally, never uploaded) to fix and re-import.

## Restoring a Keepiq backup

A restored secret keeps its type. Each row is matched in this order:

1. the system type with the backup's type name;
2. a custom type of your own with that name;
3. a new custom type with the backup's name and label, created once for all
   rows that need it;
4. the default type, with a warning naming the row.

A backup written before type names were exported carries type ids; system types
are recovered from those, because their ids are the same on every instance.
The summary lists the types it created and every row that fell back, and every
restored or rejected row names its position in the backup. A backup made with
fields left out is restored as it is, and the summary says it was partial.

## What is not imported

- **Shares, link shares, and delegations** — set these up again in Keepiq.
- **Tags and attachments** — not part of the Keepiq secret model.
- Only **secrets and folders** migrate in this version.

## Duplicate semantics

A row is a duplicate when an existing secret has the same name (case- and
whitespace-insensitive) **and** the same URL (scheme- and trailing-slash
insensitive). This uses only the plaintext list metadata, so detection never
decrypts your existing vault. Re-importing the same file therefore skips
everything by default — safe to retry.

Because detection does not look inside your existing secrets, a skipped duplicate is skipped even when the imported row brings a one-time code or passkeys that the existing login lacks. The duplicates list marks such rows with the one-time code and passkey icons; choose **import as copy** for them, or add the code to the existing login by hand.
