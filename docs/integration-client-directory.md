<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
-->

# Client directory: who answers keepiq's client questions

Before keepiq hands a credential over to a client, it has to know who the client is, which environments it has and who at the client may receive it. Keepiq owns none of that. It asks the apps that do, through three in-process events, and offers no handover form when nobody answers. This page records the agreed shape of each question and answer, so the answering apps and keepiq stay in step.

The events live in `lib/Event/Handover/`. Each answering app registers its listener by the event's class name as a string, so it runs unchanged when keepiq is not installed. A listener answers by calling `answer(array $rows)` once with all its rows. Keepiq keeps only rows with the required fields, drops the rest and logs a warning that names the event. Without any answer the list is empty (fail closed).

The client identifier everywhere is the uuid of the client object in pipelinq. Portaliq carries it on a client's portal account as the claim `clientOrganisation`.

## Which clients may this staff member hand over to?

- **Event:** `OCA\Keepiq\Event\Handover\ClientOrganisationsRequestedEvent`
- **Asked with:** `getStaffUid()`, the Nextcloud uid of the staff member.
- **Answered by:** pipelinq (`ClientOrganisationsListener`), with the clients that staff member may open in pipelinq, read with their own rights.
- **Row:** `{id, name}`, both required. `id` is the pipelinq client uuid.

## Which environments does this client have?

- **Event:** `OCA\Keepiq\Event\Handover\ClientEnvironmentsRequestedEvent`
- **Asked with:** `getClientOrganisationId()`, the pipelinq client uuid.
- **Answered by:** stackiq (`ClientEnvironmentsListener`), with the client's environments that are active or suspended.
- **Row:** `{ref, label}`, both required. `ref` is the environment uuid, `label` its address.

## Who at this client may receive it?

- **Event:** `OCA\Keepiq\Event\Handover\ClientContactsRequestedEvent`
- **Asked with:** `getClientOrganisationId()`, and `getSubjectRefs()` to narrow the answer to some portal accounts (an empty list means all of them).
- **Answered by:** portaliq (`ClientContactsListener`), with the portal accounts linked to the client.
- **Row:** `{subjectRef, name, role, isAdministrator, lastActive?}`. `subjectRef`, `name` and `role` are required text, `isAdministrator` a strict boolean, `lastActive` optional text. Only a contact with `isAdministrator: true` can be chosen as a recipient, and keepiq asks again at every reveal, so a removed administrator role takes effect at once.

## Without an answering app

When pipelinq is not installed, the handover page says that no client organisations are available and offers no form. When stackiq does not answer for a client, the environment field says that no environments are available and the handover cannot be sent. The vault, sharing and sends work as before in both cases.
