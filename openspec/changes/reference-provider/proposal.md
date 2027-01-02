# Keepiq links show reference cards from Keepiq's own provider

## Why

A Keepiq link pasted in Talk, Text or Deck shows no card today. Worse, without a provider Nextcloud's fallback fetches the link anonymously for an OpenGraph preview. For a one-time send (`/apps/keepiq/send/<token>`) that fetch could open the send before its recipient does.

## What changes

- Keepiq registers its own `IReferenceProvider`, with no dependency on OpenRegister (ADR-006). It follows the fleet contract in OpenRegister's `app-route-references` change (requirement "Standalone fleet apps follow the same reference contract").
- A secret, folder or application link shows the item's name and type to a viewer who may open it. The card never carries a username, password, URL, note or attachment.
- Everyone else gets the `conduction-no-access` card. The card is the same for a hidden item and a missing one.
- Bearer links (sends, link shares, share requests) are matched and answered with the no-access card. They are never read.
- The cache uses one prefix per item and the viewer's user id as the key.

Story: ConductionNL/keepiq#3278.
