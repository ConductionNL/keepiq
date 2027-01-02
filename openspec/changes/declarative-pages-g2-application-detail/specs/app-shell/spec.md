# app-shell Specification (delta)

## ADDED Requirements

### Requirement: The application detail page is manifest config

The page `ApplicationDetail` on `/applications/:id` SHALL be a manifest entry of type `detail` over the application endpoint, with a metadata card, the encryption-suite card, the secrets, leases and outstanding-requests lists, a write-secret action that opens the write-secret dialog, and a delete action. `ApplicationDetail` SHALL no longer be a routed `type: "custom"` page.

#### Scenario: The page loads

- GIVEN an application the reader may see
- WHEN the reader opens `/applications/:id`
- THEN the page shows the metadata card, the encryption-suite card and the secrets list, and offers the write-secret and delete actions

#### Scenario: Every function is still reachable

- GIVEN any function the old page offered: the certificate, the secrets, the leases, the outstanding requests, writing a secret, deleting the application
- WHEN the new page is live
- THEN each is reachable from the page, and the outstanding requests still show only for a holder of the Applications area

#### Scenario: An application that is missing or not visible

- GIVEN an id that does not exist or that the reader may not see
- WHEN the page loads
- THEN the shared not-found state renders
