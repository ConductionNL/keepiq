<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
-->

# Move from Passwork

Keep working in Passwork while your team moves to Keepiq.
The sync copies Passwork vaults into Keepiq team folders, as often as you like, until the day you switch.
Passwork values are decrypted and encrypted again in the browser of the person who runs the sync.
The Keepiq server never sees a password, a field or an attachment, not even during a run.

## What you need

- Integriq, with the Passwork API reachable from your Nextcloud server.
- A Passwork account that can open every vault you want to move. The sync only sees what this account sees.
- An API token for that account, and its master password.

## 1. Link Passwork in Integriq

1. In Keepiq, open **Administration**, tab **People and offboarding**, section **Passwork sync**.
2. Click **Manage connection in Integriq**.
3. Link a Passwork source to the `passwork` connection: the address of your Passwork server and the API token.

Integriq keeps only the path and the status of each call to Passwork.
It never keeps the body or the headers of a call.

## 2. Pick the sync owners

In the **Passwork sync** section, add the people who may run the sync under **Sync owners**.
Only they see **Sync Passwork** in their vault, and only they may call Passwork through Keepiq.
Pick someone whose Passwork account can open every vault.

## 3. Store the master password as a Keepiq secret

The sync owner saves the Passwork master password as an ordinary secret in their own Keepiq vault.
The sync reads it from there in the browser at the start of each run.

## 4. Map the vaults and run

1. The sync owner opens **Sync Passwork** in the toolbar of the vault list.
2. Under **Secret that holds the Passwork master password**, they pick the secret from step 3 and click **Open Passwork**.
3. For each Passwork vault they pick one of their team folders, or **Do not sync**.
4. **Sync now** copies every mapped vault and shows a report: created, updated, unchanged, moved to the trash, attachments moved, and each failed item with its reason.

Run it again whenever you like. A run only writes what changed in Passwork, and Passwork wins: the old value stays as a version.
A run that breaks off resumes where it stopped.
Each synced secret shows **From Passwork** in the list, with the time of its last sync.

If something goes wrong, the dialog says what:

- **Wrong master password**: nothing was read or written. Check the secret you picked.
- **Not linked yet**: link the source in Integriq first (step 1).
- **Session expired**: renew the API token in Integriq, then run the sync again.

Without API access to Passwork, use **Import** in the vault list with a Passwork JSON export instead.
A JSON export carries no attachments, so move those by hand.

## 5. Stop the sync at cutover

When everyone works in Keepiq, an administrator clicks **Stop sync** in the **Passwork sync** section and confirms.
Stopping cannot be undone.

- The sync owners can no longer run the sync.
- Keepiq refuses every new request to Passwork.
- The synced secrets stay in their team folder, as ordinary Keepiq secrets, and keep their **From Passwork** label.

## 6. Rotate the critical secrets

After cutover the secrets live only in Keepiq.
Rotate the critical ones now, so a copy left behind in Passwork no longer opens anything.
