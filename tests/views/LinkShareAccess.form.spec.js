/**
 * SPDX-FileCopyrightText: 2026 Conduction / Keepiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for the form wiring of `src/views/LinkShareAccess.vue`: the
 * password typed into the field is what the snapshot is decrypted with when
 * the form is submitted, an empty password submits nothing, a URL without a
 * token asks for nothing, and a load failure without a server message shows
 * the generic not-available text.
 *
 * @spec openspec/specs/link-sharing/spec.md#requirement-access-via-link
 * @spec openspec/specs/link-sharing/spec.md#requirement-kdf-for-snapshot-encryption
 */

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import LinkShareAccess from '../../src/views/LinkShareAccess.vue'
import { useLinkShareStore } from '../../src/store/modules/linkShare.js'

const SHARE = {
	encryptedSecretSnapshot: 'CT',
	argon2idSalt: 'SALT',
	usageLimit: 1,
	usageCount: 0,
}

/**
 * Point the page's URL at the given path.
 *
 * @param {string} pathname The path.
 * @return {void}
 */
function atPath(pathname) {
	Object.defineProperty(window, 'location', {
		value: { pathname },
		writable: true,
	})
}

describe('LinkShareAccess form wiring', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
		atPath('/share/link/tok%20one')
		store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockResolvedValue(SHARE)
		store.decryptPublicSnapshot = vi.fn().mockResolvedValue({ name: 'Mail' })
		store.confirmPublicLinkShare = vi.fn().mockResolvedValue(undefined)
	})

	it('decrypts with the typed password when the form is submitted', async () => {
		const wrapper = mount(LinkShareAccess)
		await flushPromises()
		expect(store.fetchPublicLinkShare).toHaveBeenCalledWith('tok one')

		await wrapper.find('[data-testid="link-share-password"]').setValue('s3cret')
		await wrapper.find('[data-testid="link-share-form"]').trigger('submit')
		await flushPromises()

		expect(store.decryptPublicSnapshot).toHaveBeenCalledWith(SHARE, 's3cret')
		expect(store.confirmPublicLinkShare).not.toHaveBeenCalled()
		expect(wrapper.vm.snapshot).toEqual({ name: 'Mail' })
	})

	it('submits nothing while the password is empty', async () => {
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		await wrapper.find('[data-testid="link-share-form"]').trigger('submit')
		await flushPromises()

		expect(store.decryptPublicSnapshot).not.toHaveBeenCalled()
		expect(wrapper.vm.busy).toBe(false)
	})

	it('submits nothing while an unlock is already running', async () => {
		const wrapper = mount(LinkShareAccess)
		await flushPromises()
		wrapper.vm.password = 'pw'
		wrapper.vm.busy = true

		await wrapper.vm.onUnlock()

		expect(store.decryptPublicSnapshot).not.toHaveBeenCalled()
	})

	it('asks for no share when the URL carries no token', async () => {
		atPath('/somewhere/else')
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		expect(wrapper.vm.token).toBe('')
		expect(store.fetchPublicLinkShare).not.toHaveBeenCalled()
		expect(wrapper.vm.loadError).toBe('No share token in the URL.')
	})

	it('shows the generic not-available text when the failure carries no message', async () => {
		store.fetchPublicLinkShare = vi.fn().mockRejectedValue(new Error('network'))
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		expect(wrapper.vm.share).toBeNull()
		expect(wrapper.vm.loadError).toBe(
			'This share is not available. It may have expired or been used up.',
		)
		expect(wrapper.find('[data-testid="link-share-form"]').exists()).toBe(false)
	})

	// REQ-KSR-003: a wrong passphrase says how many more times the link opens.
	it.each([
		[
			3,
			'Invalid password. Please try again. You can open this link %n more times.',
		],
		[
			1,
			'Invalid password. Please try again. You can open this link %n more time.',
		],
		[0, 'Invalid password. Please try again.'],
		[undefined, 'Invalid password. Please try again.'],
	])(
		'after a wrong passphrase with %s openings left says %s',
		async (attemptsLeft, message) => {
			store.fetchPublicLinkShare = vi
				.fn()
				.mockResolvedValue({ ...SHARE, attemptsLeft })
			store.decryptPublicSnapshot = vi
				.fn()
				.mockRejectedValue(new Error('bad tag'))
			const wrapper = mount(LinkShareAccess)
			await flushPromises()

			await wrapper
				.find('[data-testid="link-share-password"]')
				.setValue('wrong')
			await wrapper.find('[data-testid="link-share-form"]').trigger('submit')
			await flushPromises()

			expect(
				wrapper.find('[data-testid="link-share-unlock-error"]').text(),
			).toBe(message)
			expect(store.confirmPublicLinkShare).not.toHaveBeenCalled()
			expect(wrapper.vm.snapshot).toBeNull()
		},
	)

	// REQ-KSR-002: who sent what, before the passphrase; never a value.
	it('shows who sent what above the passphrase field', async () => {
		store.fetchPublicLinkShareAbout = vi.fn().mockResolvedValue({
			senderName: 'Noor de Vries',
			label: 'API-sleutel OpenRegister',
			typeName: 'API key',
			recipientName: 'Fatima el Idrissi',
			environment: 'zuiddrecht.conduction.cloud',
			note: 'Voor de koppeling met het zaaksysteem.',
			expiresAt: '2026-12-19T17:00:00+01:00',
		})
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		expect(store.fetchPublicLinkShareAbout).toHaveBeenCalledWith('tok one')
		const about = wrapper.find('[data-testid="link-share-about"]')
		expect(about.find('[data-testid="link-share-about-label"]').text()).toBe(
			'API-sleutel OpenRegister',
		)
		expect(about.find('[data-testid="link-share-about-type"]').text()).toBe(
			'API key',
		)
		expect(about.find('[data-testid="link-share-about-sender"]').text()).toBe(
			'From {name}',
		)
		expect(about.find('[data-testid="link-share-about-for"]').text()).toBe(
			'For {name}, environment {environment}',
		)
		expect(about.find('[data-testid="link-share-about-note"]').text()).toBe(
			'Voor de koppeling met het zaaksysteem.',
		)
		// Board CnKqLinkOpen: the expiry is in the form card's footer, not in
		// the who-sent-what block.
		expect(about.find('[data-testid="link-share-about-expires"]').exists()).toBe(
			false,
		)
		expect(
			wrapper
				.find('[data-testid="link-share-form-footer"]')
				.find('[data-testid="link-share-about-expires"]')
				.exists(),
		).toBe(true)
		expect(wrapper.find('[data-testid="link-share-password"]').exists()).toBe(
			true,
		)
	})

	// Board CnKqLinkOpen: the note is a card with the sender's initials and
	// since when the share is ready (task 2.1).
	it('shows the note as a card with initials and a ready line', async () => {
		store.fetchPublicLinkShareAbout = vi.fn().mockResolvedValue({
			senderName: 'Noor de Vries',
			note: 'Bel me als het niet lukt.',
			createdAt: '2026-12-15T09:12:00+01:00',
		})
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		const card = wrapper.find('[data-testid="link-share-about-note-card"]')
		expect(card.exists()).toBe(true)
		expect(card.find('[data-testid="link-share-about-initials"]').text()).toBe(
			'NV',
		)
		expect(card.find('[data-testid="link-share-about-note"]').text()).toBe(
			'Bel me als het niet lukt.',
		)
		expect(card.find('[data-testid="link-share-about-ready"]').text()).toBe(
			'Ready since {date}',
		)
	})

	it('takes a recipient who did not expect the link to the help card', async () => {
		store.fetchPublicLinkShareAbout = vi.fn().mockResolvedValue({
			senderName: 'Noor de Vries',
		})
		const wrapper = mount(LinkShareAccess, { attachTo: document.body })
		await flushPromises()

		const help = wrapper.find('[data-testid="link-share-help-card"]')
		help.element.scrollIntoView = vi.fn()
		await wrapper
			.find('[data-testid="link-share-not-expected"]')
			.trigger('click')

		expect(help.element.scrollIntoView).toHaveBeenCalled()
		expect(document.activeElement).toBe(help.element)
		wrapper.unmount()
	})

	it('leaves out the initials and the ready line when the answer has neither', async () => {
		store.fetchPublicLinkShareAbout = vi.fn().mockResolvedValue({
			note: 'Een notitie.',
		})
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		const card = wrapper.find('[data-testid="link-share-about-note-card"]')
		expect(card.exists()).toBe(true)
		expect(card.find('[data-testid="link-share-about-initials"]').exists()).toBe(
			false,
		)
		expect(card.find('[data-testid="link-share-about-ready"]').exists()).toBe(
			false,
		)
	})

	// Serving the share counts a use; on a one-use link the share is gone
	// after it is served, so who sent what has to be read first.
	it('reads who sent what before the share is served', async () => {
		const calls = []
		let releaseAbout
		store.fetchPublicLinkShareAbout = vi.fn(() => {
			calls.push('about')
			return new Promise((resolve) => {
				releaseAbout = () => resolve({ senderName: 'Noor de Vries' })
			})
		})
		store.fetchPublicLinkShare = vi.fn(() => {
			calls.push('share')
			return Promise.resolve(SHARE)
		})
		const wrapper = mount(LinkShareAccess)
		await flushPromises()
		expect(calls).toEqual(['about'])

		releaseAbout()
		await flushPromises()
		expect(calls).toEqual(['about', 'share'])
		expect(
			wrapper.find('[data-testid="link-share-about-sender"]').exists(),
		).toBe(true)
	})

	// Board CnKqLinkOpen: on a desktop the read step is two columns.
	it('lays the read step out wide only once it knows who sent what', async () => {
		store.fetchPublicLinkShareAbout = vi
			.fn()
			.mockResolvedValue({ senderName: 'Noor de Vries' })
		const wrapper = mount(LinkShareAccess)
		await flushPromises()
		const root = wrapper.find('[data-testid="link-share-access"]')
		expect(root.classes()).toContain('keepiq-link-share-access--wide')

		wrapper.vm.about = null
		await wrapper.vm.$nextTick()
		expect(root.classes()).not.toContain('keepiq-link-share-access--wide')
	})

	it('keeps the page working when the about answer fails', async () => {
		store.fetchPublicLinkShareAbout = vi.fn().mockRejectedValue(new Error('404'))
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		expect(wrapper.find('[data-testid="link-share-about"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="link-share-password"]').exists()).toBe(
			true,
		)
	})

	// Board CnKqLinkOpen: the band and the trust cards next to the passphrase.
	it('shows the band and the trust cards before the reveal', async () => {
		store.fetchPublicLinkShareAbout = vi
			.fn()
			.mockResolvedValue({ senderName: 'Noor de Vries' })
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		expect(wrapper.find('[data-testid="link-share-band"]').text()).toContain(
			'Secured link',
		)
		const trust = wrapper.find('[data-testid="link-share-trust"]')
		expect(trust.exists()).toBe(true)
		expect(trust.findAll('h3').map((h) => h.text())).toEqual([
			'How it stays safe',
			'How you know this is genuine',
			'Need help?',
		])
		expect(wrapper.vm.origin).toBe(window.location.origin)
		expect(trust.find('[data-testid="link-share-trust-help"]').text()).toContain(
			'Contact {name}.',
		)
	})

	it('names the sender generically in the help card when the about answer has none', async () => {
		store.fetchPublicLinkShareAbout = vi
			.fn()
			.mockResolvedValue({ label: 'API-sleutel' })
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		expect(
			wrapper.find('[data-testid="link-share-trust-help"]').text(),
		).toContain('Contact the sender.')
	})

	it('shows no trust cards when the about answer fails', async () => {
		store.fetchPublicLinkShareAbout = vi.fn().mockRejectedValue(new Error('404'))
		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		expect(wrapper.find('[data-testid="link-share-trust"]').exists()).toBe(false)
	})
})
