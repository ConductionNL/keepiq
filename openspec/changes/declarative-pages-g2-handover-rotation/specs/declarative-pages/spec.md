## ADDED Requirements

### Requirement: The rotation request page is manifest configuration
The rotation request page on `/handovers/rotation/:id` SHALL be declared in `src/manifest.json` as a `detail` page over `entitySource: "endpoint"`, without a routed custom Vue view.

#### Scenario: The page is a detail page over the rotation request endpoint
- GIVEN the page `HandoverRotation` on `/handovers/rotation/:id`
- WHEN it loads
- THEN the manifest declares it as `type: "detail"` over `entitySource: "endpoint"` with a status header, three approval steps, a timeline and a decline-with-reason action, and no `type: "custom"` page mounts `RotationRequestView`

#### Scenario: Every function of the old page is still reachable
- GIVEN any function the old page offered (skip, vault step, target step, decline with a reason, open secret, continue to handover, back)
- WHEN the new page is live
- THEN it is reachable from the page and calls the same endpoint, whose rights check still decides

#### Scenario: An unknown or hidden request shows the not-found state
- GIVEN a request id that does not exist or that the reader may not see
- WHEN the page loads
- THEN the shared not-found state renders
