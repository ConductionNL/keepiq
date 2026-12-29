---
kind: code
---

# Recovery officer picker

## Why

The officers field in the account recovery section is free text: user ids separated by commas. A typo or a user without a vault only shows up as an error after saving. Ruben decided on 29 Dec 2026 that the administrator picks officers from a list of users instead.

## What changes

The "Account recovery" section replaces the text field with a multi-select that searches Nextcloud users by name, using the member overview (`GET /api/v1/admin/members`). Users without an active vault are shown as not available, with the reason. The approvals field follows the number of picks. Stored officers are shown with their display names, and an officer whose account no longer exists is marked. The server does not change.

## Spec

Amends the requirement "Administrators name recovery officers, a threshold and a policy" of `organisation-account-recovery` with four scenarios.
