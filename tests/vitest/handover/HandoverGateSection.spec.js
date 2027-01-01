// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The admin gate of client handovers: staff groups and trust floor, evidence
 * per gate item, the acceptance, a refused switch that names the open items,
 * and switching off.
 *
 * @spec openspec/changes/handover-hardening/specs/handover-hardening/spec.md#requirement-handovers-stay-off-until-the-release-gate-has-evidence-req-hhd-001
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import HandoverGateSection from '../../../src/components/settings/HandoverGateSection.vue'

const ITEMS = [
	'threat_model_reviewed',
	'csp_evidence',
	'key_handling_tests',
	'rate_limits',
	'audit_reconciliation',
	'retention_statement',
	'log_scan',
	'external_review',
	'penetration_test',
]

/**
 * A gate answer.
 *
 * @param {object} extra Overrides.
 * @return {object}
 */
function gate(extra = {}) {
	return {
		enabled: false,
		staffGroups: ['handover-staff'],
		minTrust: 'substantial',
		items: ITEMS.map((id) => ({
			id,
			evidence:
				id === 'penetration_test'
					? null
					: {
							link: 'https://docs.example/' + id,
							note: 'ok',
							recordedBy: 'admin',
							recordedAt: '2026-12-12T10:00:00+00:00',
						},
		})),
		acceptance: null,
		openItems: ['penetration_test', 'acceptance'],
		...extra,
	}
}

const stubs = { CnSettingsSection: { template: '<section><slot /></section>' } }

/**
 * Mount the section.
 *
 * @param {object} answer The first gate answer.
 * @return {Promise<object>}
 */
async function mountSection(answer = gate()) {
	vi.spyOn(axios, 'get').mockResolvedValue({ data: answer })
	const wrapper = mount(HandoverGateSection, { global: { stubs } })
	await flushPromises()
	return wrapper
}

describe('HandoverGateSection', () => {
	beforeEach(() => {
		vi.restoreAllMocks()
		vi.clearAllMocks()
	})

	it('lists every gate item with its evidence or none', async () => {
		const wrapper = await mountSection()
		expect(axios.get).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-gate',
		)
		expect(wrapper.findAll('[data-testid^="handover-gate-item-"]')).toHaveLength(
			9,
		)
		expect(
			wrapper.get('[data-testid="handover-gate-item-csp_evidence"]').text(),
		).toContain('https://docs.example/csp_evidence')
		expect(
			wrapper.get('[data-testid="handover-gate-item-csp_evidence"]').text(),
		).toContain('Recorded by admin')
		expect(
			wrapper
				.get('[data-testid="handover-gate-item-penetration_test"]')
				.text(),
		).toContain('No evidence yet')
	})

	it('names the open items when switching on is refused', async () => {
		const wrapper = await mountSection()
		vi.spyOn(axios, 'post').mockRejectedValue({
			response: {
				status: 409,
				data: {
					message: 'The release gate is not complete',
					check: 'gate',
					openItems: ['penetration_test', 'acceptance'],
				},
			},
		})
		await wrapper.get('[data-testid="handover-gate-enable"]').trigger('click')
		await flushPromises()
		expect(axios.post).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-gate/enable',
		)
		expect(wrapper.get('[data-testid="handover-gate-error"]').text()).toContain(
			'The release gate is not complete',
		)
		const open = wrapper.get('[data-testid="handover-gate-open-items"]').text()
		expect(open).toContain('Penetration test')
		expect(open).toContain('Acceptance of the gate')
		expect(wrapper.get('[data-testid="handover-gate-switch"]').text()).toContain(
			'Client handovers are off.',
		)
	})

	it('switches off at any time', async () => {
		const wrapper = await mountSection(gate({ enabled: true, openItems: [] }))
		vi.spyOn(axios, 'post').mockResolvedValue({ data: gate({ enabled: false }) })
		await wrapper.get('[data-testid="handover-gate-disable"]').trigger('click')
		await flushPromises()
		expect(axios.post).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-gate/disable',
		)
		expect(wrapper.get('[data-testid="handover-gate-switch"]').text()).toContain(
			'Client handovers are off.',
		)
	})

	it('saves the staff groups and offers only substantial or high', async () => {
		const wrapper = await mountSection()
		const options = wrapper
			.findAll('[data-testid="handover-gate-trust"] option')
			.map((option) => option.element.value)
		expect(options).toEqual(['substantial', 'high'])
		vi.spyOn(axios, 'put').mockResolvedValue({
			data: gate({
				staffGroups: ['handover-staff', 'support'],
				minTrust: 'high',
			}),
		})
		await wrapper
			.get('[data-testid="handover-gate-groups"]')
			.setValue('handover-staff, support, ')
		await wrapper.get('[data-testid="handover-gate-trust"]').setValue('high')
		await wrapper.get('[data-testid="handover-gate-save"]').trigger('click')
		await flushPromises()
		expect(axios.put).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-gate',
			{ staffGroups: ['handover-staff', 'support'], minTrust: 'high' },
		)
	})

	it('records and clears evidence', async () => {
		const wrapper = await mountSection()
		vi.spyOn(axios, 'post').mockResolvedValue({
			data: gate({ openItems: ['acceptance'] }),
		})
		await wrapper
			.get('[data-testid="handover-gate-add-penetration_test"]')
			.trigger('click')
		await wrapper
			.get('[data-testid="handover-gate-link-penetration_test"]')
			.setValue('https://docs.example/pentest-2026.pdf')
		await wrapper
			.get('[data-testid="handover-gate-note-penetration_test"]')
			.setValue('Two findings fixed')
		await wrapper
			.get('[data-testid="handover-gate-record-penetration_test"]')
			.trigger('click')
		await flushPromises()
		expect(axios.post).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-gate/evidence',
			{
				item: 'penetration_test',
				link: 'https://docs.example/pentest-2026.pdf',
				note: 'Two findings fixed',
			},
		)

		vi.spyOn(axios, 'delete').mockResolvedValue({ data: gate() })
		await wrapper
			.get('[data-testid="handover-gate-clear-csp_evidence"]')
			.trigger('click')
		await flushPromises()
		expect(axios.delete).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-gate/evidence/csp_evidence',
		)
	})

	it('records the acceptance with who and the statement', async () => {
		const wrapper = await mountSection()
		const accepted = {
			acceptedBy: 'Ruben',
			statement:
				'Accepted, finding 3 accepted because it needs server access.',
			recordedBy: 'admin',
			recordedAt: '2026-12-12T12:00:00+00:00',
		}
		vi.spyOn(axios, 'post').mockResolvedValue({
			data: gate({ acceptance: accepted }),
		})
		await wrapper
			.get('[data-testid="handover-gate-accepted-by"]')
			.setValue('Ruben')
		await wrapper
			.get('[data-testid="handover-gate-statement"]')
			.setValue(accepted.statement)
		await wrapper.get('[data-testid="handover-gate-accept"]').trigger('click')
		await flushPromises()
		expect(axios.post).toHaveBeenCalledWith(
			'/apps/keepiq/api/admin/handover-gate/acceptance',
			{ acceptedBy: 'Ruben', statement: accepted.statement },
		)
		expect(
			wrapper.get('[data-testid="handover-gate-acceptance"]').text(),
		).toContain('Accepted by Ruben')
	})
})
