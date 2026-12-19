/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/passwork-sync/tasks.md#4.2
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import PassworkOriginMarker from '../../src/components/PassworkOriginMarker.vue'

function mountMarker(secret) {
	return mount(PassworkOriginMarker, {
		props: { secret },
		global: {
			mixins: [
				{
					methods: {
						t: (_app, key, vars = {}) =>
							key.replace(
								/\{(\w+)\}/g,
								(_m, name) => vars[name] ?? '',
							),
					},
				},
			],
		},
	})
}

describe('PassworkOriginMarker', () => {
	it('labels a row from Passwork with its last sync', () => {
		const wrapper = mountMarker({
			id: 's1',
			passworkSyncedAt: '2026-12-19T14:02:00+00:00',
		})
		const marker = wrapper.find('[data-testid="passwork-origin-marker"]')
		expect(marker.exists()).toBe(true)
		expect(marker.text()).toBe('From Passwork')
		expect(marker.attributes('title')).toMatch(/^Synced from Passwork on .+/)
	})

	it('shows nothing on any other row', () => {
		const wrapper = mountMarker({ id: 's2' })
		expect(wrapper.find('[data-testid="passwork-origin-marker"]').exists()).toBe(
			false,
		)
	})
})
