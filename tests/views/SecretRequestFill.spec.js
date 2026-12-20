/**
 * SPDX-FileCopyrightText: 2026 Conduction / Keepiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `src/views/SecretRequestFill.vue` — the public
 * recipient-facing fill-in page.
 *
 * @spec openspec/changes/implement-secret-requests/tasks.md#13.2
 */

import axios from '@nextcloud/axios'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../src/crypto/index.js', () => ({
	importPublicKey: vi.fn(async () => 'PUBKEY_HANDLE'),
	rsaEncrypt: vi.fn(async (value) => `ENC(${value})`),
}))

import SecretRequestFill from '../../src/views/SecretRequestFill.vue'

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

describe('SecretRequestFill', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('renders an input per requested field once the token resolves', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				token: 'tok-1',
				status: 'pending',
				requested_fields: ['key', 'login'],
				public_certificate: 'PEM',
			},
		})
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()
		expect(wrapper.find('[data-testid="fill-field-key"]').exists()).toBe(true)
		expect(wrapper.find('[data-testid="fill-field-login"]').exists()).toBe(true)
	})

	it('uses type=password for sensitive field names', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				token: 'tok-1',
				status: 'pending',
				requested_fields: ['password', 'url'],
				public_certificate: 'PEM',
			},
		})
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()
		expect(
			wrapper.find('[data-testid="fill-field-password"]').attributes('type'),
		).toBe('password')
		expect(
			wrapper.find('[data-testid="fill-field-url"]').attributes('type'),
		).toBe('text')
	})

	it('renders the "unavailable" message when the request is locked', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				token: 'tok-1',
				status: 'locked',
				requested_fields: [],
				public_certificate: 'PEM',
			},
		})
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()
		expect(wrapper.find('[data-testid="fill-unavailable"]').text()).toContain(
			'temporarily unavailable',
		)
	})

	it('encrypts on submit and shows the success message', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				token: 'tok-1',
				status: 'pending',
				requested_fields: ['key'],
				public_certificate: 'PEM',
			},
		})
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { status: 'fulfilled' } })
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()
		await wrapper.find('[data-testid="fill-field-key"]').setValue('p4ss')
		await wrapper.find('[data-testid="fill-form"]').trigger('submit.prevent')
		// `flush()` is a SINGLE macrotask tick, and the submit path awaits an
		// async chain before it posts. One tick is not guaranteed to drain it,
		// so this asserted on a call that had not happened yet and failed about
		// once in twenty full-suite runs while passing every time in isolation.
		// waitFor retries until the call lands, and still fails if it never does.
		await flush()
		await vi.waitFor(() => expect(post).toHaveBeenCalled())
		const body = post.mock.calls[0][1]
		expect(body.encryptedFields.key).toBe('ENC(p4ss)')
		expect(wrapper.find('[data-testid="fill-success"]').exists()).toBe(true)
	})

	it('replaces the inputs with a summary that keeps secret values masked', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				token: 'tok-1',
				status: 'pending',
				requested_fields: ['key', 'login'],
				public_certificate: 'PEM',
			},
		})
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { status: 'fulfilled' } })
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()
		await wrapper.find('[data-testid="fill-field-key"]').setValue('p4ss')
		await wrapper.find('[data-testid="fill-field-login"]').setValue('alice')
		await wrapper.find('[data-testid="fill-form"]').trigger('submit.prevent')
		await flush()
		await vi.waitFor(() => expect(post).toHaveBeenCalled())
		await flush()
		expect(wrapper.findAll('input:not([type=hidden])').length).toBe(0)
		expect(wrapper.find('[data-testid="fill-summary-login"]').text()).toBe(
			'alice',
		)
		const key = wrapper.find('[data-testid="fill-summary-key"]').text()
		expect(key).not.toContain('p4ss')
		expect(key).toContain('Hidden')
	})

	// @spec openspec/specs/builtin-type-fields/spec.md#requirement-the-fill-page-shows-the-fields-of-the-requested-type
	// @spec openspec/specs/secret-requests/spec.md#requirement-requestable-fields
	it('asks for key, url and an additional field together and routes each one', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				token: 'tok-1',
				status: 'pending',
				requested_fields: ['key', 'url', 'api-interface-id'],
				public_certificate: 'PEM',
			},
		})
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { status: 'fulfilled' } })
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()

		for (const field of ['key', 'url', 'api-interface-id']) {
			expect(wrapper.find(`[data-testid="fill-field-${field}"]`).exists()).toBe(
				true,
			)
		}
		await wrapper.find('[data-testid="fill-field-key"]').setValue('s3cret')
		await wrapper
			.find('[data-testid="fill-field-url"]')
			.setValue('https://api.example.org')
		await wrapper
			.find('[data-testid="fill-field-api-interface-id"]')
			.setValue('iface-42')
		await wrapper.find('[data-testid="fill-form"]').trigger('submit.prevent')
		await flush()
		await vi.waitFor(() => expect(post).toHaveBeenCalled())

		const body = post.mock.calls[0][1]
		expect(body.encryptedFields.key).toBe('ENC(s3cret)')
		expect(body.plainFields).toEqual({ url: 'https://api.example.org' })
		expect(body.encryptedFields.additionalFields).toBe(
			'ENC({"api-interface-id":"iface-42"})',
		)
		expect(JSON.stringify(body.plainFields)).not.toContain('iface-42')
		expect(JSON.stringify(body.encryptedFields)).not.toContain(
			'"url":"https://api.example.org"',
		)
	})

	it('asks for a certificate in text areas that keep its lines', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: {
				token: 'tok-1',
				status: 'pending',
				requested_fields: ['key', 'Private key', 'Passphrase'],
				secret_type: 'certificate',
				// What the dialog sent before the private key was hidden: the
				// type still masks it.
				field_schemas: { 'Private key': { type: 'string', format: 'text' } },
				public_certificate: 'PEM',
			},
		})
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { status: 'fulfilled' } })
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()

		const certificate = wrapper.find('[data-testid="fill-field-key"]')
		expect(certificate.element.tagName).toBe('TEXTAREA')
		expect(certificate.element.closest('label').textContent).toContain(
			'Certificate',
		)
		expect(
			wrapper.find('[data-testid="fill-field-Private key"]').element.tagName,
		).toBe('TEXTAREA')
		expect(
			wrapper.find('[data-testid="fill-field-Passphrase"]').attributes('type'),
		).toBe('password')

		const pem = '-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----'
		await certificate.setValue(pem)
		const privateKey = wrapper.find('[data-testid="fill-field-Private key"]')
		expect(privateKey.element.closest('label').textContent).toContain(
			'Private key',
		)
		const keyPem = '-----BEGIN PRIVATE KEY-----\nKEY\n-----END PRIVATE KEY-----'
		await privateKey.setValue(keyPem)
		await wrapper.find('[data-testid="fill-field-Passphrase"]').setValue('pw')
		await wrapper.find('[data-testid="fill-form"]').trigger('submit.prevent')
		await flush()
		await vi.waitFor(() => expect(post).toHaveBeenCalled())
		await flush()
		// Both PEM blocks reach the requester with their line breaks.
		const body = post.mock.calls[0][1]
		expect(body.encryptedFields.key).toBe(`ENC(${pem})`)
		const blob = JSON.parse(
			body.encryptedFields.additionalFields.replace(/^ENC\((.*)\)$/s, '$1'),
		)
		expect(blob['Private key']).toBe(keyPem)

		// The certificate is public and shown with its lines; the key is not.
		expect(wrapper.find('[data-testid="fill-summary-key"]').text()).toBe(pem)
		const key = wrapper.find('[data-testid="fill-summary-Private key"]').text()
		expect(key).not.toContain('KEY')
		expect(key).toContain('Hidden')
	})

	it('renders the load-error block when the token resolution rejects', async () => {
		vi.spyOn(axios, 'get').mockRejectedValue({
			response: { data: { message: 'not found' } },
		})
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()
		expect(wrapper.find('[data-testid="fill-load-error"]').text()).toContain(
			'not found',
		)
	})
	it('shows the translatable message for the reason, not the server English', async () => {
		// Measured in a browser on 2026-08-19: a real expired link rendered
		// "Request has expired" — the PHP exception string. The translated
		// "This request has expired." existed in this component and was
		// unreachable, because the client had only prose to switch on. The
		// server now sends a `reason`, and this asserts the recipient reads
		// the translated sentence rather than the server's.
		vi.spyOn(axios, 'get').mockRejectedValue({
			response: {
				data: { message: 'Request has expired', reason: 'expired' },
			},
		})
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()

		const text = wrapper.find('[data-testid="fill-load-error"]').text()
		expect(text).toContain('This request has expired.')
		expect(text).not.toContain('Request has expired"')
	})

	it('says a request on a revoked suite is no longer available', async () => {
		// #809 review: a request sealed to a revoked suite is refused with
		// reason `unavailable`, and the page must say so in the recipient's
		// language rather than show the server's English.
		vi.spyOn(axios, 'get').mockRejectedValue({
			response: {
				data: {
					message: 'Request is no longer available',
					reason: 'unavailable',
				},
			},
		})
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()

		const text = wrapper.find('[data-testid="fill-load-error"]').text()
		expect(text).toContain('This request is no longer available.')
	})

	it('falls back to the server message when the reason is unknown', async () => {
		// An older server, or a failure the server could not classify. An
		// untranslated sentence beats a blank page, so the fallback must survive.
		vi.spyOn(axios, 'get').mockRejectedValue({
			response: {
				data: {
					message: 'Something specific went wrong',
					reason: 'unknown',
				},
			},
		})
		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()

		expect(wrapper.find('[data-testid="fill-load-error"]').text()).toContain(
			'Something specific went wrong',
		)
	})

	it('refuses to run outside a secure context, with a reason a stranger can act on', async () => {
		// Reproduces what Robert hit: crypto.subtle is undefined on plain http, so
		// the page used to die on importKey with "Cannot read properties of
		// undefined" — meaningless to an external recipient.
		const realSecure = window.isSecureContext
		Object.defineProperty(window, 'isSecureContext', {
			value: false,
			configurable: true,
		})

		const wrapper = mount(SecretRequestFill, { propsData: { token: 'tok-1' } })
		await flush()

		expect(wrapper.find('[data-testid="fill-insecure-context"]').exists()).toBe(
			true,
		)
		expect(wrapper.text()).toContain('https://')
		// And the form must not be offered: submitting it could not work.
		expect(wrapper.findAll('input:not([type=hidden])').length).toBe(0)

		Object.defineProperty(window, 'isSecureContext', {
			value: realSecure,
			configurable: true,
		})
	})
})
