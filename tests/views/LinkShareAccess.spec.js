/**
 * SPDX-FileCopyrightText: 2026 Conduction / Keepiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `src/views/LinkShareAccess.vue` — the public
 * (no-auth) recipient-facing page that drives the two-phase link-share
 * access protocol.
 *
 * What this spec locks:
 *  - On mount the view reads the token from the URL path (the
 *    `$route.params.token` shape from the manifest router is mirrored
 *    by a path regex fallback so the spec can drive the page without
 *    spinning up a vue-router).
 *  - Phase 1 — calls `useLinkShareStore.fetchPublicLinkShare(token)`
 *    and surfaces the ciphertext-bearing payload as `share`.
 *  - On unlock — delegates to `decryptPublicSnapshot(share, password)`,
 *    stores the decrypted snapshot, and POSTs Phase 2 via
 *    `confirmPublicLinkShare(token)`.
 *  - A failed decrypt is retried against the blob already fetched: the
 *    server counts the use and the attempt when it serves the blob.
 *  - A load failure surfaces a 404-style "not available" message via
 *    `loadError` (the controller emits 404 for not-found / expired /
 *    used-up so this is the recipient-side terminal state).
 *
 * @spec openspec/changes/implement-link-sharing/tasks.md#task-13.3
 * @spec openspec/changes/implement-link-sharing/tasks.md#task-8.1
 */

import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

// @vue/test-utils v1 (Vue 2) does not export flushPromises; the
// canonical equivalent is to await an already-resolved promise twice
// to drain the microtask queue and let v-if branches re-render.
async function flushPromises() {
	for (let i = 0; i < 10; i++) {
		await Promise.resolve()
	}
}
import { createPinia, setActivePinia } from 'pinia'
import LinkShareAccess from '../../src/views/LinkShareAccess.vue'
import { useLinkShareStore } from '../../src/store/modules/linkShare.js'

describe('LinkShareAccess', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()

		// Drive the token via the URL path — same shape as the
		// manifest-mounted route /share/link/:token. jsdom defaults to
		// http://localhost/ so the regex needs the explicit path.
		const url = new URL('http://localhost/share/link/tok-abc')
		Object.defineProperty(window, 'location', {
			value: { pathname: url.pathname },
			writable: true,
		})
		// Who sent what is read before the share; answer it without a request.
		useLinkShareStore().fetchPublicLinkShareAbout = vi
			.fn()
			.mockResolvedValue(null)
	})

	it('Phase 1: fetches the public share metadata on mount', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockResolvedValue({
			encryptedSecretSnapshot: 'CIPHERTEXT_B64',
			argon2idSalt: 'SALT_B64',
			usageLimit: 1,
			usageCount: 0,
		})

		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		expect(store.fetchPublicLinkShare).toHaveBeenCalledWith('tok-abc')
		expect(wrapper.vm.share).toBeTruthy()
		expect(wrapper.vm.share.encryptedSecretSnapshot).toBe('CIPHERTEXT_B64')
		// Password form is on screen, snapshot is not yet.
		expect(wrapper.find('[data-testid="link-share-form"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="link-share-snapshot"]').exists()).toBe(
			false,
		)
	})

	it('Phase 2: unlocks with the password and POSTs confirm', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockResolvedValue({
			encryptedSecretSnapshot: 'CIPHERTEXT_B64',
			argon2idSalt: 'SALT_B64',
			usageLimit: 1,
			usageCount: 0,
		})
		store.decryptPublicSnapshot = vi.fn().mockResolvedValue({
			name: 'GitHub PAT',
			login: 'git-user',
			url: 'https://github.com',
			key: 'ghp_AAA',
		})
		store.confirmPublicLinkShare = vi.fn().mockResolvedValue({
			usageCount: 1,
			usageLimit: 1,
			remaining: 0,
		})

		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		wrapper.vm.password = 'correct-horse-battery-staple-x'
		await wrapper.vm.onUnlock()
		await flushPromises()

		expect(store.decryptPublicSnapshot).toHaveBeenCalledTimes(1)
		// The confirm waits for "I have saved it" (REQ-KSR-004).
		expect(store.confirmPublicLinkShare).not.toHaveBeenCalled()
		expect(wrapper.vm.snapshot.key).toBe('ghp_AAA')
		// Snapshot view rendered, form gone.
		expect(wrapper.find('[data-testid="link-share-snapshot"]').exists()).toBe(
			true,
		)
		expect(wrapper.find('[data-testid="link-share-form"]').exists()).toBe(false)

		// The snapshot renders as labelled field rows (not a raw <dl>), and the
		// secret value is MASKED until the recipient reveals it.
		expect(
			wrapper.find('[data-testid="link-share-field-name"]').text(),
		).toContain('GitHub PAT')
		expect(
			wrapper.find('[data-testid="link-share-field-login"]').text(),
		).toContain('git-user')
		const value = wrapper.find('[data-testid="link-share-value"]')
		expect(value.text()).not.toContain('ghp_AAA')
		await wrapper.find('[data-testid="link-share-toggle-key"]').trigger('click')
		expect(wrapper.find('[data-testid="link-share-value"]').text()).toContain(
			'ghp_AAA',
		)
	})

	it('renders a card composite as individual labelled rows, sensitive ones masked', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockResolvedValue({
			encryptedSecretSnapshot: 'CIPHERTEXT_B64',
			argon2idSalt: 'SALT_B64',
			usageLimit: 1,
			usageCount: 0,
		})
		store.decryptPublicSnapshot = vi.fn().mockResolvedValue({
			name: 'Corporate card',
			// A card secret stores a JSON composite in `key`
			// (card-identity-items D1/D2) — the raw JSON must never be shown.
			key: JSON.stringify({
				number: '5310750047138122',
				expiry: '12/24',
				cvv: '123',
				pin: '4321',
				cardholder: 'T. Ester',
			}),
			additionalFields: { 'zgw-client-id': 'client-9' },
		})
		store.confirmPublicLinkShare = vi.fn().mockResolvedValue({})

		const wrapper = mount(LinkShareAccess)
		await flushPromises()
		wrapper.vm.password = 'pw'
		await wrapper.vm.onUnlock()
		await flushPromises()

		const snapshot = wrapper.find('[data-testid="link-share-snapshot"]')
		// No raw JSON blob on screen.
		expect(snapshot.text()).not.toContain('{"number"')
		// Sensitive members masked; recognisable metadata visible.
		expect(
			wrapper.find('[data-testid="link-share-field-key-number"]').text(),
		).not.toContain('5310750047138122')
		expect(
			wrapper.find('[data-testid="link-share-field-key-expiry"]').text(),
		).toContain('12/24')
		expect(
			wrapper.find('[data-testid="link-share-field-key-cardholder"]').text(),
		).toContain('T. Ester')
		// Reveal shows the masked member.
		await wrapper
			.find('[data-testid="link-share-toggle-key-number"]')
			.trigger('click')
		expect(
			wrapper.find('[data-testid="link-share-field-key-number"]').text(),
		).toContain('5310750047138122')
		// Additional fields render as rows of their own, masked.
		const extra = wrapper.find(
			'[data-testid="link-share-field-extra-zgw-client-id"]',
		)
		expect(extra.exists()).toBe(true)
		expect(extra.text()).toContain('zgw-client-id')
		expect(extra.text()).not.toContain('client-9')
	})

	it('wrong password: surfaces the error and keeps the fetched blob for a retry', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockResolvedValue({
			encryptedSecretSnapshot: 'CIPHERTEXT_B64',
			argon2idSalt: 'SALT_B64',
			usageLimit: 3,
			usageCount: 1,
		})
		store.decryptPublicSnapshot = vi
			.fn()
			.mockRejectedValue(new Error('OperationError'))
		store.confirmPublicLinkShare = vi.fn()

		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		wrapper.vm.password = 'wrong-password'
		await wrapper.vm.onUnlock()

		expect(wrapper.vm.unlockError).toContain('Invalid password')
		expect(store.confirmPublicLinkShare).not.toHaveBeenCalled()
		// Each fetch is a counted use on the server, so no second fetch.
		expect(store.fetchPublicLinkShare).toHaveBeenCalledTimes(1)
		expect(wrapper.vm.share.encryptedSecretSnapshot).toBe('CIPHERTEXT_B64')
		expect(wrapper.vm.snapshot).toBeNull()
	})

	it('a share used up by this serve still opens when its confirm answers 404', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockResolvedValue({
			encryptedSecretSnapshot: 'CIPHERTEXT_B64',
			argon2idSalt: 'SALT_B64',
			usageLimit: 1,
			usageCount: 1,
		})
		store.decryptPublicSnapshot = vi.fn().mockResolvedValue({ name: 'Secret' })
		store.confirmPublicLinkShare = vi
			.fn()
			.mockRejectedValue({ response: { status: 404 } })

		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		wrapper.vm.password = 'right-password'
		await wrapper.vm.onUnlock()

		expect(wrapper.vm.unlockError).toBe('')
		expect(wrapper.vm.snapshot).toEqual({ name: 'Secret' })
		await wrapper.vm.onSaved()
		expect(store.confirmPublicLinkShare).toHaveBeenCalledTimes(1)
		expect(wrapper.vm.done).not.toBeNull()
	})

	it('404 on load: surfaces the not-available message and does not render the form', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockRejectedValue({
			response: {
				status: 404,
				data: { message: 'Link not found or expired' },
			},
		})

		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		expect(wrapper.vm.loadError).toBe('Link not found or expired')
		expect(wrapper.find('[data-testid="link-share-load-error"]').exists()).toBe(
			true,
		)
		expect(wrapper.find('[data-testid="link-share-form"]').exists()).toBe(false)
	})

	it('404 on load: names every reason a link stops working, never which one', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockRejectedValue({
			response: {
				status: 404,
				data: { message: 'Link not found or expired' },
			},
		})

		const wrapper = mount(LinkShareAccess)
		await flushPromises()

		const reasons = wrapper.findAll('[data-testid="link-share-gone-reasons"] li')
		expect(reasons).toHaveLength(3)
		expect(reasons[0].text()).toContain('Already shown')
		expect(reasons[1].text()).toContain('Expired')
		expect(reasons[2].text()).toContain('Withdrawn')
		expect(wrapper.find('h2').text()).toBe('This link no longer works')
		expect(wrapper.find('[data-testid="link-share-gone-next"]').exists()).toBe(
			true,
		)
	})

	it('I have saved it: the value leaves the page, the done state says when (task 2.3)', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockResolvedValue({
			encryptedSecretSnapshot: 'CIPHERTEXT_B64',
			argon2idSalt: 'SALT_B64',
			usageLimit: 1,
			usageCount: 0,
		})
		store.decryptPublicSnapshot = vi.fn().mockResolvedValue({
			name: 'GitHub PAT',
			key: 'ghp_AAA',
		})
		store.confirmPublicLinkShare = vi.fn().mockResolvedValue({ remaining: 0 })

		const wrapper = mount(LinkShareAccess)
		await flushPromises()
		wrapper.vm.password = 'correct-horse-battery-staple-x'
		await wrapper.vm.onUnlock()
		await flushPromises()

		expect(wrapper.find('[data-testid="link-share-done"]').exists()).toBe(false)
		await wrapper
			.find('[data-testid="secret-reveal-confirm-box"]')
			.setValue(true)
		await wrapper.find('[data-testid="link-share-saved"]').trigger('click')
		await flushPromises()

		expect(wrapper.find('[data-testid="link-share-done"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="link-share-snapshot"]').exists()).toBe(
			false,
		)
		expect(wrapper.find('[data-testid="link-share-form"]').exists()).toBe(false)
		expect(wrapper.html()).not.toContain('ghp_AAA')
		expect(wrapper.vm.snapshot).toBeNull()
		expect(wrapper.vm.password).toBe('')
		expect(wrapper.find('h2').text()).toBe('Saved and confirmed')
		expect(
			wrapper.find('[data-testid="link-share-done-shown"]').text(),
		).not.toBe('')
		expect(
			wrapper.find('[data-testid="link-share-done-confirmed"]').text(),
		).not.toBe('')
		// The confirm goes out once, from "I have saved it" (REQ-KSR-004).
		expect(store.confirmPublicLinkShare).toHaveBeenCalledTimes(1)
		expect(store.confirmPublicLinkShare).toHaveBeenCalledWith('tok-abc')
		await wrapper.vm.onSaved()
		expect(store.confirmPublicLinkShare).toHaveBeenCalledTimes(1)
	})

	it('the steps follow the recipient: read, show, confirm; none on the gone page (task 2.1)', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockResolvedValue({
			encryptedSecretSnapshot: 'CIPHERTEXT_B64',
			argon2idSalt: 'SALT_B64',
			usageLimit: 1,
			usageCount: 0,
		})
		store.decryptPublicSnapshot = vi
			.fn()
			.mockResolvedValue({ name: 'X', key: 'k' })
		store.confirmPublicLinkShare = vi.fn().mockResolvedValue({ remaining: 0 })

		const wrapper = mount(LinkShareAccess)
		await flushPromises()
		const current = () => wrapper.find('[aria-current="step"]')
		expect(current().attributes('data-testid')).toBe('link-share-step-1')
		expect(
			wrapper
				.findAll('[data-testid^="link-share-step-"]')
				.map((s) => s.text().trim()),
		).toEqual(['1 Read', '2 Show', '3 Confirm'])

		wrapper.vm.password = 'pw'
		await wrapper.vm.onUnlock()
		await flushPromises()
		expect(current().attributes('data-testid')).toBe('link-share-step-2')
		expect(
			wrapper.find('[data-testid="link-share-step-1"]').classes(),
		).toContain('keepiq-link-share-access__step--done')

		await wrapper
			.find('[data-testid="secret-reveal-confirm-box"]')
			.setValue(true)
		await wrapper.find('[data-testid="link-share-saved"]').trigger('click')
		await flushPromises()
		expect(current().exists()).toBe(false)
		expect(
			wrapper.findAll('.keepiq-link-share-access__step--done'),
		).toHaveLength(3)
	})

	it('no steps on the gone page', async () => {
		const store = useLinkShareStore()
		store.fetchPublicLinkShare = vi.fn().mockRejectedValue(new Error('404'))
		const wrapper = mount(LinkShareAccess)
		await flushPromises()
		expect(wrapper.find('[data-testid="link-share-steps"]').exists()).toBe(false)
	})
})
