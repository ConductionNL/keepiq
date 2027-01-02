<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The encryption-suite card of the application detail page: whether the
  application has an active certificate, and the certificate itself behind a
  disclosure. The certificate comes from its own endpoint
  (/api/v1/applications/{id}/certificate), which is why it is a widget rather
  than a facts row over the record.

  @spec openspec/changes/declarative-pages-g2-application-detail/tasks.md
-->
<template>
	<section class="application-certificate-widget" data-testid="application-certificate-widget">
		<p v-if="loading">
			{{ t('keepiq', 'Loading certificate…') }}
		</p>
		<NcNoteCard v-else-if="!certificate" type="warning">
			{{ t('keepiq', 'No active encryption suite for this application.') }}
		</NcNoteCard>
		<template v-else>
			<p class="application-certificate-widget__status">
				{{ t('keepiq', 'Certificate active. The application decrypts secrets with its private key.') }}
			</p>
			<details class="application-certificate-widget__cert">
				<summary>{{ t('keepiq', 'Show certificate') }}</summary>
				<pre class="application-certificate-widget__pem">{{ certificate }}</pre>
			</details>
		</template>
	</section>
</template>

<script>
import { NcNoteCard } from '@nextcloud/vue'
import { useApplicationStore } from '../../store/modules/application.js'

export default {
	name: 'ApplicationCertificateWidget',

	components: { NcNoteCard },

	props: {
		/**
		 * The application's id, bound by the detail page from the route.
		 */
		objectId: {
			type: [String, Number],
			default: '',
		},
	},

	data() {
		return {
			loading: false,
			certificate: '',
		}
	},

	watch: {
		objectId: {
			immediate: true,
			/**
			 * @spec exclude Watcher plumbing: reloads the certificate when the id changes.
			 */
			handler() {
				this.load()
			},
		},
	},

	methods: {
		/**
		 * Fetch the active certificate; a missing suite (404/400) shows the warning instead.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-encryptionsuite-via-csr
		 */
		async load() {
			this.certificate = ''
			if (!this.objectId) {
				return
			}
			this.loading = true
			try {
				this.certificate = await useApplicationStore().fetchCertificate(String(this.objectId))
			} catch {
				this.certificate = ''
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style scoped>
.application-certificate-widget__pem {
	overflow-x: auto;
	white-space: pre-wrap;
	word-break: break-all;
	font-size: 0.85em;
}
</style>
