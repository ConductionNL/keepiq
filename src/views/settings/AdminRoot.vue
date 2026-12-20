<!--
  SPDX-License-Identifier: EUPL-1.2
  SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>

  The Keepiq admin page: ONE admin shell with a tab per area the viewer holds
  (hydra admin-settings-tabs row 16, ADR-004 Settings): board look, underline
  strip, the open tab in the address fragment, one tab mounted at a time.
  Each area stays its own delegable settings class (admin-scoped-roles D1),
  so a delegated admin sees only the tabs of their areas. The version card
  belongs to General (admin-scoped-roles D3): an admin who does not hold
  General sees no version card. There is no re-import: Keepiq imports no
  configuration from another app (ADR-006).

  @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
-->
<template>
	<CnAdminSettingsShell
		appId="keepiq"
		appName="Keepiq"
		look="board"
		:tabs="tabs"
		tabsVariant="underline"
		tabInFragment
		lazyTabs
		:showVersionCard="holdsGeneral"
		:showReimport="false">
		<!-- The first tab: the shell's version card (General only), then the
		     sections of the first held area. -->
		<Settings v-if="storesReady && firstArea" :area="firstArea" />
		<template v-for="area in otherAreas" :key="area" #[tabSlot(area)]>
			<Settings v-if="storesReady" :area="area" />
		</template>
	</CnAdminSettingsShell>
</template>

<script>
import { CnAdminSettingsShell } from '@conduction/nextcloud-vue'
import Settings from './Settings.vue'
import { initializeStores } from '../../store/store.js'
import { adminTabs, sectionFromAddress } from './adminAreas.js'

export default {
	name: 'AdminRoot',
	components: {
		CnAdminSettingsShell,
		Settings,
	},

	props: {
		/**
		 * The admin areas the viewer holds, in page order: general,
		 * policies, applications, people and audit, or a part of them.
		 */
		areas: {
			type: Array,
			default: () => ['general'],
		},
	},

	data() {
		return {
			storesReady: false,
			// A link to a section (lib/Settings/connections.json) is
			// rewritten to its tab before the shell reads the address.
			pendingSection: sectionFromAddress(
				typeof window === 'undefined' ? null : window,
				this.areas,
			),
		}
	},

	computed: {
		/**
		 * The tab strip: one tab per held area; none for a single area.
		 *
		 * @return {Array<{id: string, label: string}>}
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
		 */
		tabs() {
			return adminTabs(this.areas, (label) => this.t('keepiq', label))
		},

		/**
		 * The area on the first tab.
		 *
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
		 */
		firstArea() {
			return this.areas[0] ?? ''
		},

		/**
		 * The areas on the other tabs.
		 *
		 * @return {string[]}
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
		 */
		otherAreas() {
			return this.areas.slice(1)
		},

		/**
		 * Whether the viewer holds General, the area of the version card.
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
		 */
		holdsGeneral() {
			return this.areas.includes('general')
		},
	},

	/**
	 * Initialise the Pinia stores backing the admin-settings sections
	 * before rendering them, then scroll to a linked section.
	 *
	 * @spec openspec/changes/retrofit-2026-05-25-doriath-coverage/tasks.md#task-8
	 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.2
	 */
	async created() {
		await initializeStores()
		this.storesReady = true
		this.$nextTick(() => this.scrollToPendingSection())
	},

	methods: {
		/**
		 * The shell's slot name of an area's tab.
		 *
		 * @param {string} area The area key
		 * @return {string}
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
		 */
		tabSlot(area) {
			return 'tab-' + area
		},

		/**
		 * Scroll to the section a link named, once; a section not on the
		 * page scrolls nowhere and is dropped.
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.2
		 */
		scrollToPendingSection() {
			const id = this.pendingSection
			this.pendingSection = ''
			const section =
				id && typeof document !== 'undefined'
					? document.getElementById(id)
					: null
			if (section && typeof section.scrollIntoView === 'function') {
				section.scrollIntoView({ block: 'start' })
			}
		},
	},
}
</script>
