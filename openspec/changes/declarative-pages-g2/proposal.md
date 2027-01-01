# Declarative pages, group 2

## Why

Four keepiq pages are hand-written views registered as `type: "custom"`: the incoming shares, the client handovers, the rotation request and the application detail. The shared page types now cover them (nextcloud-vue#3766 added the endpoint verb actions), so each can be manifest config.

## What changes

This change delivers the pages one by one. `IncomingShares` becomes an index over the federation endpoint and `ApplicationDetail` a detail over the application endpoint, with its sections as registered body components. `Handovers` and `HandoverRotation` follow in later parts of the same story.

## Impact

`@conduction/nextcloud-vue` moves to 2.313.0-dev.45. The custom views, their stores and specs are removed.
