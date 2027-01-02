# The application detail page is manifest config

`ApplicationDetail` on `/applications/:id` is a hand-written custom view. It shows the application's metadata, its active encryption suite, the secrets written for it, its leases, the secret requests it has made (administrators only), the write-secret dialog and the delete action. This change makes it a `type: "detail"` manifest page over the endpoint that already serves one application (story 3273).

## What moves to the manifest

- The header, status pill and the back link to the applications list.
- The metadata card: type, registered by, approved by, created and approved dates.
- The delete action, with the shared confirm, and the write-secret action that opens the existing dialog. Both keep the server's rights check.
- The shared not-found state for an id that does not exist or that the reader may not see, replacing the inline "Cannot open application" note.

## What stays a registered widget

The encryption-suite certificate, the secrets list, the leases list and the outstanding-requests list keep their components, mounted by the page as registered widgets. They read their own endpoints and carry the admin-only gate for requests.

## Order of work

1. This change and the library bump to a release carrying nextcloud-vue#3766.
2. The detail page declaration with the metadata card and the two actions.
3. The registered widgets for the four lists, then deleting `ApplicationDetail.vue` and its specs.
