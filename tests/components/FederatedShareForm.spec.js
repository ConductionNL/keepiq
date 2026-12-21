/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The share dialog's option for another organisation (keepiq#789,
 * sharing-federated-recipients task 2.3). It runs the real verifier on real
 * openssl certificates (tests/fixtures/generate-federation-chain.sh): a
 * chain that ends at another root, a certificate that names someone else,
 * or an answer for another account than the one typed is refused, nothing
 * is decrypted or encrypted, and nothing is sent.
 * A verified certificate shows its fingerprint and only ciphertext leaves.
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-a-certificate-from-another-root-is-refused
 */

import axios from '@nextcloud/axios'
import { mount } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import FederatedShareForm from '../../src/components/share/FederatedShareForm.vue'
import SecretShareDialog from '../../src/dialogs/SecretShareDialog.vue'
import { useSecretStore } from '../../src/store/modules/secret.js'
import { echoedCloudId } from '../fixtures/shareSaveServer.js'

// The server declares the release that first stored a login's one-time code and passkeys.
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) =>
		key === 'loginValueFields' ? { since: '0.3.12' } : fallback,
}))

const F = JSON.parse(
	readFileSync(resolve(__dirname, '../fixtures/federation-chain.json'), 'utf8'),
)
const BOB = 'bob@cloud.partner.example'
const PASSWORD = 'correct horse battery staple'

const flush = () => new Promise((resolve) => setTimeout(resolve, 20))

/**
 * Wait until one of the given elements is rendered. The verifier and the
 * RSA encryption are real WebCrypto work, which takes longer than any fixed
 * pause on a busy machine.
 *
 * @param {object} wrapper The mounted form.
 * @param {string[]} testIds The data-testids that end the wait.
 * @return {Promise<void>}
 */
function settled(wrapper, testIds) {
	return vi.waitFor(
		() => {
			if (
				!testIds.some((id) => wrapper.find(`[data-testid="${id}"]`).exists())
			) {
				throw new Error(`none of ${testIds.join(', ')} yet`)
			}
		},
		{ timeout: 15_000, interval: 20 },
	)
}

const stubs = {
	NcButton: {
		props: ['disabled'],
		emits: ['click'],
		template:
			'<button v-bind="$attrs" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
	},
	NcTextField: {
		props: ['modelValue', 'label'],
		emits: ['update:modelValue'],
		template:
			'<input v-bind="$attrs" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
	},
	NcNoteCard: { template: '<div v-bind="$attrs"><slot /></div>' },
}

/**
 * Mount the form; the owner's server answers the lookup with `answer`,
 * echoing the cloud id it was sent unless the answer names one.
 *
 * @param {object} answer The lookup answer, or an axios-style rejection under `reject`.
 * @param {string} [typed] The cloud id the owner types.
 * @return {Promise<{wrapper: object, post: object, fetchSecret: object}>}
 */
async function mountWith(answer, typed = BOB) {
	const post = vi.spyOn(axios, 'post').mockImplementation(async (url, body) => {
		if (url.includes('/federation/recipient-certificate')) {
			if (answer.reject) {
				throw answer.reject
			}
			return { data: { cloudId: echoedCloudId(body.cloudId), ...answer } }
		}
		return {
			data: {
				id: 'fs-1',
				recipientCloudId: body.recipientCloudId,
				status: 'active',
			},
		}
	})
	const fetchSecret = vi.spyOn(useSecretStore(), 'fetchSecret').mockResolvedValue({
		name: 'Supplier portal',
		key: PASSWORD,
		login: 'alice',
		additionalFields: { pin: '1234' },
	})
	const wrapper = mount(FederatedShareForm, {
		props: { secretId: 'src' },
		global: { stubs },
	})
	await wrapper.find('[data-testid="federated-share-cloud-id"]').setValue(typed)
	await wrapper.find('[data-testid="federated-share-check"]').trigger('click')
	await settled(wrapper, ['federated-share-fingerprint', 'federated-share-error'])
	return { wrapper, post, fetchSecret }
}

/**
 * The calls that sent a share (not the lookup).
 *
 * @param {object} post The axios.post spy.
 * @return {Array<Array>}
 */
function shareCalls(post) {
	return post.mock.calls.filter(([url]) => url.includes('/federated-shares'))
}

describe('FederatedShareForm', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('shows the fingerprint of a verified certificate and sends only ciphertext', async () => {
		const { wrapper, post } = await mountWith({
			certificate: F.bob,
			chain: [F.intermediateA, F.rootA],
			partnerRootFingerprint: F.rootAFingerprint,
		})

		expect(post).toHaveBeenCalledWith(
			expect.stringContaining('/federation/recipient-certificate'),
			{ cloudId: BOB },
		)
		const fingerprint = wrapper
			.find('[data-testid="federated-share-fingerprint"]')
			.text()
		expect(fingerprint).toMatch(/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/)

		await wrapper.find('[data-testid="federated-share-submit"]').trigger('click')
		await settled(wrapper, ['federated-share-done', 'federated-share-error'])

		const calls = shareCalls(post)
		expect(calls).toHaveLength(1)
		const [url, body] = calls[0]
		expect(url).toContain('/api/v1/secrets/src/federated-shares')
		expect(body.recipientCloudId).toBe(BOB)
		expect(body.certFingerprint).toBe(
			fingerprint.replaceAll(':', '').toLowerCase(),
		)
		// RSA-OAEP ciphertext for Bob, never the plaintext.
		expect(body.key).toBeTruthy()
		const wire = JSON.stringify(body)
		for (const plain of [PASSWORD, 'alice', '1234']) {
			expect(wire).not.toContain(plain)
		}
		expect(wrapper.find('[data-testid="federated-share-done"]').exists()).toBe(
			true,
		)
	})

	it('refuses a chain that ends at another root and encrypts nothing', async () => {
		const { wrapper, post, fetchSecret } = await mountWith({
			certificate: F.bobOtherRoot,
			chain: [F.intermediateB, F.rootB],
			partnerRootFingerprint: F.rootAFingerprint,
		})

		expect(
			wrapper.find('[data-testid="federated-share-error"]').text(),
		).toContain('could not be verified')
		expect(wrapper.find('[data-testid="federated-share-submit"]').exists()).toBe(
			false,
		)
		expect(fetchSecret).not.toHaveBeenCalled()
		expect(shareCalls(post)).toHaveLength(0)
	})

	it('refuses a certificate that names someone else', async () => {
		const { wrapper, post, fetchSecret } = await mountWith({
			certificate: F.mallory,
			chain: [F.intermediateA, F.rootA],
			partnerRootFingerprint: F.rootAFingerprint,
		})

		expect(
			wrapper.find('[data-testid="federated-share-error"]').text(),
		).toContain('could not be verified')
		expect(fetchSecret).not.toHaveBeenCalled()
		expect(shareCalls(post)).toHaveLength(0)
	})

	it('refuses an answer for another account, though its certificate names it', async () => {
		const { wrapper, post, fetchSecret } = await mountWith({
			cloudId: 'mallory@cloud.partner.example',
			certificate: F.mallory,
			chain: [F.intermediateA, F.rootA],
			partnerRootFingerprint: F.rootAFingerprint,
		})

		expect(
			wrapper.find('[data-testid="federated-share-error"]').text(),
		).toContain('could not be verified')
		expect(wrapper.find('[data-testid="federated-share-submit"]').exists()).toBe(
			false,
		)
		expect(fetchSecret).not.toHaveBeenCalled()
		expect(shareCalls(post)).toHaveLength(0)
	})

	it('refuses a recipient certificate marked as a CA, though it chains and names the account', async () => {
		const { wrapper, post, fetchSecret } = await mountWith(
			{
				certificate: F.leafMarkedCa,
				chain: [F.intermediateA, F.rootA],
				partnerRootFingerprint: F.rootAFingerprint,
			},
			'mallory@cloud.partner.example',
		)

		expect(
			wrapper.find('[data-testid="federated-share-error"]').text(),
		).toContain('could not be verified')
		expect(wrapper.find('[data-testid="federated-share-submit"]').exists()).toBe(
			false,
		)
		expect(fetchSecret).not.toHaveBeenCalled()
		expect(shareCalls(post)).toHaveLength(0)
	})

	it('refuses a cloud id whose remote holds an @', async () => {
		const { wrapper, post, fetchSecret } = await mountWith(
			{
				certificate: F.bobAtRemote,
				chain: [F.intermediateA, F.rootA],
				partnerRootFingerprint: F.rootAFingerprint,
			},
			'bob@hostB:443@cloud.partner.example',
		)

		expect(
			wrapper.find('[data-testid="federated-share-error"]').text(),
		).toContain('could not be verified')
		expect(fetchSecret).not.toHaveBeenCalled()
		expect(shareCalls(post)).toHaveLength(0)
	})

	it('keeps the case of a cloud id path', async () => {
		const { wrapper, post, fetchSecret } = await mountWith(
			{
				cloudId: 'bob@cloud.partner.example/NC',
				certificate: F.bobPath,
				chain: [F.intermediateA, F.rootA],
				partnerRootFingerprint: F.rootAFingerprint,
			},
			'bob@cloud.partner.example/nc',
		)

		expect(
			wrapper.find('[data-testid="federated-share-error"]').text(),
		).toContain('could not be verified')
		expect(fetchSecret).not.toHaveBeenCalled()
		expect(shareCalls(post)).toHaveLength(0)
	})

	it('accepts a cloud id whose user holds an @, as Nextcloud reads it', async () => {
		const { wrapper, post } = await mountWith(
			{
				certificate: F.aliceEmail,
				chain: [F.intermediateA, F.rootA],
				partnerRootFingerprint: F.rootAFingerprint,
			},
			'alice@example.com@Cloud.Partner.example',
		)

		expect(
			wrapper.find('[data-testid="federated-share-fingerprint"]').text(),
		).toMatch(/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/)
		expect(wrapper.find('[data-testid="federated-share-error"]').exists()).toBe(
			false,
		)

		await wrapper.find('[data-testid="federated-share-submit"]').trigger('click')
		await settled(wrapper, ['federated-share-done', 'federated-share-error'])

		const calls = shareCalls(post)
		expect(calls).toHaveLength(1)
		expect(calls[0][1].recipientCloudId).toBe(
			'alice@example.com@Cloud.Partner.example',
		)
	})

	it('shares with the account the server resolved from the typed one', async () => {
		const { wrapper, post } = await mountWith(
			{
				certificate: F.bob,
				chain: [F.intermediateA, F.rootA],
				partnerRootFingerprint: F.rootAFingerprint,
			},
			' bob@Cloud.Partner.Example/index.php/ ',
		)

		await wrapper.find('[data-testid="federated-share-submit"]').trigger('click')
		await settled(wrapper, ['federated-share-done', 'federated-share-error'])

		const calls = shareCalls(post)
		expect(calls).toHaveLength(1)
		expect(calls[0][1].recipientCloudId).toBe('bob@Cloud.Partner.Example')
	})

	it('says why a login with a one-time code or passkeys was not shared', async () => {
		const { wrapper, post } = await mountWith({
			certificate: F.bob,
			chain: [F.intermediateA, F.rootA],
			partnerRootFingerprint: F.rootAFingerprint,
		})
		post.mockImplementation(async () => {
			throw {
				response: { status: 400, data: { message: 'copy_fields_mismatch' } },
			}
		})

		await wrapper.find('[data-testid="federated-share-submit"]').trigger('click')
		await settled(wrapper, ['federated-share-done', 'federated-share-error'])

		const error = wrapper.find('[data-testid="federated-share-error"]').text()
		expect(error).toContain('one-time code or passkeys')
		expect(error).not.toContain('Something went wrong')
	})

	it('says when the organisation is not a partner', async () => {
		const { wrapper } = await mountWith({
			reject: { response: { data: { message: 'not_a_partner' } } },
		})

		expect(
			wrapper.find('[data-testid="federated-share-error"]').text(),
		).toContain('not one of your partners')
	})

	it('says when sharing with the organisation is turned off', async () => {
		const { wrapper } = await mountWith({
			reject: {
				response: { status: 403, data: { message: 'outbound_disabled' } },
			},
		})

		expect(
			wrapper.find('[data-testid="federated-share-error"]').text(),
		).toContain('turned off sharing with that organisation')
	})

	describe('a login with a one-time code (keepiq#1326)', () => {
		const VERIFIED = {
			certificate: F.bob,
			chain: [F.intermediateA, F.rootA],
			partnerRootFingerprint: F.rootAFingerprint,
		}

		/**
		 * Share a login holding a seed after the lookup, and read the error.
		 *
		 * @param {object} answer The lookup answer.
		 * @param {object|null} refusal What the share request rejects with.
		 * @return {Promise<{text: string, post: object}>}
		 */
		async function shareSeed(answer, refusal = null) {
			const { wrapper, post, fetchSecret } = await mountWith(answer)
			fetchSecret.mockResolvedValue({
				key: PASSWORD,
				totp: 'otpauth://totp/Bank:alice?secret=JBSWY3DPEHPK3PXP',
			})
			if (refusal) {
				post.mockRejectedValue(refusal)
			}
			await wrapper
				.find('[data-testid="federated-share-submit"]')
				.trigger('click')
			await settled(wrapper, ['federated-share-error'])
			return {
				text: wrapper.find('[data-testid="federated-share-error"]').text(),
				post,
			}
		}

		it('says an older partner cannot store it, and sends nothing', async () => {
			const { text, post } = await shareSeed({ ...VERIFIED, valueFields: [] })

			expect(text).toContain('older Keepiq')
			expect(text).toContain('0.3.12')
			expect(shareCalls(post)).toHaveLength(0)
		})

		it("says so for the server's refusal too, with the version it names", async () => {
			const { text } = await shareSeed(
				{ ...VERIFIED, valueFields: ['totp', 'passkeys'] },
				{
					response: {
						status: 409,
						data: {
							error: 'partner_upgrade_required',
							message:
								'The receiving organisation must upgrade Keepiq',
							requiredVersion: '0.4.0',
						},
					},
				},
			)

			expect(text).toContain('older Keepiq')
			expect(text).toContain('0.4.0')
		})
	})

	it('says the certificate could not be verified when the server refused the chain', async () => {
		const { wrapper, fetchSecret } = await mountWith({
			reject: { response: { data: { message: 'bad_chain' } } },
		})

		expect(
			wrapper.find('[data-testid="federated-share-error"]').text(),
		).toContain('could not be verified')
		expect(fetchSecret).not.toHaveBeenCalled()
	})
})

describe('SecretShareDialog and another organisation', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	/**
	 * Mount the dialog with this federation status.
	 *
	 * @param {boolean} outbound Whether an outbound partner exists.
	 * @return {Promise<object>}
	 */
	async function dialog(outbound) {
		vi.spyOn(axios, 'get').mockImplementation(async (url) => ({
			data: url.includes('/federation/status') ? { outbound } : [],
		}))
		const wrapper = mount(SecretShareDialog, {
			props: { secretId: 'src' },
			global: {
				stubs: {
					...stubs,
					NcDialog: {
						template: '<div><slot /><slot name="actions" /></div>',
					},
					NcSelect: { template: '<div />' },
					NcLoadingIcon: { template: '<span />' },
					FederatedShareForm: {
						template: '<div data-testid="federated-share-form" />',
					},
				},
			},
		})
		await flush()
		return wrapper
	}

	it('offers no federated recipient without an outbound partner', async () => {
		expect(
			(await dialog(false))
				.find('[data-testid="federated-share-form"]')
				.exists(),
		).toBe(false)
	})

	it('offers it once an outbound partner exists', async () => {
		expect(
			(await dialog(true))
				.find('[data-testid="federated-share-form"]')
				.exists(),
		).toBe(true)
	})
	// sharing-federated-recipients task 4.4: the recipient removed their copy.
	it('tells the owner that the recipient removed their copy', async () => {
		vi.spyOn(axios, 'get').mockResolvedValue({
			data: [{ id: 'fs-1', recipientCloudId: BOB, status: 'declined' }],
		})
		const wrapper = mount(FederatedShareForm, {
			props: { secretId: 'src' },
			global: { stubs },
		})
		await settled(wrapper, ['federated-share-state'])

		expect(wrapper.find('[data-testid="federated-share-state"]').text()).toBe(
			'Declined: they removed their copy. Share again if they need it.',
		)
	})
})
