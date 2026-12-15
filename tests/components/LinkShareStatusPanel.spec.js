/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * keepiq-share-sender REQ-KSS-003/004: the "Delen" panel.
 *
 * @spec openspec/changes/keepiq-share-sender/specs/link-sharing/spec.md
 */

import axios from '@nextcloud/axios'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import LinkShareStatusPanel from '../../src/components/share/LinkShareStatusPanel.vue'

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

const openedShare = {
	id: 'l1',
	live: true,
	recipientName: 'Fatima',
	passphraseDelivery: 'phone',
	state: 'open',
	steps: {
		verstuurd: '2026-12-14T09:12:00+00:00',
		geopend: '2026-12-14T10:00:00+00:00',
		getoond: null,
		bevestigd: null,
		ingetrokken: null,
	},
	log: [
		{ type: 'link_share.opened', actor: null, at: '2026-12-14T10:00:00+00:00' },
	],
}

describe('LinkShareStatusPanel', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('reads the status endpoint of the item', async () => {
		const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: [] })
		const wrapper = mount(LinkShareStatusPanel, {
			propsData: { secretId: 'sec-1' },
		})
		await flush()
		expect(get.mock.calls[0][0]).toContain(
			'/api/v1/secrets/sec-1/link-shares/status',
		)
		expect(
			wrapper.find('[data-testid="link-share-status-empty"]').exists(),
		).toBe(true)
	})

	it('shows sent and opened reached, shown and confirmed not yet', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: [openedShare] })
		const wrapper = mount(LinkShareStatusPanel, {
			propsData: { secretId: 'sec-1' },
		})
		await flush()
		const done = (key) =>
			wrapper
				.find(`[data-testid="link-share-step-${key}"]`)
				.classes()
				.includes('keepiq-link-status__step--done')
		expect(done('verstuurd')).toBe(true)
		expect(done('geopend')).toBe(true)
		expect(done('getoond')).toBe(false)
		expect(done('bevestigd')).toBe(false)
		expect(
			wrapper.findAll('[data-testid="link-share-status-card"]'),
		).toHaveLength(1)
		expect(wrapper.findAll('[data-testid="link-share-log-entry"]')).toHaveLength(
			1,
		)
	})

	it('says once what keepiq sees and does not see, only when there are shares', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: [openedShare, { ...openedShare, id: 'l2' }],
		})
		const wrapper = mount(LinkShareStatusPanel, {
			propsData: { secretId: 'sec-1' },
		})
		await flush()
		const seen = wrapper.findAll('[data-testid="link-share-status-seen"]')
		expect(seen).toHaveLength(1)
		expect(seen[0].findAll('li')).toHaveLength(4)
		expect(seen[0].text()).toContain('We see a wrong passphrase, and how often.')
	})

	it('says nothing about what keepiq sees without shares', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: [] })
		const wrapper = mount(LinkShareStatusPanel, {
			propsData: { secretId: 'sec-1' },
		})
		await flush()
		expect(wrapper.find('[data-testid="link-share-status-seen"]').exists()).toBe(
			false,
		)
	})

	it('offers the actions on a live share and the read-out only when it is passed by phone', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: [
				openedShare,
				{ ...openedShare, id: 'l2', passphraseDelivery: 'known' },
			],
		})
		const wrapper = mount(LinkShareStatusPanel, {
			propsData: { secretId: 'sec-1' },
		})
		await flush()
		expect(wrapper.findAll('[data-testid="link-share-remind"]')).toHaveLength(2)
		expect(wrapper.findAll('[data-testid="link-share-read-out"]')).toHaveLength(
			1,
		)
	})

	it('offers no actions on an ended share', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: [{ ...openedShare, live: false, state: 'ingetrokken' }],
		})
		const wrapper = mount(LinkShareStatusPanel, {
			propsData: { secretId: 'sec-1' },
		})
		await flush()
		expect(wrapper.find('[data-testid="link-share-remind"]').exists()).toBe(
			false,
		)
		expect(wrapper.find('[data-testid="link-share-status-state"]').text()).toBe(
			'Revoked',
		)
	})

	it('posts the action and says when the mail could not be sent', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: [openedShare] })
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { mailSent: false } })
		const wrapper = mount(LinkShareStatusPanel, {
			propsData: { secretId: 'sec-1' },
		})
		await flush()
		await wrapper.vm.act(openedShare, 'remind')
		expect(post.mock.calls[0][0]).toContain('/api/v1/link-shares/l1/remind')
		expect(
			wrapper.find('[data-testid="link-share-status-message"]').text(),
		).toBe('The mail could not be sent.')
	})

	it('revokes through the existing link share delete', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({ data: [openedShare] })
		const del = vi
			.spyOn(axios, 'delete')
			.mockResolvedValue({ data: { status: 'deleted' } })
		const wrapper = mount(LinkShareStatusPanel, {
			propsData: { secretId: 'sec-1' },
		})
		await flush()
		await wrapper.vm.revoke(openedShare)
		expect(del.mock.calls[0][0]).toContain('/api/v1/link-shares/l1')
	})
})
