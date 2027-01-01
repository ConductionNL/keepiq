// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A client's rotation request: the deadline from the agreement or none, the
 * three recorded steps with the vault refusal, skipping steps 1 and 2 for an
 * item that expired unseen, the follow-up handover, and decline with a reason.
 *
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-staff-approve-in-three-steps-or-decline-with-a-reason-req-crr-004
 * @spec openspec/changes/client-rotation-request/specs/client-rotation-request/spec.md#requirement-a-request-gets-a-deadline-from-the-clients-agreement-or-none-req-crr-003
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import RotationRequestView from '../../../src/views/handover/RotationRequestView.vue'

const DETAIL = {
	id: 'rq-18',
	reference: 'RV-2026-018',
	itemId: 'item-smtp',
	label: 'SMTP-wachtwoord mail.zuiddrecht.nl',
	clientOrganisationId: 'c-zd',
	clientOrganisationName: 'Gemeente Zuiddrecht',
	environmentLabel: 'zuiddrecht.conduction.cloud',
	requestedByName: 'Fatima el Idrissi',
	reason: 'person_left',
	urgency: 'today',
	state: 'open',
	incident: false,
	createdAt: '2026-12-10T09:41:00+00:00',
	deadlineAt: null,
	agreementLabel: null,
	stepVaultAt: null,
	stepTargetAt: null,
	stepsSkipped: false,
	stepHandoverAt: null,
	declineReason: null,
	note: 'Onze applicatiebeheerder is per 1 december uit dienst.',
	notify: [
		{ subjectRef: 'p-fatima', name: 'Fatima el Idrissi' },
		{ subjectRef: 'p-joris', name: 'Joris Smit' },
	],
	item: {
		id: 'item-smtp',
		type: 'password',
		status: 'rotation_requested',
		statusBefore: 'confirmed',
		secretVersion: 4,
	},
	secret: {
		id: 's-smtp',
		ownerId: 'noor',
		keyUpdatedAt: '2026-11-03T13:50:00+00:00',
		version: 5,
		rotatedSinceRequest: false,
	},
	canSkipSteps: false,
	timeline: [
		{
			event: 'rotation_request.created',
			at: '2026-12-10T09:41:00+00:00',
			actorKind: 'client',
			actorName: 'Fatima el Idrissi',
			text: 'Rotatieverzoek RV-2026-018 van Fatima el Idrissi, reden medewerker vertrokken',
		},
		{
			event: 'handover_item.confirmed',
			at: '2026-11-03T14:35:00+00:00',
			actorKind: 'client',
			actorName: 'Fatima el Idrissi',
			text: 'Ontvangst bevestigd door Fatima el Idrissi',
		},
	],
}

let router

/**
 * Mount the page on a request.
 *
 * @param {object} detail The request detail.
 * @return {Promise<object>}
 */
async function mountPage(detail = DETAIL) {
	vi.spyOn(axios, 'get').mockResolvedValue({ data: detail })
	router = { push: vi.fn() }
	const wrapper = mount(RotationRequestView, {
		props: { id: 'rq-18' },
		global: { mocks: { $route: { params: { id: 'rq-18' } }, $router: router } },
	})
	await flushPromises()
	return wrapper
}

describe('RotationRequestView', () => {
	beforeEach(() => {
		vi.restoreAllMocks()
		vi.clearAllMocks()
	})

	it('shows the request with its reference, reason, note and timeline', async () => {
		const wrapper = await mountPage()
		expect(axios.get).toHaveBeenCalledWith(
			'/apps/keepiq/api/handovers/rotation-requests/rq-18',
		)
		expect(wrapper.get('[data-testid="rotation-reference"]').text()).toBe(
			'RV-2026-018',
		)
		expect(wrapper.get('[data-testid="rotation-request"]').text()).toContain(
			'Someone left',
		)
		expect(wrapper.get('[data-testid="rotation-note"]').text()).toContain(
			'uit dienst',
		)
		expect(wrapper.get('[data-testid="rotation-timeline"]').text()).toContain(
			'Ontvangst bevestigd door Fatima el Idrissi',
		)
	})

	it('says there is no deadline when no agreement answered, and invents none', async () => {
		const wrapper = await mountPage()
		expect(wrapper.find('[data-testid="rotation-no-deadline"]').exists()).toBe(
			true,
		)
	})

	it('shows the deadline of the agreement', async () => {
		const wrapper = await mountPage({
			...DETAIL,
			deadlineAt: '2099-12-10T13:41:00+00:00',
			agreementLabel: 'SLA Plus',
		})
		expect(wrapper.find('[data-testid="rotation-no-deadline"]').exists()).toBe(
			false,
		)
		expect(wrapper.get('[data-testid="rotation-agreement"]').text()).toContain(
			'SLA Plus',
		)
	})

	it('shows the refusal when the vault still holds the old version', async () => {
		vi.spyOn(axios, 'post').mockRejectedValue({
			response: {
				status: 409,
				data: {
					message:
						'The vault still holds version 5. Write a new version first.',
					check: 'vault_step',
				},
			},
		})
		const wrapper = await mountPage()
		await wrapper.get('[data-testid="rotation-vault"]').trigger('click')
		await flushPromises()
		expect(axios.post).toHaveBeenCalledWith(
			'/apps/keepiq/api/handovers/rotation-requests/rq-18/vault',
			{},
		)
		expect(wrapper.get('[data-testid="rotation-error"]').text()).toContain(
			'still holds version 5',
		)
		expect(
			wrapper.get('[data-testid="rotation-statement"]').element.disabled,
		).toBe(true)
	})

	it('records steps 1 and 2 and continues to the prefilled follow-up', async () => {
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValueOnce({
				data: {
					...DETAIL,
					state: 'in_progress',
					stepVaultAt: '2026-12-10T11:00:00+00:00',
					timeline: undefined,
				},
			})
			.mockResolvedValueOnce({
				data: {
					...DETAIL,
					state: 'in_progress',
					stepVaultAt: '2026-12-10T11:00:00+00:00',
					stepTargetAt: '2026-12-10T11:05:00+00:00',
					timeline: undefined,
				},
			})
		const wrapper = await mountPage()
		expect(
			wrapper.get('[data-testid="rotation-handover"]').element.disabled,
		).toBe(true)
		await wrapper.get('[data-testid="rotation-vault"]').trigger('click')
		await flushPromises()
		expect(wrapper.get('[data-testid="rotation-target"]').element.disabled).toBe(
			true,
		)
		await wrapper.get('[data-testid="rotation-statement"]').setValue(true)
		await wrapper.get('[data-testid="rotation-target"]').trigger('click')
		await flushPromises()
		expect(post).toHaveBeenLastCalledWith(
			'/apps/keepiq/api/handovers/rotation-requests/rq-18/target',
			{},
		)
		await wrapper
			.get('[data-testid="rotation-message"]')
			.setValue('Het nieuwe SMTP-wachtwoord staat voor je klaar.')
		await wrapper.get('[data-testid="rotation-handover"]').trigger('click')
		expect(router.push).toHaveBeenCalledWith({
			name: 'HandoverNew',
			query: {
				rotationRequestId: 'rq-18',
				note: 'Het nieuwe SMTP-wachtwoord staat voor je klaar.',
			},
		})
	})

	it('skips steps 1 and 2 for an item that expired unseen', async () => {
		const post = vi.spyOn(axios, 'post').mockResolvedValue({
			data: {
				...DETAIL,
				state: 'in_progress',
				stepsSkipped: true,
				timeline: undefined,
			},
		})
		const wrapper = await mountPage({
			...DETAIL,
			canSkipSteps: true,
			reason: 'viewed_too_late',
		})
		await wrapper.get('[data-testid="rotation-skip"]').trigger('click')
		await flushPromises()
		expect(post).toHaveBeenCalledWith(
			'/apps/keepiq/api/handovers/rotation-requests/rq-18/skip',
			{},
		)
		expect(
			wrapper.get('[data-testid="rotation-handover"]').element.disabled,
		).toBe(false)
	})

	it('offers no skip when the item was seen', async () => {
		const wrapper = await mountPage()
		expect(wrapper.find('[data-testid="rotation-skip"]').exists()).toBe(false)
	})

	it('declines with the reason the client reads', async () => {
		const post = vi.spyOn(axios, 'post').mockResolvedValue({
			data: {
				...DETAIL,
				state: 'declined',
				declineReason: 'Dit wachtwoord beheer je zelf.',
				timeline: undefined,
			},
		})
		const wrapper = await mountPage()
		expect(
			wrapper.get('[data-testid="rotation-decline-submit"]').element.disabled,
		).toBe(true)
		await wrapper
			.get('[data-testid="rotation-decline-reason"]')
			.setValue('Dit wachtwoord beheer je zelf.')
		await wrapper.get('[data-testid="rotation-decline-submit"]').trigger('click')
		await flushPromises()
		expect(post).toHaveBeenCalledWith(
			'/apps/keepiq/api/handovers/rotation-requests/rq-18/decline',
			{ reason: 'Dit wachtwoord beheer je zelf.' },
		)
		expect(wrapper.get('[data-testid="rotation-declined"]').text()).toContain(
			'Dit wachtwoord beheer je zelf.',
		)
		expect(wrapper.find('[data-testid="rotation-steps"]').exists()).toBe(false)
	})
})
