## ADDED Requirements

### Requirement: The incoming shares and application pages are manifest config over the shared page types

`IncomingShares` and `ApplicationDetail` SHALL be declared in `src/manifest.json` as an index page and a detail page over the app's own endpoints, not as `type: "custom"` pages.

#### Scenario: The incoming shares list offers the actions each row allows

- GIVEN the page `IncomingShares` on `/incoming`
- WHEN it loads
- THEN the manifest declares it as `type: "index"` over `entitySource: "endpoint"` at `/apps/keepiq/api/v1/federation/incoming`
- AND Accept and Decline post to the share endpoints and Open in vault navigates to the local secret, each shown where the server lists it in the row's `actions`

#### Scenario: An application opens with its sections

- GIVEN the page `ApplicationDetail` on `/applications/:id`
- WHEN it loads
- THEN the manifest declares it as `type: "detail"` over `/apps/keepiq/api/v1/applications/{id}`
- AND the encryption suite, the attributed secrets with the write-secret dialog, the leases and the administrators' outstanding requests are body sections from registered components

#### Scenario: An application is deleted from the page

- GIVEN the page `ApplicationDetail`
- WHEN the reader chooses Delete application and confirms
- THEN the page sends DELETE to `/apps/keepiq/api/v1/applications/{id}`, which the server allows for its administrator only

#### Scenario: A record that does not exist or may not be seen

- GIVEN an application id that does not exist or that the reader may not see
- WHEN the detail page loads
- THEN the endpoint answers 403 or 404 and the shared not-found state renders
