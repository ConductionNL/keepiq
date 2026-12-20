## ADDED Requirements

### Requirement: The first-time wizard offers the example set
The setup wizard SHALL offer the example sets Keepiq ships and "None", and SHALL load nothing on a fresh install unless one is chosen.

#### Scenario: Fresh install
- GIVEN no example-set answer is recorded
- WHEN the administrator opens the setup status
- THEN the example-set step is open and "None" is the first choice
- @e2e exclude covered by tests/Unit/Controller/SetupControllerTest.php::testStatusOnFreshInstallLeavesTheStepOpen (example-set step not done, 'none' the first dataset) (phpunit, run green locally)

#### Scenario: Declining
- WHEN the administrator runs `skip-example-set`
- THEN nothing is loaded and the step is recorded as answered

### Requirement: A load is serialised and its failure leaves the step open
The `load-example-set` action SHALL run under one exclusive lock, answer 409 while another load runs, and on failure answer 500 without recording the step as answered.

#### Scenario: Concurrent load
- GIVEN a load is running
- WHEN a second `load-example-set` is posted
- THEN it answers 409 and loads nothing
- @e2e exclude covered by tests/Unit/Controller/SetupControllerTest.php::testConcurrentLoadAnswersConflict (the lock is held: 409 and the loader is never called) (phpunit, run green locally)
