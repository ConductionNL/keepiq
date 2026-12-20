/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The stale-data banner of `src/App.vue`: reading the vault from the offline
 * cache shows a banner that says so and names the last sync time; reading
 * it live shows none.
 *
 * The shell is mounted shallowly with created() replaced, so no store
 * initialises over HTTP; CnAppRoot is stubbed.
 *
 * @spec openspec/specs/offline-readonly-cache/spec.md#scenario-banner-appears-when-reading-cached-data-offline
 */

import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import App from '../../src/App.vue'
import { useOfflineStore } from '../../src/store/modules/offline.js'

vi.mock('../../src/store/store.js', () => ({
	initializeStores: vi.fn(),
}))

const SYNCED = '2026-07-20T04:00:00+00:00'

/**
 * Mount the shell with created() switched off.
 *
 * @return {import('@vue/test-utils').VueWrapper} The wrapper.
 */
function mountShell() {
	return mount(
		{
			...App,
			created() {},
			// The shared setup's t() leaves placeholders; this one fills them,
			// so the rendered sync time is visible.
			methods: {
				...App.methods,
				t: (_app, key, vars) =>
					Object.entries(vars || {}).reduce(
						(text, [name, value]) => text.replace(`{${name}}`, value),
						key,
					),
			},
		},
		{
			shallow: true,
			global: {
				stubs: { CnAppRoot: { template: '<div class="cn-app-root" />' } },
				mocks: {
					$route: {
						name: 'SecretList',
						params: {},
						query: {},
						path: '/secrets',
					},
					$router: { push: vi.fn(), replace: vi.fn() },
				},
			},
		},
	)
}

describe('App.vue offline banner', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		window.history.replaceState(null, '', '/apps/keepiq/')
	})

	it('says the vault is read from the cache and names the last sync time', async () => {
		const offline = useOfflineStore()
		offline.servedFromCache = true
		offline.syncedAt = SYNCED

		const wrapper = mountShell()
		const banner = wrapper.find('[data-testid="offline-stale-banner"]')

		expect(banner.exists()).toBe(true)
		expect(wrapper.vm.syncedLabel).toBe(new Date(SYNCED).toLocaleString())
		expect(banner.text()).toContain('Offline, read-only. Last synced')
		expect(banner.text()).toBe(
			`Offline, read-only. Last synced ${new Date(SYNCED).toLocaleString()}.`,
		)
	})

	it('shows no banner while the vault is read live', () => {
		const offline = useOfflineStore()
		offline.servedFromCache = false
		offline.syncedAt = SYNCED

		const wrapper = mountShell()

		expect(wrapper.find('[data-testid="offline-stale-banner"]').exists()).toBe(
			false,
		)
	})
})
