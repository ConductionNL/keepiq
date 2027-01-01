<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
-->

# Client handover release gate

Client credential handover (staff hand a secret to a client organisation through the portal) stays **off** until every item below has evidence and the gate's acceptance is recorded. This page says, per gate item, what counts as evidence and where it is kept. It is the reference for the admin page *People and offboarding → Client handovers*, which lists the same items.

Requirement: REQ-HHD-001 (`openspec/changes/handover-hardening`). Design: D2 of that change.

## How the gate works

- The admin setting `client_handover_enabled` is off on every install.
- An administrator records evidence per gate item on the admin page: a link to where the evidence lives (a pull request, a CI run, a document, a report) and an optional note. The page shows who recorded it and when. Clearing evidence reopens the item.
- The switch refuses to turn on while any item has no evidence, and until the acceptance of the gate is recorded: who accepts it, a statement, and when. The acceptance is Ruben's (decision of 12 Dec 2026).
- Turning handovers off is always possible and stops every reveal at once. Pending items stay sealed until they expire.
- Every change to the gate is an audit event `handover_gate.changed` (the change, the gate item and whether handovers are on; never the evidence text).

The API is `GET`/`PUT /api/admin/handover-gate`, `POST /api/admin/handover-gate/evidence`, `DELETE /api/admin/handover-gate/evidence/ITEM`, `POST /api/admin/handover-gate/acceptance`, `POST /api/admin/handover-gate/enable` and `POST /api/admin/handover-gate/disable` (People and offboarding area; also under `/api/v1/admin/`).

Evidence is a link, not the evidence itself: the gate never stores a secret, a log excerpt with a value, or a report body.

## Gate items

Each heading is the item's id as the admin page and the API name it.

### `threat_model_reviewed`

- **What:** `docs/security/handover-threat-model.md` covers at least the threats of design D1, states that the server serving the portal's JavaScript can defeat any browser crypto, and has been reviewed by someone other than its author (REQ-HHD-002).
- **Evidence:** the link to the merged review (a pull request approved by the reviewer, or a review record naming the reviewer and the date). The author's own approval does not count.

### `csp_evidence`

- **What:** the portal pages that render a reveal, on **both** portals, are served with a content security policy that allows no inline script, no `eval` and no script from another origin; the staff note and every label render as text; no analytics or third-party resource loads (REQ-HHD-003). Built by portaliq (handover-hardening task 3.1).
- **Evidence:** for each portal, the response headers of a reveal page from a test instance (the `Content-Security-Policy` header in full) and a browser check that the page loads no other origin, linked from one place.

### `key_handling_tests`

- **What:** the content key and the plaintext are sensitive parameters, cleared after use, never written to a log, exception, audit entry or response other than the one reveal, and an unwrap failure marks the item `expired` with reason `key_unavailable` (REQ-HHD-004).
- **Evidence:** a green CI run of keepiq's unit suite on the release commit, which includes `tests/Unit/Service/Handover/HandoverSealerTest.php` and `tests/Unit/Controller/PortalHandoverControllerTest.php`, and of `tests/vitest/handover/seal.spec.js`.

### `rate_limits`

- **What:** the limits of design D3 on the portal reveal, list, log, confirm and rotation request endpoints and on staff handover creation; 429 over a limit; the creator alerted after three throttled reveals of the same item (REQ-HHD-005).
- **Evidence:** a green run of `PortalHandoverControllerTest` and the handover service tests on the release commit, plus portaliq's own per-subject portal limit in place on both portals.

### `audit_reconciliation`

- **What:** the nightly `HandoverAuditReconcileJob` compares every item's state changes with its audit entries and alerts the administrators on a gap (REQ-HHD-006).
- **Evidence:** seven consecutive nights green on a test instance that runs handovers, shown by the job's log lines or the absence of its admin alert over those nights, with the instance and the dates.

### `retention_statement`

- **What:** design D4 holds: sealed material deleted at reveal, revoke or expiry; handover and item rows purged after the audit retention window (`HandoverRetentionJob`); names anonymised when a portal account is deleted; and a written backup statement **per platform** that runs handovers (REQ-HHD-007, handover-hardening task 1.3). Pending items stay in backups for the platform's normal retention, as decided on 12 Dec 2026: documented, not prevented.
- **Evidence:** the link to the backup statement for each platform in use (cloud.conduction.nl on Nextcloud AIO, and the Argo platform for the commonground.nu tenants), stating the retention period and that pending items taken into a backup are readable with the backed-up instance secret until that backup ages out.

### `log_scan`

- **What:** a test performs a handover and a reveal through portaliq on a test instance at debug log level and scans the Nextcloud log, the web server access and error logs and portaliq's relay log for the revealed value and the content key (REQ-HHD-008, tasks 2.6 and 3.2).
- **Evidence:** the green run of that test on the release commits of keepiq and portaliq, with the instance named. A finding of the value or the key anywhere fails the item.

### `external_review`

- **What:** the sealing, wrapping, release and assertion verification code reviewed by an external party, not by Conduction staff (REQ-HHD-009, decision of 12 Dec 2026).
- **Evidence:** the review report, and per finding: fixed (with the fixing pull request) or accepted by Ruben with a reason.

### `penetration_test`

- **What:** a penetration test of the reveal path by an external party (REQ-HHD-009).
- **Evidence:** the test report, and per finding: fixed (with the fixing pull request) or accepted by Ruben with a reason.

## Acceptance

When every item has evidence, the acceptance is recorded on the same page: who accepts the gate and a statement. Only then does the switch turn on. An unfixed review or test finding passes only through that acceptance, with its reason written down.
