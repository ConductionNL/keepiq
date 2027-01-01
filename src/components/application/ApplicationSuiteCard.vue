<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The encryption suite of one application: whether it has an active
  certificate and, on request, the certificate itself. Mounted as a body
  section of the ApplicationDetail manifest page.

  @spec openspec/specs/application-mgmt/spec.md#requirement-encryptionsuite-via-csr
-->
<template>
	<section class="application-suite" data-testid="application-suite">
		<h3>{{ t('keepiq', 'Encryption suite') }}</h3>
		<p v-if="loading">
			{{ t('keepiq', 'Loading certificate…') }}
		</p>
		<NcNoteCard v-else-if="!certificate" type="warning">
			{{ t('keepiq', 'No active encryption suite for this application.') }}
		</NcNoteCard>
		<template v-else>
			<p>
				{{
					t(
						'keepiq',
						'Certificate active. The application decrypts secrets with its private key.',
					)
				}}
			</p>
			<details class="application-suite__cert">
				<summary>{{ t('keepiq', 'Show certificate') }}</summary>
				<pre class="application-suite__pem">{{ certificate }}</pre>
			</details>
		</template>
	</section>
</template>

<script>
import { NcNoteCard } from '@nextcloud/vue'
import { useApplicationStore } from '../../store/modules/application.js'

export default {
	name: 'ApplicationSuiteCard',

	components: { NcNoteCard },

	props: {
		/** The application whose certificate is shown. */
		applicationId: {
			type: String,
			required: true,
		},
	},

	data() {
		return {
			loading: false,
			certificate: '',
		}
	},

	watch: {
		applicationId: {
			immediate: true,
			/**
			 * @param {string} id The application id.
			 *
			 * @spec openspec/specs/application-mgmt/spec.md#requirement-encryptionsuite-via-csr
			 */
			handler(id) {
				if (id) {
					this.load(id)
				}
			},
		},
	},

	methods: {
		/**
		 * Load the active certificate; a 404 or 400 means there is none.
		 *
		 * @param {string} id The application id.
		 * @return {Promise<void>}
		 * @spec openspec/specs/application-mgmt/spec.md#requirement-encryptionsuite-via-csr
		 */
		async load(id) {
			this.loading = true
			this.certificate = ''
			try {
				this.certificate = await useApplicationStore().fetchCertificate(id)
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
.application-suite__pem {
	max-height: 240px;
	overflow: auto;
	padding: 8px;
	background: var(--color-background-dark);
	border-radius: var(--border-radius);
	font-size: 0.85em;
}
</style>
