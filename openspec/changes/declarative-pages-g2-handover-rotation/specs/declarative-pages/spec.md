## ADDED Requirements

### Requirement: The rotation request page is manifest configuration
The rotation request page on `/handovers/rotation/:id` SHALL be declared in `src/manifest.json` as a `detail` page over `entitySource: "endpoint"`, without a routed custom Vue view.

#### Scenario: The page is a detail page over the rotation request endpoint
@e2e exclude covered by tests/vitest/handover/handoverRotationPage.spec.js::is a detail page over the rotation request endpoint, not a custom view and ::shows the approval steps as a step progress over the endpoint's steps and ::shows the item's timeline from the record's timeline list (vitest, over the real src/manifest.json); the step list the chip reads is asserted by tests/Unit/Service/Handover/RotationApprovalServiceTest.php::testDetailNamesTheStepItWaitsOn (phpunit)
- GIVEN the page `HandoverRotation` on `/handovers/rotation/:id`
- WHEN it loads
- THEN the manifest declares it as `type: "detail"` over `entitySource: "endpoint"` with a status header, three approval steps, a timeline and a decline-with-reason action, and no `type: "custom"` page mounts `RotationRequestView`

#### Scenario: Every function of the old page is still reachable
@e2e exclude covered by tests/vitest/handover/handoverRotationPage.spec.js::posts the three approval steps to their own verbs, ::declines only with a reason and ::keeps open secret, continue to handover and back reachable (vitest, over the real src/manifest.json); the rights checks are the unchanged HandoverRotationController's
- GIVEN any function the old page offered (skip, vault step, target step, decline with a reason, open secret, continue to handover, back)
- WHEN the new page is live
- THEN it is reachable from the page and calls the same endpoint, whose rights check still decides

#### Scenario: An unknown or hidden request shows the not-found state
@e2e tests/e2e/workflows/page-surfaces.spec.ts
- GIVEN a request id that does not exist or that the reader may not see
- WHEN the page loads
- THEN the shared not-found state renders
