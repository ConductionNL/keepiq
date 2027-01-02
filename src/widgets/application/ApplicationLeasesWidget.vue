<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The leases card of the application detail page: the existing leases panel
  (with its lease policy form), given the application id from the record.

  @spec openspec/changes/declarative-pages-g2-application-detail/tasks.md
-->
<template>
	<ApplicationLeasesPanel
		v-if="applicationId"
		:applicationId="applicationId"
		data-testid="application-leases-widget" />
</template>

<script>
import ApplicationLeasesPanel from '../../components/application/ApplicationLeasesPanel.vue'
import applicationIdFromRecord from './applicationIdFromRecord.js'

export default {
	name: 'ApplicationLeasesWidget',

	components: { ApplicationLeasesPanel },

	mixins: [applicationIdFromRecord],
}
</script>
