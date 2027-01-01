<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  One handover item's details with its log, the same lines the client reads
  in the portal. Lives in its own file per ADR-004 (hydra gate-13).

  @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-and-client-read-the-same-item-log-req-hst-005
-->
<template>
	<CnDialog
		:open="detail !== null"
		:name="detail ? detail.item.label : ''"
		data-testid="handovers-detail-dialog"
		@update:open="(open) => !open && $emit('close')">
		<template v-if="detail">
			<p class="kq-handover-log__muted">
				{{ detail.item.clientOrganisationName }} ·
				{{ detail.item.environmentLabel }} ·
				{{ statusLabel(detail.item.status) }}
			</p>
			<h3>{{ t('keepiq', 'Log of this item') }}</h3>
			<ol class="kq-handover-log__log" data-testid="handovers-log">
				<li v-for="(line, index) in detail.log" :key="index">
					<span>{{ line.text }}</span>
					<span class="kq-handover-log__sub">{{ when(line.at) }}</span>
				</li>
			</ol>
			<p class="kq-handover-log__muted">
				{{ t('keepiq', 'The client reads the same lines in the portal.') }}
			</p>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { statusLabel, when } from '../handover/format.js'

export default {
	name: 'HandoverLogDialog',

	components: {
		CnDialog,
	},

	props: {
		/** `{item, log}` of the open item; null keeps the dialog closed. */
		detail: { type: Object, default: null },
	},

	emits: ['close'],

	methods: {
		t,
		statusLabel,
		when,
	},
}
</script>

<style scoped lang="scss">
.kq-handover-log {
	&__muted {
		color: var(--color-text-maxcontrast);
		margin: 0;
	}

	&__sub {
		display: block;
		font-size: 0.9em;
		color: var(--color-text-maxcontrast);
	}

	&__log {
		padding-inline-start: 18px;

		li {
			margin: 6px 0;
		}
	}
}
</style>
