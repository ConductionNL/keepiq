/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The password policy note (shown only while the value breaks the policy) and
 * the crossed-out link icon that heads a public page's "not available" state.
 *
 * @spec openspec/specs/secret-requests/spec.md#requirement-fill-in-via-link
 */

import { NcNoteCard } from '@nextcloud/vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import LinkUnavailableIcon from '../../src/components/LinkUnavailableIcon.vue'
import PolicyBlockedNote from '../../src/components/PolicyBlockedNote.vue'

describe('PolicyBlockedNote', () => {
	it('shows nothing while the value meets the policy', () => {
		const wrapper = mount(PolicyBlockedNote, {
			props: { verdict: { compliant: true, reason: '' } },
		})

		expect(wrapper.find('[data-testid="policy-blocked"]').exists()).toBe(false)
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
	})

	it('shows the policy reason as a warning while the value breaks it', () => {
		const wrapper = mount(PolicyBlockedNote, {
			props: {
				verdict: { compliant: false, reason: 'Use at least 12 characters.' },
			},
		})

		const note = wrapper.findComponent(NcNoteCard)
		expect(note.props('type')).toBe('warning')
		expect(note.attributes('data-testid')).toBe('policy-blocked')
		expect(note.text()).toBe('Use at least 12 characters.')
	})

	it('follows the verdict when it changes', async () => {
		const wrapper = mount(PolicyBlockedNote, {
			props: { verdict: { compliant: false, reason: 'Too short.' } },
		})
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(true)

		await wrapper.setProps({ verdict: { compliant: true, reason: '' } })

		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
	})
})

describe('LinkUnavailableIcon', () => {
	it('draws the icon inside its circle', () => {
		const wrapper = mount(LinkUnavailableIcon)

		expect(wrapper.classes()).toContain('link-unavailable-icon')
		expect(wrapper.find('svg').exists()).toBe(true)
	})
})
