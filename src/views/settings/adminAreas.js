/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The five Keepiq admin areas and the sections each one renders
 * (admin-scoped-roles D1, D3). The server registers one settings class per
 * area and renders the admin template once per area the viewer holds, with
 * a mount element `#keepiq-settings-<key>` and an initial-state flag
 * `area-<key>`. One flag per area, because Nextcloud keeps only the last
 * value of a repeated initial-state key.
 *
 * The page is ONE admin shell with a tab per area the viewer holds (hydra
 * admin-settings-tabs row 16, ADR-004 Settings): it mounts on the element of
 * the first held area, and the other areas' elements stay empty. Each area
 * keeps its own delegable settings class, so a delegated admin sees only the
 * tabs of the areas they hold. The tab id is the area key and is the address
 * fragment (`/settings/admin/keepiq#audit`); keep the keys once shipped. A
 * tab's label is its area's name on Nextcloud's "Administration privileges"
 * page, so a delegated admin finds the area under the name it was given as.
 */

/**
 * Area keys in page order, each with the section components it renders.
 * Version and trash retention are Policies (decision of 2 Oct).
 *
 * @type {Array<{key: string, label: string, sections: string[]}>}
 */
export const ADMIN_AREAS = [
	{
		key: 'general',
		label: 'General',
		sections: [
			'AdminAreasSection',
			'CaHealthSection',
			'AttachmentLimitsSection',
			'OfflineCacheSection',
			'BreachCheckSection',
			'SiteDirectorySection',
			'SiteImagesSection',
			'AppLinksSection',
			'DeviceApprovalSection',
			'ItemTypesSection',
			'VaultBackupSection',
			'FederationPartnersSection',
		],
	},
	{
		key: 'policies',
		label: 'Policies',
		sections: [
			'PasswordPolicySection',
			'OrgPasswordPolicySection',
			'VaultPolicySection',
			'TeamFolderAutoConfirmSection',
			'RotationPolicySection',
			'RetentionPolicySection',
			'ExtensionSection',
		],
	},
	{
		key: 'applications',
		label: 'Applications and machine access',
		sections: ['ApplicationQueueSection', 'MachineLeaseSection'],
	},
	{
		key: 'people',
		label: 'People and offboarding',
		sections: [
			'MemberOverviewSection',
			'OffboardingSection',
			'AdminSuiteSection',
			'AccountRecoverySection',
			'HandoverGateSection',
			'DepositFoldersSection',
			'PassworkSyncSection',
		],
	},
	{
		key: 'audit',
		label: 'Audit and compliance',
		sections: [
			'AdminAuditSection',
			'ComplianceSection',
			'SiemSection',
			'AdminFlowTriggersSection',
			'HoneySection',
		],
	},
]

/**
 * The section component names of one area; none for an unknown area.
 *
 * @param {string} key The area key
 * @return {string[]} The section names
 *
 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#3.1
 */
export function sectionsOf(key) {
	return ADMIN_AREAS.find((area) => area.key === key)?.sections ?? []
}

/**
 * The areas the server rendered for this viewer, in page order.
 *
 * @param {function(string, string, boolean): boolean} loadState `@nextcloud/initial-state` loadState
 * @return {string[]} The area keys the viewer holds
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
 */
export function heldAreas(loadState) {
	return ADMIN_AREAS.map((area) => area.key).filter(
		(key) => loadState('keepiq', 'area-' + key, false) === true,
	)
}

/**
 * Mount the admin page once, on the element of the first area the viewer
 * holds, with every held area as a tab. Nothing mounts when the server
 * rendered no area.
 *
 * @param {object} deps Injected so the decision is testable
 * @param {function(string, string, boolean): boolean} deps.loadState `@nextcloud/initial-state` loadState
 * @param {function(string[], string): void} deps.mount Mounts the page with the held areas at a selector
 * @return {string[]} The area keys the page holds
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
 */
export function mountAdminPage({ loadState, mount }) {
	const areas = heldAreas(loadState)
	if (areas.length > 0) {
		mount(areas, '#keepiq-settings-' + areas[0])
	}
	return areas
}

/**
 * The tab strip of the held areas, labels translated. One held area draws
 * no strip: a tab strip with a single tab says nothing.
 *
 * @param {string[]} areas The held area keys, in page order
 * @param {function(string): string} translate Translates a label
 * @return {Array<{id: string, label: string}>} The tabs
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
 */
export function adminTabs(areas, translate) {
	if (areas.length < 2) {
		return []
	}
	return ADMIN_AREAS.filter((area) => areas.includes(area.key)).map((area) => ({
		id: area.key,
		label: translate(area.label),
	}))
}

/**
 * The area each linked section sits on. lib/Settings/connections.json links
 * a connection's settings to its section (`#section-siem`); the shell keeps
 * the tab in the fragment, so such a link is rewritten to its area's tab
 * before the shell reads the address, and the page scrolls to the section.
 *
 * @type {Record<string, string>}
 */
export const SECTION_AREAS = {
	'section-breach-check': 'general',
	'section-siem': 'audit',
	'section-passwork-sync': 'people',
}

/**
 * The section a link to the page named, its fragment rewritten to the
 * section's tab; '' when the fragment names a tab, nothing, or a section of
 * an area the viewer does not hold.
 *
 * @param {Window} win The window whose address to read and rewrite
 * @param {string[]} areas The held area keys
 * @return {string} The section id to scroll to, or ''
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.2
 */
export function sectionFromAddress(win, areas) {
	const section = (win?.location?.hash ?? '').replace(/^#/, '')
	const area = SECTION_AREAS[section]
	if (!area || !areas.includes(area) || !win.history?.replaceState) {
		return ''
	}
	const url = new URL(win.location.href)
	url.hash = area
	win.history.replaceState(win.history.state, '', url.toString())
	return section
}

/**
 * The settings API path of one area. People owns no settings keys.
 *
 * @param {'general'|'policies'|'applications'|'audit'} key The area key
 * @return {string} The path below /apps/keepiq
 *
 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#2.1
 */
export function areaSettingsPath(key) {
	return '/apps/keepiq/api/settings/admin/' + key
}
