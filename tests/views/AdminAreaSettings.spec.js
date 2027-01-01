/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The admin page holds a tab per area the viewer holds (admin-scoped-roles
 * D3, admin-settings-tabs): the page mounts once, on the first area the
 * server provided, each area's tab renders only its own sections, and a
 * section link opens the tab that holds it.
 *
 * @spec openspec/changes/archive/2026-10-04-admin-scoped-roles/tasks.md#3.1
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
 * @spec openspec/specs/admin-scoped-roles/spec.md#scenario-administrator-builds-an-auditor-role
 */

import { shallowMount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import Settings from '../../src/views/settings/Settings.vue'
import {
	ADMIN_AREAS,
	adminTabs,
	areaSettingsPath,
	heldAreas,
	mountAdminPage,
	SECTION_AREAS,
	sectionFromAddress,
	sectionsOf,
} from '../../src/views/settings/adminAreas.js'

/**
 * A window with an address and a history whose replaceState is recorded.
 *
 * @param {string} href The address
 * @return {object} The window
 */
function fakeWindow(href) {
	const url = new URL(href)
	return {
		location: { href, hash: url.hash },
		history: { state: null, replaceState: vi.fn() },
	}
}

describe('admin areas', () => {
	it('mounts the page once, on the first area the server provided, with every held area', () => {
		const provided = { 'area-audit': true, 'area-policies': true }
		const mount = vi.fn()
		const mounted = mountAdminPage({
			loadState: (app, key, fallback) => provided[key] ?? fallback,
			mount,
		})

		expect(mounted).toEqual(['policies', 'audit'])
		expect(mount).toHaveBeenCalledTimes(1)
		expect(mount).toHaveBeenCalledWith(
			['policies', 'audit'],
			'#keepiq-settings-policies',
		)
	})

	it('mounts nothing when no area flag is present', () => {
		const mount = vi.fn()
		const mounted = mountAdminPage({
			loadState: (app, key, fallback) => fallback,
			mount,
		})

		expect(mounted).toEqual([])
		expect(mount).not.toHaveBeenCalled()
	})

	it('holds an area only when its flag is exactly true', () => {
		const provided = {
			'area-general': true,
			'area-people': 'true',
			'area-audit': 1,
		}

		expect(heldAreas((app, key, fallback) => provided[key] ?? fallback)).toEqual(
			['general'],
		)
	})

	it('draws a tab per held area in page order, the area key as the tab id', () => {
		const tabs = adminTabs(
			['general', 'people', 'audit'],
			(label) => 'nl:' + label,
		)

		expect(tabs).toEqual([
			{ id: 'general', label: 'nl:General' },
			{ id: 'people', label: 'nl:People and offboarding' },
			{ id: 'audit', label: 'nl:Audit and compliance' },
		])
		expect(
			adminTabs(
				ADMIN_AREAS.map((area) => area.key),
				(label) => label,
			).map((tab) => tab.label),
		).toEqual([
			'General',
			'Policies',
			'Applications and machine access',
			'People and offboarding',
			'Audit and compliance',
		])
	})

	it('draws no tab strip for a single held area', () => {
		expect(adminTabs(['audit'], (label) => label)).toEqual([])
		expect(adminTabs([], (label) => label)).toEqual([])
	})

	it('rewrites a link to a section to the tab of its area', () => {
		const win = fakeWindow(
			'https://cloud.example/index.php/settings/admin/keepiq#section-siem',
		)

		expect(sectionFromAddress(win, ['general', 'audit'])).toBe('section-siem')
		expect(win.history.replaceState).toHaveBeenCalledWith(
			null,
			'',
			'https://cloud.example/index.php/settings/admin/keepiq#audit',
		)
	})

	it('leaves a tab fragment, an unknown fragment and a section of an area not held alone', () => {
		for (const [hash, areas] of [
			['#people', ['general', 'people']],
			['#nope', ['general']],
			['', ['general']],
			['#section-siem', ['general', 'people']],
		]) {
			const win = fakeWindow(
				'https://cloud.example/index.php/settings/admin/keepiq' + hash,
			)

			expect(sectionFromAddress(win, areas)).toBe('')
			expect(win.history.replaceState).not.toHaveBeenCalled()
		}
		expect(sectionFromAddress(null, ['general'])).toBe('')
	})

	it('names a held area for every linked section', () => {
		for (const area of Object.values(SECTION_AREAS)) {
			expect(ADMIN_AREAS.map((entry) => entry.key)).toContain(area)
		}
		expect(SECTION_AREAS['section-breach-check']).toBe('general')
		expect(sectionsOf('general')).toContain('BreachCheckSection')
		expect(sectionsOf('audit')).toContain('SiemSection')
	})

	it('gives every section to exactly one area', () => {
		const all = ADMIN_AREAS.flatMap((area) => area.sections)

		expect(new Set(all).size).toBe(all.length)
		expect(ADMIN_AREAS.map((area) => area.key)).toEqual([
			'general',
			'policies',
			'applications',
			'people',
			'audit',
		])
	})

	it('puts retention in Policies and the CA in General (decision of 2 Oct)', () => {
		expect(sectionsOf('policies')).toContain('RetentionPolicySection')
		expect(sectionsOf('general')).toContain('CaHealthSection')
		expect(sectionsOf('general')).not.toContain('RetentionPolicySection')
		expect(sectionsOf('nope')).toEqual([])
	})

	it('names one settings route per area', () => {
		expect(areaSettingsPath('audit')).toBe(
			'/apps/keepiq/api/settings/admin/audit',
		)
	})

	it.each(ADMIN_AREAS.map((area) => [area.key, area.sections]))(
		'renders only the %s sections',
		(key, sections) => {
			const wrapper = shallowMount(Settings, { props: { area: key } })
			const rendered = wrapper
				.findAll('.keepiq-settings > *')
				.map((node) => node.element.tagName.toLowerCase())

			expect(rendered).toHaveLength(sections.length)
			for (const other of ADMIN_AREAS.filter((a) => a.key !== key)) {
				for (const section of other.sections) {
					expect(wrapper.findComponent({ name: section }).exists()).toBe(
						false,
					)
				}
			}
			for (const section of sections) {
				expect(wrapper.findComponent({ name: section }).exists()).toBe(true)
			}
		},
	)

	// Scenario "Administrator builds an auditor role" (admin-scoped-roles):
	// a member of the group delegated only "Audit and compliance" is served
	// only the audit area flag, so the page mounts that area alone.
	it('shows an auditor the audit log, compliance and SIEM sections and no policy, application or offboarding one', () => {
		const provided = { 'area-audit': true }
		const mount = vi.fn()
		const held = mountAdminPage({
			loadState: (app, key, fallback) => provided[key] ?? fallback,
			mount,
		})
		expect(held).toEqual(['audit'])
		expect(mount).toHaveBeenCalledWith(['audit'], '#keepiq-settings-audit')
		expect(adminTabs(held, (label) => label)).toEqual([])

		const wrapper = shallowMount(Settings, { props: { area: held[0] } })
		for (const shown of [
			'AdminAuditSection',
			'ComplianceSection',
			'SiemSection',
		]) {
			expect(wrapper.findComponent({ name: shown }).exists()).toBe(true)
		}
		for (const hidden of [
			'PasswordPolicySection',
			'VaultPolicySection',
			'ApplicationQueueSection',
			'MachineLeaseSection',
			'OffboardingSection',
		]) {
			expect(wrapper.findComponent({ name: hidden }).exists()).toBe(false)
		}
	})
})
