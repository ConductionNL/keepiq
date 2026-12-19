<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The From Passwork label on a vault row that the Passwork sync wrote, with
  the time of its last sync (passwork-sync REQ-PWS-009). The list answer
  carries `passworkSyncedAt` on such rows only; the label stays after cutover
  as the record of where the secret came from.

  @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
-->
<template>
	<span
		v-if="syncedAt"
		class="passwork-origin"
		:title="
			t('keepiq', 'Synced from Passwork on {date}', { date: syncedAtText })
		"
		data-testid="passwork-origin-marker">
		{{ t('keepiq', 'From Passwork') }}
	</span>
</template>

<script>
import { localDateTime } from '../utils/dateTime.js'

export default {
	name: 'PassworkOriginMarker',

	props: {
		/** The vault row; only its `passworkSyncedAt` (ISO 8601, absent for other rows) is read. */
		secret: {
			type: Object,
			required: true,
		},
	},

	computed: {
		/**
		 * The last sync, '' for a row that did not come from Passwork.
		 *
		 * @return {string}
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
		 */
		syncedAt() {
			return typeof this.secret.passworkSyncedAt === 'string'
				? this.secret.passworkSyncedAt
				: ''
		},

		/**
		 * The last sync in the viewer's locale.
		 *
		 * @return {string}
		 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#requirement-an-administrator-stops-the-sync-at-cutover-req-pws-009
		 */
		syncedAtText() {
			return localDateTime(this.syncedAt)
		},
	},
}
</script>

<style scoped>
.passwork-origin {
	margin-inline-start: 6px;
	padding: 0 6px;
	border-radius: var(--border-radius-pill);
	background-color: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	font-size: 0.85em;
	white-space: nowrap;
}
</style>
