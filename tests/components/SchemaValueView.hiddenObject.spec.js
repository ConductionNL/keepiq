/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for a hidden custom field of type `object` in
 * `src/components/SchemaValueView.vue` (a service-account JSON): it shows as
 * dots with Reveal and Copy, and only after Reveal opens in the read-only JSON
 * viewer. The guard (re-prompt) is awaited before it reveals.
 *
 * @spec openspec/specs/vault-custom-fields/spec.md#requirement-any-custom-field-can-be-hidden
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SchemaValueView from '../../src/components/SchemaValueView.vue'

const SERVICE_ACCOUNT = '{"type":"service_account","project_id":"demo"}'

const stubs = {
	CnJsonViewer: {
		name: 'CnJsonViewer',
		props: ['value', 'readOnly', 'height'],
		template: '<pre class="json-viewer-stub">{{ value }}</pre>',
	},
	CopyButton: {
		name: 'CopyButton',
		props: ['value', 'guard'],
		template: '<button class="copy-stub" />',
	},
}

/**
 * Mount the view over a hidden object field.
 *
 * @param {object} props Extra props, such as a guard.
 * @return {object} The wrapper.
 */
function mountHiddenObject(props = {}) {
	return mount(SchemaValueView, {
		props: {
			value: SERVICE_ACCOUNT,
			label: 'Service account',
			schema: { type: 'object', hidden: true },
			...props,
		},
		global: { stubs },
	})
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

describe('SchemaValueView hidden object', () => {
	it('shows dots with Reveal and Copy, and no JSON', () => {
		const wrapper = mountHiddenObject()

		expect(wrapper.find('.schema-value-view__masked').text()).toBe('••••••••••')
		expect(wrapper.find('button[aria-label="Show"]').exists()).toBe(true)
		expect(wrapper.findComponent({ name: 'CopyButton' }).props('value')).toBe(
			SERVICE_ACCOUNT,
		)
		expect(wrapper.findComponent({ name: 'CnJsonViewer' }).exists()).toBe(false)
		expect(wrapper.html()).not.toContain('service_account')
	})

	it('opens the value in the read-only JSON viewer after Reveal, and hides it again', async () => {
		const wrapper = mountHiddenObject()

		await wrapper.find('button[aria-label="Show"]').trigger('click')
		await flush()

		const viewer = wrapper.findComponent({ name: 'CnJsonViewer' })
		expect(viewer.exists()).toBe(true)
		expect(viewer.props('readOnly')).toBe(true)
		expect(viewer.props('value')).toBe(SERVICE_ACCOUNT)
		expect(wrapper.find('.schema-value-view__masked').exists()).toBe(false)

		await wrapper.find('button[aria-label="Hide"]').trigger('click')
		await flush()
		expect(wrapper.findComponent({ name: 'CnJsonViewer' }).exists()).toBe(false)
	})

	it('awaits the guard before it reveals, and stays masked when the guard refuses', async () => {
		const guard = vi.fn().mockRejectedValue(new Error('cancelled'))
		const wrapper = mountHiddenObject({ guard })

		await wrapper.find('button[aria-label="Show"]').trigger('click')
		await flush()

		expect(guard).toHaveBeenCalledTimes(1)
		expect(wrapper.findComponent({ name: 'CnJsonViewer' }).exists()).toBe(false)
		expect(wrapper.find('.schema-value-view__masked').exists()).toBe(true)
	})
})
