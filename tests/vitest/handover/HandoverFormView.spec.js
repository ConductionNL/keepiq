// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The handover form: off and not-staff states show no form, contacts without
 * the administrator role cannot be checked, no environment means no
 * handover, a note holding a value blocks the handover, and a handover posts
 * sealed items only.
 *
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-staff-hand-over-secrets-to-a-client-organisation-through-the-portal-req-pho-001
 * @spec openspec/changes/client-organisation-scope/specs/client-organisation-scope/spec.md#requirement-only-contacts-with-the-client-administrator-role-can-be-recipients-req-cos-003
 * @spec openspec/changes/portal-handover/specs/portal-handover/spec.md#requirement-the-note-never-carries-a-secret-req-pho-011
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const secretStore = { fetchSecret: vi.fn() }
const typeStore = { types: [], fetchTypes: vi.fn() }

vi.mock('../../../src/store/modules/secret.js', () => ({
	useSecretStore: () => secretStore,
}))
vi.mock('../../../src/store/modules/secretType.js', () => ({
	useSecretTypeStore: () => typeStore,
}))

const { default: HandoverFormView } =
	await import('../../../src/views/handover/HandoverFormView.vue')

const CONTEXT = {
	enabled: true,
	isStaff: true,
	minTrust: 'substantial',
	types: ['api_key', 'client_secret', 'password', 'login'],
	expiryHours: [24, 168, 720],
}
const SMTP = {
	id: 's-smtp',
	name: 'SMTP-wachtwoord mail.zuiddrecht.nl',
	typeId: 'type-login',
	key: 'Tr0ub4dor&3',
	login: '',
	url: 'smtp.zuiddrecht.nl',
}

/**
 * Route GET requests to canned answers.
 *
 * @param {object} overrides URL suffix => body.
 * @return {void}
 */
function answer(overrides = {}) {
	const routes = {
		'/handovers/context': CONTEXT,
		'/handovers/organisations': {
			results: [{ id: 'c-zd', name: 'Gemeente Zuiddrecht' }],
		},
		'/organisations/c-zd/environments': {
			results: [{ ref: 'env-zd', label: 'zuiddrecht.conduction.cloud' }],
		},
		'/organisations/c-zd/contacts': {
			results: [
				{
					subjectRef: 'p-fatima',
					name: 'Fatima el Idrissi',
					role: 'Informatiemanager',
					isAdministrator: true,
				},
				{
					subjectRef: 'p-joris',
					name: 'Joris Smit',
					role: 'Functioneel beheerder',
					isAdministrator: true,
				},
				{
					subjectRef: 'p-bram',
					name: 'Bram Kok',
					role: 'Projectleider',
					isAdministrator: false,
				},
			],
		},
		'/api/v1/secrets': {
			items: [{ id: 's-smtp', name: SMTP.name, typeId: 'type-login' }],
			total: 1,
		},
		...overrides,
	}
	vi.spyOn(axios, 'get').mockImplementation((url) => {
		const key = Object.keys(routes).find((suffix) => url.endsWith(suffix))
		if (key === undefined) {
			return Promise.reject(new Error('unexpected GET ' + url))
		}
		const body = routes[key]
		return body instanceof Error
			? Promise.reject(body)
			: Promise.resolve({ data: body })
	})
}

/**
 * Mount the form with a route query.
 *
 * @param {object} query The route query.
 * @return {Promise<object>} The wrapper.
 */
async function mountForm(query = {}) {
	const wrapper = mount(HandoverFormView, {
		global: { mocks: { $route: { query }, $router: { push: vi.fn() } } },
	})
	await flushPromises()
	return wrapper
}

/**
 * Press the submit button and wait until sealing and posting are done.
 *
 * @param {object} wrapper The wrapper.
 * @return {Promise<void>}
 */
async function submit(wrapper) {
	await wrapper.get('[data-testid="handover-submit"]').trigger('click')
	// WebCrypto settles outside the microtask queue, so wait for the submit to end.
	await vi.waitFor(() => {
		if (wrapper.vm.submitting) {
			throw new Error('still sealing')
		}
	})
	await flushPromises()
}

/**
 * Choose Zuiddrecht, its environment, Fatima and the SMTP password.
 *
 * @param {object} wrapper The wrapper.
 * @return {Promise<void>}
 */
async function fillIn(wrapper) {
	await wrapper.get('[data-testid="handover-client"]').setValue('c-zd')
	await flushPromises()
	await wrapper
		.get('[data-testid="handover-recipient-p-fatima"] input')
		.setValue(true)
	await wrapper.vm.searchVault()
	await flushPromises()
	await wrapper.get('[data-testid="handover-add-s-smtp"]').trigger('click')
	await flushPromises()
}

describe('HandoverFormView', () => {
	beforeEach(() => {
		vi.restoreAllMocks()
		vi.clearAllMocks()
		typeStore.types = [
			{ id: 'type-login', name: 'login' },
			{ id: 'type-api', name: 'api_key' },
			{ id: 'type-ssh', name: 'ssh_key' },
		]
		secretStore.fetchSecret = vi.fn().mockResolvedValue({ ...SMTP })
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	it('shows that handovers are off and offers no form', async () => {
		answer({ '/handovers/context': { ...CONTEXT, enabled: false } })
		const wrapper = await mountForm()
		expect(wrapper.find('[data-testid="handover-off"]').exists()).toBe(true)
		expect(wrapper.find('form').exists()).toBe(false)
	})

	it('tells a user outside the staff groups and offers no form', async () => {
		answer({ '/handovers/context': { ...CONTEXT, isStaff: false } })
		const wrapper = await mountForm()
		expect(wrapper.find('[data-testid="handover-not-staff"]').exists()).toBe(
			true,
		)
		expect(wrapper.find('form').exists()).toBe(false)
	})

	it('offers no form without client organisations', async () => {
		answer({ '/handovers/organisations': { results: [] } })
		const wrapper = await mountForm()
		expect(wrapper.find('[data-testid="handover-no-clients"]').exists()).toBe(
			true,
		)
		expect(wrapper.find('form').exists()).toBe(false)
	})

	it('shows the fixed reveal count, the admin account line and the default of 7 days', async () => {
		answer()
		const wrapper = await mountForm()
		expect(wrapper.get('[data-testid="handover-views"]').text()).toContain(
			'Times to view: 1',
		)
		expect(
			wrapper.get('[data-testid="handover-admin-account"]').text(),
		).toContain('not needed')
		expect(
			wrapper.get('[data-testid="handover-expiry-168"]').element.checked,
		).toBe(true)
		expect(
			wrapper.get('[data-testid="handover-confirmation"]').element.checked,
		).toBe(true)
		expect(
			wrapper.get('[data-testid="handover-rotation"]').element.checked,
		).toBe(true)
	})

	it('shows contacts without the administrator role as not selectable', async () => {
		answer()
		const wrapper = await mountForm()
		await wrapper.get('[data-testid="handover-client"]').setValue('c-zd')
		await flushPromises()
		const bram = wrapper.get('[data-testid="handover-recipient-p-bram"]')
		expect(bram.get('input').element.disabled).toBe(true)
		expect(bram.text()).toContain('no administrator role')
		expect(
			wrapper.get('[data-testid="handover-recipient-p-fatima"] input').element
				.disabled,
		).toBe(false)
	})

	it('says no environments are available and cannot hand over', async () => {
		answer({ '/organisations/c-zd/environments': { results: [] } })
		const post = vi.spyOn(axios, 'post')
		const wrapper = await mountForm()
		await wrapper.get('[data-testid="handover-client"]').setValue('c-zd')
		await flushPromises()
		expect(
			wrapper.find('[data-testid="handover-no-environments"]').exists(),
		).toBe(true)
		expect(
			wrapper.get('[data-testid="handover-environment"]').element.disabled,
		).toBe(true)
		await submit(wrapper)
		expect(
			wrapper.get('[data-testid="handover-submit-error"]').text(),
		).toContain('Choose an environment')
		expect(post).not.toHaveBeenCalled()
	})

	it('offers only secrets of the four handover types', async () => {
		answer({
			'/api/v1/secrets': {
				items: [
					{ id: 's-smtp', name: SMTP.name, typeId: 'type-login' },
					{ id: 's-ssh', name: 'Deploy key', typeId: 'type-ssh' },
				],
			},
		})
		const wrapper = await mountForm()
		await wrapper.vm.searchVault()
		const typeIds = axios.get.mock.calls
			.filter(([url]) => url.endsWith('/api/v1/secrets'))
			.map(([, config]) => config.params.typeId)
		expect(typeIds.sort()).toEqual(['type-api', 'type-login'])
		await flushPromises()
		expect(wrapper.find('[data-testid="handover-add-s-ssh"]').exists()).toBe(
			false,
		)
		expect(wrapper.find('[data-testid="handover-add-s-smtp"]').exists()).toBe(
			true,
		)
	})

	it('refuses to hand over while the note contains a value of a secret', async () => {
		answer()
		const post = vi.spyOn(axios, 'post')
		const wrapper = await mountForm()
		await fillIn(wrapper)
		await wrapper
			.get('[data-testid="handover-note"]')
			.setValue('Het wachtwoord is Tr0ub4dor&3')
		expect(wrapper.find('[data-testid="handover-note-secret"]').exists()).toBe(
			true,
		)
		await submit(wrapper)
		expect(post).not.toHaveBeenCalled()
		expect(
			wrapper.get('[data-testid="handover-submit-error"]').text(),
		).toContain('note contains a value')

		await wrapper
			.get('[data-testid="handover-note"]')
			.setValue('Vervangt het oude wachtwoord per 18 december.')
		expect(wrapper.find('[data-testid="handover-note-secret"]').exists()).toBe(
			false,
		)
	})

	it('posts sealed items and no plaintext', async () => {
		answer()
		const post = vi.spyOn(axios, 'post').mockResolvedValue({
			data: {
				handoverId: 'h1',
				items: [
					{
						id: 'i1',
						label: SMTP.name,
						status: 'sent',
						expiresAt: '2026-12-20T09:12:00+00:00',
					},
				],
			},
		})
		const wrapper = await mountForm()
		await fillIn(wrapper)
		await wrapper
			.get('[data-testid="handover-note"]')
			.setValue('Na het onderhoudsvenster.')
		await submit(wrapper)

		expect(post).toHaveBeenCalledTimes(1)
		const [url, body] = post.mock.calls[0]
		expect(url).toBe('/apps/keepiq/api/handovers')
		expect(body).toMatchObject({
			clientOrganisationId: 'c-zd',
			environmentRef: 'env-zd',
			recipients: ['p-fatima'],
			expiryHours: 168,
			confirmationRequired: true,
			rotationAllowed: true,
			note: 'Na het onderhoudsvenster.',
		})
		expect(body.items).toHaveLength(1)
		expect(body.items[0]).toMatchObject({
			secretId: 's-smtp',
			label: SMTP.name,
			type: 'password',
			fieldLabels: ['Password', 'URL'],
		})
		expect(body.items[0].id).toMatch(/^[0-9a-f-]{36}$/)
		expect(JSON.stringify(body)).not.toContain('Tr0ub4dor&3')
		expect(wrapper.find('[data-testid="handover-created"]').exists()).toBe(true)
	})

	it('hands over an environment login with its user name and URL in the clear, at most 7 days, always confirmed', async () => {
		answer({
			'/api/v1/secrets': {
				items: [{ id: 's-smtp', name: SMTP.name, typeId: 'type-login' }],
			},
		})
		secretStore.fetchSecret.mockResolvedValue({
			...SMTP,
			login: 'beheer',
			url: 'https://zuiddrecht.conduction.cloud',
		})
		const post = vi.spyOn(axios, 'post').mockResolvedValue({
			data: { handoverId: 'h2', items: [] },
		})
		const wrapper = await mountForm()
		await fillIn(wrapper)
		await wrapper
			.get('[data-testid="handover-type-s-smtp"]')
			.setValue('environment-login')
		wrapper.vm.expiryHours = 720
		wrapper.vm.confirmationRequired = false
		await flushPromises()
		expect(wrapper.find('[data-testid="handover-expiry-720"]').exists()).toBe(
			false,
		)
		expect(
			wrapper
				.get('[data-testid="handover-confirmation"]')
				.attributes('disabled'),
		).toBeDefined()
		await submit(wrapper)

		const [, body] = post.mock.calls[0]
		expect(body.expiryHours).toBe(168)
		expect(body.confirmationRequired).toBe(true)
		expect(body.items[0]).toMatchObject({
			type: 'environment-login',
			username: 'beheer',
			url: 'https://zuiddrecht.conduction.cloud',
		})
		expect(JSON.stringify(body)).not.toContain('Tr0ub4dor&3')
	})

	it('refuses an environment login whose user name is admin', async () => {
		answer()
		secretStore.fetchSecret.mockResolvedValue({
			...SMTP,
			login: 'Admin',
			url: 'https://zuiddrecht.conduction.cloud',
		})
		const post = vi.spyOn(axios, 'post')
		const wrapper = await mountForm()
		await fillIn(wrapper)
		await wrapper
			.get('[data-testid="handover-type-s-smtp"]')
			.setValue('environment-login')
		await submit(wrapper)
		expect(post).not.toHaveBeenCalled()
		expect(wrapper.vm.submitError).toContain('environment login')
	})

	it('shows the server refusal', async () => {
		answer()
		vi.spyOn(axios, 'post').mockRejectedValue({
			response: {
				status: 422,
				data: {
					message: 'Choose at least one contact',
					check: 'recipients',
				},
			},
		})
		const wrapper = await mountForm()
		await fillIn(wrapper)
		await submit(wrapper)
		expect(wrapper.get('[data-testid="handover-submit-error"]').text()).toBe(
			'Choose at least one contact',
		)
	})

	it('fills the form from an expired item for Opnieuw', async () => {
		answer({
			'/handovers/items/old-item': {
				item: {
					itemId: 'old-item',
					secretId: 's-smtp',
					label: 'SMTP voor Zuiddrecht',
					type: 'password',
					clientOrganisationId: 'c-zd',
					environmentRef: 'env-zd',
					recipients: ['Fatima el Idrissi', 'Bram Kok'],
					confirmationRequired: true,
				},
				log: [],
			},
		})
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { handoverId: 'h2', items: [] } })
		const wrapper = await mountForm({ resendOf: 'old-item' })
		expect(wrapper.find('[data-testid="handover-resend-note"]').exists()).toBe(
			true,
		)
		expect(wrapper.get('[data-testid="handover-client"]').element.value).toBe(
			'c-zd',
		)
		expect(
			wrapper.get('[data-testid="handover-label-s-smtp"]').element.value,
		).toBe('SMTP voor Zuiddrecht')
		await submit(wrapper)
		expect(post.mock.calls[0][1]).toMatchObject({
			resendOf: 'old-item',
			recipients: ['p-fatima'],
			environmentRef: 'env-zd',
		})
	})

	it('fills the follow-up of a rotation request', async () => {
		answer({
			'/handovers/rotation-requests/rq-18': {
				id: 'rq-18',
				clientOrganisationId: 'c-zd',
				environmentLabel: 'zuiddrecht.conduction.cloud',
				label: SMTP.name,
				notify: [
					{ subjectRef: 'p-fatima', name: 'Fatima el Idrissi' },
					{ subjectRef: 'p-joris', name: 'Joris Smit' },
				],
				item: { type: 'password' },
				secret: { id: 's-smtp' },
			},
		})
		const post = vi
			.spyOn(axios, 'post')
			.mockResolvedValue({ data: { handoverId: 'h3', items: [] } })
		const wrapper = await mountForm({
			rotationRequestId: 'rq-18',
			note: 'Het nieuwe wachtwoord staat klaar.',
		})
		await submit(wrapper)
		expect(post.mock.calls[0][1]).toMatchObject({
			rotationRequestId: 'rq-18',
			recipients: ['p-fatima', 'p-joris'],
			note: 'Het nieuwe wachtwoord staat klaar.',
			environmentRef: 'env-zd',
		})
	})
})
