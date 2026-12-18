/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Keepiq admin page is one admin shell with a tab per area the viewer
 * holds (hydra admin-settings-tabs row 16, ADR-004 Settings): board look,
 * underline strip, the tab in the fragment, lazy tabs; the version card
 * only for a viewer who holds General; each tab renders its own area.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md#1.1
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

vi.mock('../../src/store/store.js', () => ({
	initializeStores: vi.fn(() => Promise.resolve()),
}))

vi.mock('../../src/views/settings/Settings.vue', () => ({
	default: defineComponent({
		name: 'Settings',
		props: { area: { type: String, default: '' } },
		render() {
			return h('div', { class: 'area', 'data-area': this.area })
		},
	}),
}))

/**
 * Stands in for the library shell: records its props and renders the
 * default slot and every `tab-<id>` slot, so the test sees which area sits
 * on which tab.
 */
const ShellStub = defineComponent({
	name: 'CnAdminSettingsShell',
	inheritAttrs: false,
	setup(props, { slots }) {
		return () =>
			h('div', { class: 'shell' }, [
				h('div', { class: 'first-tab' }, slots.default?.()),
				...Object.keys(slots)
					.filter((name) => name.startsWith('tab-'))
					.map((name) =>
						h('div', { class: 'tab', 'data-slot': name }, slots[name]()),
					),
			])
	},
})

/**
 * Mount the admin root with the given held areas.
 *
 * @param {string[]} areas The held areas
 * @return {Promise<object>} The wrapper, after the stores are ready
 */
async function mountRoot(areas) {
	const { default: AdminRoot } =
		await import('../../src/views/settings/AdminRoot.vue')
	const wrapper = mount(AdminRoot, {
		props: { areas },
		global: {
			stubs: { CnAdminSettingsShell: ShellStub },
			mocks: { t: (app, text) => text },
		},
	})
	await flushPromises()
	return wrapper
}

describe('AdminRoot', () => {
	beforeEach(() => {
		window.history.replaceState(null, '', '/index.php/settings/admin/keepiq')
	})

	it('gives the shell the fleet admin pattern and a tab per held area', async () => {
		const wrapper = await mountRoot([
			'general',
			'policies',
			'applications',
			'people',
			'audit',
		])
		const shell = wrapper.findComponent({ name: 'CnAdminSettingsShell' })

		expect(shell.vm.$attrs.look).toBe('board')
		expect(shell.vm.$attrs.tabsVariant).toBe('underline')
		expect(shell.vm.$attrs.tabInFragment).toBe('')
		expect(shell.vm.$attrs.lazyTabs).toBe('')
		expect(shell.vm.$attrs.showVersionCard).toBe(true)
		expect(shell.vm.$attrs.showReimport).toBe(false)
		expect(shell.vm.$attrs.tabs.map((tab) => tab.id)).toEqual([
			'general',
			'policies',
			'applications',
			'people',
			'audit',
		])
	})

	it('renders the first area on the first tab and every other area on its own tab', async () => {
		const wrapper = await mountRoot(['general', 'people', 'audit'])

		expect(wrapper.find('.first-tab .area').attributes('data-area')).toBe(
			'general',
		)
		expect(
			wrapper
				.findAll('.tab')
				.map((tab) => [
					tab.attributes('data-slot'),
					tab.find('.area').attributes('data-area'),
				]),
		).toEqual([
			['tab-people', 'people'],
			['tab-audit', 'audit'],
		])
	})

	it('shows no version card to an admin who does not hold General', async () => {
		const wrapper = await mountRoot(['policies', 'audit'])
		const shell = wrapper.findComponent({ name: 'CnAdminSettingsShell' })

		expect(shell.vm.$attrs.showVersionCard).toBe(false)
		expect(wrapper.find('.first-tab .area').attributes('data-area')).toBe(
			'policies',
		)
		expect(shell.vm.$attrs.tabs.map((tab) => tab.id)).toEqual([
			'policies',
			'audit',
		])
	})

	it('draws no tab strip for an admin who holds one area', async () => {
		const wrapper = await mountRoot(['audit'])
		const shell = wrapper.findComponent({ name: 'CnAdminSettingsShell' })

		expect(shell.vm.$attrs.tabs).toEqual([])
		expect(wrapper.findAll('.tab')).toHaveLength(0)
		expect(wrapper.find('.first-tab .area').attributes('data-area')).toBe(
			'audit',
		)
	})

	it('opens the tab of a linked section and scrolls to it', async () => {
		window.history.replaceState(
			null,
			'',
			'/index.php/settings/admin/keepiq#section-siem',
		)
		const scrollIntoView = vi.fn()
		const spy = vi
			.spyOn(document, 'getElementById')
			.mockImplementation((id) =>
				id === 'section-siem' ? { scrollIntoView } : null,
			)

		await mountRoot(['general', 'audit'])
		await flushPromises()

		expect(window.location.hash).toBe('#audit')
		expect(scrollIntoView).toHaveBeenCalledWith({ block: 'start' })
		spy.mockRestore()
	})
})
