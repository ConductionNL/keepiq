/**
 * SecretReveal: the once-shown secret (boards CnKqLinkReveal, Components
 * block 17): copy, countdown, hide and confirm (task 2.2).
 *
 * @spec openspec/changes/keepiq-share-recipient/tasks.md#task-2.2
 */
import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SecretReveal from '../../src/components/SecretReveal.vue'

const FIELDS = [
	{
		id: 'user',
		label: 'Username',
		value: 'svc-zaken',
		secret: false,
		testid: 'f-user',
	},
	{
		id: 'key',
		label: 'API key',
		value: 'sk-live-123',
		secret: true,
		testid: 'f-key',
	},
]

function mountIt(props = {}) {
	return mount(SecretReveal, {
		props: {
			fields: FIELDS,
			shownAt: new Date(2026, 11, 15, 9, 48, 12),
			...props,
		},
	})
}

describe('SecretReveal', () => {
	beforeEach(() => vi.useFakeTimers())
	afterEach(() => vi.useRealTimers())

	it('draws each field with a copy button and masks the secret ones until shown', async () => {
		const wrapper = mountIt()
		expect(wrapper.find('[data-testid="f-user"]').text()).toBe('svc-zaken')
		expect(wrapper.find('[data-testid="f-key"]').text()).not.toContain(
			'sk-live-123',
		)
		expect(
			wrapper.findAll('[data-testid="link-share-field-key"] button').length,
		).toBe(2)
		await wrapper.find('[data-testid="link-share-toggle-key"]').trigger('click')
		expect(wrapper.find('[data-testid="f-key"]').text()).toBe('sk-live-123')
	})

	it('counts down from 60 seconds and then hides the values for good', async () => {
		const wrapper = mountIt()
		expect(wrapper.find('[data-testid="secret-reveal-timer"]').text()).toContain(
			'1:00',
		)
		vi.advanceTimersByTime(18000)
		await wrapper.vm.$nextTick()
		expect(wrapper.find('[data-testid="secret-reveal-timer"]').text()).toContain(
			'0:42',
		)
		vi.advanceTimersByTime(42000)
		await wrapper.vm.$nextTick()
		expect(wrapper.find('[data-testid="secret-reveal-timer"]').exists()).toBe(
			false,
		)
		expect(wrapper.find('[data-testid="secret-reveal-hidden"]').exists()).toBe(
			true,
		)
		expect(wrapper.text()).not.toContain('svc-zaken')
		expect(wrapper.text()).not.toContain('sk-live-123')
		expect(wrapper.emitted('hidden')).toHaveLength(1)
	})

	it('asks to change the password at first sign-in only for an environment login', async () => {
		const plain = mountIt()
		expect(plain.find('[data-testid="secret-reveal-advice"]').exists()).toBe(
			false,
		)
		const login = mountIt({ itemType: 'environment-login' })
		expect(login.find('[data-testid="secret-reveal-advice"]').text()).toBe(
			'Change this password when you first sign in.',
		)
		await login.find('[data-testid="secret-reveal-hide"]').trigger('click')
		expect(login.find('[data-testid="secret-reveal-advice"]').exists()).toBe(
			false,
		)
	})

	it('hides at once with Hide now, and the confirmation stays', async () => {
		const wrapper = mountIt()
		await wrapper.find('[data-testid="secret-reveal-hide"]').trigger('click')
		expect(wrapper.find('[data-testid="link-share-field-key"]').exists()).toBe(
			false,
		)
		expect(wrapper.find('[data-testid="secret-reveal-hide"]').exists()).toBe(
			false,
		)
		expect(wrapper.find('[data-testid="link-share-saved"]').exists()).toBe(true)
	})

	it('confirms only after the reader ticks that it is saved', async () => {
		const wrapper = mountIt()
		const saved = wrapper.find('[data-testid="link-share-saved"]')
		expect(saved.attributes('disabled')).toBeDefined()
		wrapper.vm.onSaved()
		expect(wrapper.emitted('saved')).toBeUndefined()
		await wrapper
			.find('[data-testid="secret-reveal-confirm-box"]')
			.setValue(true)
		expect(
			wrapper.find('[data-testid="link-share-saved"]').attributes('disabled'),
		).toBeUndefined()
		await wrapper.find('[data-testid="link-share-saved"]').trigger('click')
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})
})
