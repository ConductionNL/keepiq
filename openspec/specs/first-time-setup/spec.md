# first-time-setup Specification

## Purpose

Keepiq's first-time setup wizard (ADR-042): an administrator chooses whether to load an example set or start empty, through `GET /api/setup/status` and `POST /api/setup/action/{actionId}`. Loading goes through OpenRegister's installer, resolved at call time, so Keepiq still runs without OpenRegister.

## Requirements

### Requirement: The first-time wizard offers the example set
The setup wizard SHALL offer the example sets Keepiq ships and "None", and SHALL load nothing on a fresh install unless one is chosen.

#### Scenario: Fresh install
@e2e exclude The setup status read; covered by PHPUnit SetupControllerTest::testStatusOnFreshInstallLeavesTheStepOpen and checked in a running Nextcloud on 19 Dec 2026.
- GIVEN no example-set answer is recorded
- WHEN the administrator opens the setup status
- THEN the example-set step is open and "None" is the first choice

#### Scenario: Declining
@e2e exclude A server action with no page of its own; covered by PHPUnit SetupControllerTest::testSkipRecordsTheAnswerWithoutLoading.
- WHEN the administrator runs `skip-example-set`
- THEN nothing is loaded and the step is recorded as answered

### Requirement: A load is serialised and its failure leaves the step open
The `load-example-set` action SHALL run under one exclusive lock, answer 409 while another load runs, and on failure answer 500 without recording the step as answered.

#### Scenario: Concurrent load
@e2e exclude Two overlapping requests cannot be driven from one page; covered by PHPUnit SetupControllerTest::testConcurrentLoadAnswersConflict and checked live (second load 409) on 19 Dec 2026.
- GIVEN a load is running
- WHEN a second `load-example-set` is posted
- THEN it answers 409 and loads nothing
