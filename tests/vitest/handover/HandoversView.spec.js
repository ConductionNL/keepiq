// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The staff list of client handovers: one action per status, tabs with
 * counts, revoke with a reason, a refused reminder that names the next
 * time, what waits on staff and the key figures.
 *
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-see-every-handover-item-with-the-action-its-status-allows-req-hst-006
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-staff-narrow-the-list-by-tab-search-and-filters-req-hst-006b
 * @spec openspec/changes/handover-receipt-and-status/specs/handover-status/spec.md#requirement-key-figures-cover-the-last-90-days-req-hst-007
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import HandoversView from '../../../src/views/handover/HandoversView.vue'

const CONTEXT = {
	enabled: true,
	isStaff: true,
	minTrust: 'substantial',
	types: ['api_key', 'client_secret', 'password', 'login'],
	expiryHours: [24, 168, 720],
}

/**
 * A list row.
 *
 * @param {string} itemId The item id.
 * @param {string} status The status.
 * @param {string} action The action.
 * @param {object} extra More fields.
 * @return {object}
 */
function row(itemId, status, action, extra = {}) {
	return {
		itemId,
		handoverId: 'h-' + itemId,
		secretId: 's-' + itemId,
		label: 'Item ' + itemId,
		type: 'api_key',
		status,
		action,
		clientOrganisationId: 'c-zd',
		clientOrganisationName: 'Gemeente Zuiddrecht',
		environmentRef: 'env-zd',
		environmentLabel: 'zuiddrecht.conduction.cloud',
		recipients: ['Fatima el Idrissi', 'Joris Smit'],
		sentAt: '2026-12-12T09:12:00+00:00',
		sentByName: 'Noor de Vries',
		expiresAt: '2026-12-19T09:12:00+00:00',
		revealedByName: null,
		revealedAt: null,
		confirmedByName: null,
		confirmedAt: null,
		revokedAt: null,
		revokeReason: null,
		expireReason: null,
		remindedAt: null,
		staffRemindedAt: null,
		replacedAt: null,
		confirmationRequired: true,
		rotationRequestId: null,
		...extra,
	}
}

const PAGE = {
	results: [
		row('sent1', 'sent', 'revoke'),
		row('shown1', 'shown', 'remind', {
			revealedByName: 'Ruben Vermeulen',
			revealedAt: '2026-12-12T17:05:00+00:00',
		}),
		row('exp1', 'expired', 'resend'),
		row('rot1', 'rotation_requested', 'handle', { rotationRequestId: 'rq-18' }),
		row('conf1', 'confirmed', 'details', {
			confirmedByName: 'Daan Veldhuis',
			confirmedAt: '2026-12-02T10:31:00+00:00',
		}),
	],
	total: 14,
	page: 1,
	limit: 8,
	counts: { all: 14, unconfirmed: 3, rotation: 1, expired: 1, done: 9 },
	clients: [
		{ id: 'c-zd', name: 'Gemeente Zuiddrecht' },
		{ id: 'c-wh', name: 'Gemeente Westerhaven' },
	],
	waiting: [
		{
			kind: 'rotation_requested',
			itemId: 'rot1',
			rotationRequestId: 'rq-18',
			label: 'SMTP-wachtwoord',
			clientOrganisationName: 'Gemeente Zuiddrecht',
		},
		{
			kind: 'expired',
			itemId: 'exp1',
			rotationRequestId: null,
			label: 'Inlog testaccount',
			clientOrganisationName: 'Waterschap Rijnmonden',
		},
	],
	figures: {
		statuses: {
			sent: 2,
			shown: 3,
			confirmed: 23,
			expired: 1,
			rotation_requested: 1,
			revoked: 1,
		},
		clients: 6,
		medianSecondsToConfirm: 12000,
	},
}

let router

/**
 * Answer the context and the list.
 *
 * @param {object} context The context.
 * @return {void}
 */
function answer(context = CONTEXT) {
	vi.spyOn(axios, 'get').mockImplementation((url) => {
		if (url.endsWith('/handovers/context')) {
			return Promise.resolve({ data: context })
		}
		if (url.endsWith('/handovers/items')) {
			return Promise.resolve({ data: PAGE })
		}
		if (url.endsWith('/handovers/items/conf1')) {
			return Promise.resolve({
				data: {
					item: PAGE.results[4],
					log: [
						{
							event: 'handover_item.confirmed',
							at: '2026-12-02T10:31:00+00:00',
							actorKind: 'client',
							actorName: 'Daan Veldhuis',
							text: 'Ontvangst bevestigd door Daan Veldhuis',
						},
						{
							event: 'handover.created',
							at: '2026-12-02T10:05:00+00:00',
							actorKind: 'staff',
							actorName: 'Noor de Vries',
							text: 'Klaargezet door Noor de Vries voor Daan Veldhuis',
						},
					],
				},
			})
		}
		return Promise.reject(new Error('unexpected GET ' + url))
	})
}

/**
 * Mount the list.
 *
 * @return {Promise<object>}
 */
async function mountList() {
	router = { push: vi.fn() }
	const wrapper = mount(HandoversView, {
		global: { mocks: { $route: { query: {} }, $router: router } },
	})
	await flushPromises()
	return wrapper
}

describe('HandoversView', () => {
	beforeEach(() => {
		vi.restoreAllMocks()
		vi.clearAllMocks()
	})

	it('offers one action per status', async () => {
		answer()
		const wrapper = await mountList()
		const label = (id) =>
			wrapper.get(`[data-testid="handovers-action-${id}"]`).text()
		expect(label('sent1')).toBe('Revoke')
		expect(label('shown1')).toBe('Remind')
		expect(label('exp1')).toBe('Send again')
		expect(label('rot1')).toBe('Handle')
		expect(label('conf1')).toBe('Details')
		expect(wrapper.get('[data-testid="handovers-row-shown1"]').text()).toContain(
			'Only rotation helps now.',
		)
	})

	it('shows the tabs with their counts and loads a tab', async () => {
		answer()
		const wrapper = await mountList()
		expect(wrapper.get('[data-testid="handovers-tab-all"]').text()).toContain(
			'14',
		)
		expect(
			wrapper.get('[data-testid="handovers-tab-unconfirmed"]').text(),
		).toContain('3')
		expect(wrapper.get('[data-testid="handovers-tab-done"]').text()).toContain(
			'9',
		)
		await wrapper.get('[data-testid="handovers-tab-rotation"]').trigger('click')
		await flushPromises()
		const last = axios.get.mock.calls
			.filter(([url]) => url.endsWith('/handovers/items'))
			.at(-1)
		expect(last[1].params).toMatchObject({ tab: 'rotation', page: 1, limit: 8 })
	})

	it('filters on client and type and pages', async () => {
		answer()
		const wrapper = await mountList()
		await wrapper.get('[data-testid="handovers-client"]').setValue('c-zd')
		await flushPromises()
		await wrapper.get('[data-testid="handovers-type"]').setValue('password')
		await flushPromises()
		await wrapper.get('[data-testid="handovers-next"]').trigger('click')
		await flushPromises()
		const last = axios.get.mock.calls
			.filter(([url]) => url.endsWith('/handovers/items'))
			.at(-1)
		expect(last[1].params).toMatchObject({
			client: 'c-zd',
			type: 'password',
			page: 2,
		})
		expect(wrapper.get('[data-testid="handovers-range"]').text()).toBe(
			'1 to 8 of 14',
		)
	})

	it('revokes with a reason from the dialog', async () => {
		answer()
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { status: 'revoked' } })
		const wrapper = await mountList()
		await wrapper.get('[data-testid="handovers-action-sent1"]').trigger('click')
		expect(
			wrapper
				.get('[data-testid="handovers-revoke-dialog"]')
				.attributes('data-open'),
		).toBe('true')
		expect(
			wrapper.get('[data-testid="handovers-revoke-confirm"]').element.disabled,
		).toBe(true)
		await wrapper
			.get('[data-testid="handovers-revoke-reason"]')
			.setValue('verkeerde omgeving')
		await wrapper
			.get('[data-testid="handovers-revoke-confirm"]')
			.trigger('click')
		await flushPromises()
		expect(post).toHaveBeenCalledWith(
			'/apps/keepiq/api/handovers/items/sent1/revoke',
			{ reason: 'verkeerde omgeving' },
		)
		expect(
			wrapper
				.get('[data-testid="handovers-revoke-dialog"]')
				.attributes('data-open'),
		).toBe('false')
	})

	it('shows the server refusal of a revoke', async () => {
		answer()
		vi.spyOn(axios, 'post').mockRejectedValue({
			response: {
				status: 409,
				data: { message: 'Only rotation helps now', check: 'state' },
			},
		})
		const wrapper = await mountList()
		await wrapper.get('[data-testid="handovers-action-sent1"]').trigger('click')
		await wrapper
			.get('[data-testid="handovers-revoke-reason"]')
			.setValue('te laat')
		await wrapper
			.get('[data-testid="handovers-revoke-confirm"]')
			.trigger('click')
		await flushPromises()
		expect(wrapper.get('[data-testid="handovers-revoke-error"]').text()).toBe(
			'Only rotation helps now',
		)
	})

	it('reminds, and a second reminder names the next possible time', async () => {
		answer()
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValueOnce({
				data: {
					remindedAt: '2026-12-13T09:00:00+00:00',
					nextAt: '2026-12-14T09:00:00+00:00',
				},
			})
			.mockRejectedValueOnce({
				response: {
					status: 429,
					data: {
						message:
							'The next reminder is possible on 14 December at 09:00',
						check: 'remind',
					},
				},
			})
		const wrapper = await mountList()
		await wrapper.get('[data-testid="handovers-action-shown1"]').trigger('click')
		await flushPromises()
		expect(post).toHaveBeenCalledWith(
			'/apps/keepiq/api/handovers/items/shown1/remind',
		)
		expect(
			wrapper.get('[data-testid="handovers-notice-shown1"]').text(),
		).toContain('Reminder sent.')
		await wrapper.get('[data-testid="handovers-action-shown1"]').trigger('click')
		await flushPromises()
		expect(wrapper.get('[data-testid="handovers-notice-shown1"]').text()).toBe(
			'The next reminder is possible on 14 December at 09:00',
		)
	})

	it('opens the form for a resend and the rotation page for a request', async () => {
		answer()
		const wrapper = await mountList()
		await wrapper.get('[data-testid="handovers-action-exp1"]').trigger('click')
		expect(router.push).toHaveBeenCalledWith({
			name: 'HandoverNew',
			query: { resendOf: 'exp1' },
		})
		await wrapper.get('[data-testid="handovers-action-rot1"]').trigger('click')
		expect(router.push).toHaveBeenCalledWith({
			name: 'HandoverRotation',
			params: { id: 'rq-18' },
		})
	})

	it('shows the item log in the details', async () => {
		answer()
		const wrapper = await mountList()
		await wrapper.get('[data-testid="handovers-action-conf1"]').trigger('click')
		await flushPromises()
		const log = wrapper.get('[data-testid="handovers-log"]').text()
		expect(log).toContain('Ontvangst bevestigd door Daan Veldhuis')
		expect(log).toContain('Klaargezet door Noor de Vries')
	})

	it('names what waits on staff, with a link for each', async () => {
		answer()
		const wrapper = await mountList()
		const waiting = wrapper.get('[data-testid="handovers-waiting"]')
		expect(waiting.text()).toContain(
			'Rotation request from Gemeente Zuiddrecht for SMTP-wachtwoord.',
		)
		expect(waiting.text()).toContain('Waterschap Rijnmonden')
		await wrapper.get('[data-testid="handovers-waiting-rot1"]').trigger('click')
		expect(router.push).toHaveBeenCalledWith({
			name: 'HandoverRotation',
			params: { id: 'rq-18' },
		})
		await wrapper.get('[data-testid="handovers-waiting-exp1"]').trigger('click')
		expect(router.push).toHaveBeenCalledWith({
			name: 'HandoverNew',
			query: { resendOf: 'exp1' },
		})
	})

	it('shows the key figures and the median in hours and minutes', async () => {
		answer()
		const wrapper = await mountList()
		expect(wrapper.get('[data-testid="handovers-median"]').text()).toContain(
			'3 hours and 20 minutes',
		)
		expect(wrapper.get('[data-testid="handovers-figures"]').text()).toContain(
			'23',
		)
		expect(
			wrapper.get('[data-testid="handovers-export"]').attributes('href'),
		).toBe('/apps/keepiq/api/handovers/export')
	})

	it('shows nothing but a note to a user outside the staff groups', async () => {
		answer({ ...CONTEXT, isStaff: false })
		const wrapper = await mountList()
		expect(wrapper.find('[data-testid="handovers-not-staff"]').exists()).toBe(
			true,
		)
		expect(wrapper.find('[data-testid="handovers-table"]').exists()).toBe(false)
		expect(
			axios.get.mock.calls.some(([url]) => url.endsWith('/handovers/items')),
		).toBe(false)
	})

	it('says when handovers are off and still lists them', async () => {
		answer({ ...CONTEXT, enabled: false })
		const wrapper = await mountList()
		expect(wrapper.find('[data-testid="handovers-off"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="handovers-new"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="handovers-table"]').exists()).toBe(true)
	})
})
