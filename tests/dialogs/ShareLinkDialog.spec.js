/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * keepiq-share-sender task 2.1: the share-via-link dialog reads its defaults,
 * always has a passphrase, and hands the store its choices; the passphrase
 * goes to the store (which encrypts with it) and never into what is sent.
 */

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import ShareLinkDialog, {
	expiryLabel,
	linkSnapshot,
	mailPreview,
	mayShareLink,
	pagePreview,
	snapshotFields,
} from '../../src/dialogs/ShareLinkDialog.vue'
import { handoverApi } from '../../src/handover/api.js'
import { sentChoices, useLinkShareStore } from '../../src/store/modules/linkShare.js'
import { useSecretStore } from '../../src/store/modules/secret.js'

const WORDS = ['koraal', 'zeven', 'lantaarn', 'duin', 'appel']

async function mountDialog() {
	vi.spyOn(useLinkShareStore(), 'fetchLinkShareDefaults').mockResolvedValue({
		defaultExpiry: '30d',
		expiryChoices: ['24h', '7d', '30d'],
		reminderHours: 48,
		passphraseWords: WORDS,
	})
	const wrapper = mount(ShareLinkDialog, {
		propsData: { secretId: 'secret-7' },
		shallow: true,
	})
	await flushPromises()
	return wrapper
}

describe('ShareLinkDialog', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('words every expiry choice', () => {
		expect(expiryLabel('24h')).toBe('24 hours')
		expect(expiryLabel('7d')).toBe('7 days')
		expect(expiryLabel('30d')).toBe('30 days')
	})

	it('refuses to send without an address, a passphrase or how it is passed on', () => {
		const ok = {
			recipientEmail: 'fatima@zuiddrecht.nl',
			passphrase: 'a b c d 42',
			passphraseDelivery: 'phone',
		}
		expect(mayShareLink(ok)).toBe(true)
		expect(mayShareLink({ ...ok, passphraseDelivery: 'known' })).toBe(true)
		expect(mayShareLink({ ...ok, recipientEmail: 'fatima' })).toBe(false)
		expect(mayShareLink({ ...ok, passphrase: '  ' })).toBe(false)
		expect(mayShareLink({ ...ok, passphraseDelivery: 'mail' })).toBe(false)
		expect(mayShareLink(null)).toBe(false)
	})

	it('takes the served default expiry and draws a passphrase from the served words', async () => {
		const wrapper = await mountDialog()
		expect(wrapper.vm.expiry).toBe('30d')
		const parts = wrapper.vm.passphrase.split(' ')
		expect(parts).toHaveLength(5)
		parts.slice(0, 4).forEach((word) => expect(WORDS).toContain(word))
		expect(Number(parts[4])).toBeGreaterThanOrEqual(10)
	})

	it('sends one view with the choices, and the passphrase is not among what is sent', async () => {
		useSecretStore().fetchSecret = vi.fn().mockResolvedValue({
			id: 'secret-7',
			name: 'API-sleutel',
			key: 'k-1',
			totp: 'seed',
		})
		const store = useLinkShareStore()
		const create = vi.spyOn(store, 'createLinkShare').mockResolvedValue({})
		const wrapper = await mountDialog()
		wrapper.vm.recipientName = 'Fatima'
		wrapper.vm.recipientEmail = 'fatima@zuiddrecht.nl'
		wrapper.vm.note = 'Bel me als het niet lukt.'
		const passphrase = wrapper.vm.passphrase

		await wrapper.vm.send()

		expect(create).toHaveBeenCalledTimes(1)
		const { secretId, snapshot, usageLimit, expiresAt, choices } =
			create.mock.calls[0][0]
		expect(secretId).toBe('secret-7')
		expect(snapshot).not.toHaveProperty('totp')
		expect(usageLimit).toBe(1)
		expect(expiresAt).toBeNull()
		expect(choices.passphrase).toBe(passphrase)
		expect(choices.expiry).toBe('30d')
		expect(choices.passphraseDelivery).toBe('phone')
		expect(sentChoices(choices)).not.toHaveProperty('passphrase')
		expect(store.createdPassword).toBeNull()
		expect(wrapper.vm.sent).toBe(true)
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('does not send without a recipient address', async () => {
		const create = vi.spyOn(useLinkShareStore(), 'createLinkShare')
		const wrapper = await mountDialog()
		await wrapper.vm.send()
		expect(create).not.toHaveBeenCalled()
		expect(wrapper.vm.sent).toBe(false)
	})
})

describe('ShareLinkDialog mailPreview', () => {
	const now = new Date('2026-12-15T09:12:00')

	it('reads as the mail: sender, recipient, label, environment and end, never the passphrase', () => {
		const preview = mailPreview({
			staff: 'Noor de Vries',
			recipientName: 'Fatima',
			secretName: 'API-sleutel OpenRegister',
			environment: 'zuiddrecht.conduction.cloud',
			expiry: '24h',
			now,
		})
		expect(preview.subject).toBe('Noor de Vries shared access with you')
		expect(preview.greeting).toBe('Hello Fatima,')
		expect(preview.intro).toBe(
			'Noor de Vries shared access with you through Keepiq. The link works once.',
		)
		expect(preview.rows).toEqual([
			['Label', 'API-sleutel OpenRegister'],
			['Environment', 'zuiddrecht.conduction.cloud'],
			['Valid until', new Date('2026-12-16T09:12:00').toLocaleString()],
		])
		expect(preview.passphrase).toBe(
			'You get the passphrase from Noor de Vries in another way, never in this mail.',
		)
	})

	it('greets without a name and leaves out what is not filled in', () => {
		const preview = mailPreview({ staff: 'Noor', expiry: 'never', now })
		expect(preview.greeting).toBe('Hello,')
		expect(preview.rows).toEqual([])
	})

	it('shows the passphrase nowhere in the dialog preview', async () => {
		const wrapper = await mountDialog()
		wrapper.vm.recipientName = 'Fatima'
		const text = JSON.stringify(wrapper.vm.preview)
		expect(text).not.toContain(wrapper.vm.passphrase)
		expect(wrapper.vm.preview.greeting).toBe('Hello Fatima,')
	})
})

describe('ShareLinkDialog environments (REQ-KSS-006)', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('has no client or environment when no app keeps the clients', async () => {
		vi.spyOn(handoverApi, 'context').mockResolvedValue({
			enabled: false,
			isStaff: false,
		})
		const organisations = vi.spyOn(handoverApi, 'organisations')
		const wrapper = await mountDialog()
		expect(organisations).not.toHaveBeenCalled()
		expect(wrapper.vm.organisations).toEqual([])
		expect(wrapper.vm.environments).toEqual([])
		expect(wrapper.vm.choices.environment).toBe('')
	})

	it('without pipelinq or stackiq asks name and e-mail as text, shows no environment picker and still sends', async () => {
		vi.spyOn(handoverApi, 'context').mockResolvedValue({
			enabled: false,
			isStaff: false,
		})
		useSecretStore().fetchSecret = vi.fn().mockResolvedValue({
			id: 'secret-7',
			name: 'API-sleutel',
			key: 'k-1',
		})
		const create = vi
			.spyOn(useLinkShareStore(), 'createLinkShare')
			.mockResolvedValue({})
		vi.spyOn(useLinkShareStore(), 'fetchLinkShareDefaults').mockResolvedValue({
			defaultExpiry: '30d',
			expiryChoices: ['24h', '7d', '30d'],
			reminderHours: 48,
			passphraseWords: WORDS,
		})
		// The dialog body rendered, so the fields it asks for can be read.
		const wrapper = mount(ShareLinkDialog, {
			propsData: { secretId: 'secret-7' },
			shallow: true,
			global: {
				stubs: {
					NcDialog: {
						template: '<div><slot /><slot name="actions" /></div>',
					},
				},
			},
		})
		await flushPromises()

		const labels = wrapper
			.findAllComponents({ name: 'NcTextField' })
			.map((field) => field.props('label') ?? field.attributes('label'))
		expect(labels).toEqual(expect.arrayContaining(['Name', 'Email']))
		expect(wrapper.find('[data-test="client"]').exists()).toBe(false)
		expect(wrapper.find('[data-test="environment"]').exists()).toBe(false)

		wrapper.vm.recipientName = 'Fatima el Idrissi'
		wrapper.vm.recipientEmail = 'fatima@zuiddrecht.nl'
		await wrapper.vm.send()

		expect(create).toHaveBeenCalledTimes(1)
		expect(create.mock.calls[0][0].choices.recipientEmail).toBe(
			'fatima@zuiddrecht.nl',
		)
		expect(create.mock.calls[0][0].choices.environment ?? '').toBe('')
		expect(wrapper.vm.sent).toBe(true)
	})

	it('offers the chosen client environments and sends the chosen one', async () => {
		vi.spyOn(handoverApi, 'context').mockResolvedValue({
			enabled: true,
			isStaff: true,
		})
		vi.spyOn(handoverApi, 'organisations').mockResolvedValue({
			results: [{ id: 'org-1', name: 'Gemeente Zuiddrecht' }],
		})
		const environments = vi
			.spyOn(handoverApi, 'environments')
			.mockResolvedValue({
				results: [{ ref: 'env-1', label: 'zuiddrecht.conduction.cloud' }],
			})
		const wrapper = await mountDialog()
		expect(wrapper.vm.organisations).toEqual([
			{ id: 'org-1', name: 'Gemeente Zuiddrecht' },
		])

		wrapper.vm.clientId = 'org-1'
		await wrapper.vm.loadEnvironments()

		expect(environments).toHaveBeenCalledWith('org-1')
		expect(wrapper.vm.environments).toHaveLength(1)
		wrapper.vm.environment = 'zuiddrecht.conduction.cloud'
		expect(wrapper.vm.choices.environment).toBe('zuiddrecht.conduction.cloud')
		expect(wrapper.vm.preview.rows).toContainEqual([
			'Environment',
			'zuiddrecht.conduction.cloud',
		])
	})

	it('keeps working when the client lookup fails', async () => {
		vi.spyOn(handoverApi, 'context').mockRejectedValue(new Error('down'))
		const wrapper = await mountDialog()
		expect(wrapper.vm.organisations).toEqual([])
		expect(wrapper.vm.error).toBe('')
	})
})

describe('ShareLinkDialog fields that go along', () => {
	const secret = {
		name: 'API-sleutel',
		login: 'svc',
		key: 'k-1',
		url: 'https://zuiddrecht.example',
		additionalFields: { Tenant: 't-9', Scope: 'read' },
		totp: 'seed',
	}

	it('lists the fields by name, never a value or the one-time-code seed', () => {
		const fields = snapshotFields(secret)
		expect(fields.map((field) => field.id)).toEqual([
			'login',
			'key',
			'url',
			'field:Tenant',
			'field:Scope',
		])
		const text = JSON.stringify(fields)
		expect(text).not.toContain('k-1')
		expect(text).not.toContain('t-9')
		expect(text).not.toContain('seed')
	})

	it('carries only the chosen fields', () => {
		expect(linkSnapshot(secret, ['key', 'field:Tenant'])).toEqual({
			name: 'API-sleutel',
			url: null,
			login: null,
			key: 'k-1',
			additionalFields: { Tenant: 't-9' },
		})
		expect(linkSnapshot(secret, ['login']).additionalFields).toBeNull()
		expect(linkSnapshot(secret)).not.toHaveProperty('totp')
	})

	it('carries neither the one-time code seed nor the passkeys of a login', () => {
		const login = {
			...secret,
			totp: 'JBSWY3DPEHPK3PXP',
			passkeys: JSON.stringify([
				{ credentialId: 'cred-1', privateKey: 'PRIVATE-KEY' },
			]),
		}
		const payload = JSON.stringify(linkSnapshot(login))
		expect(payload).not.toContain('JBSWY3DPEHPK3PXP')
		expect(payload).not.toContain('PRIVATE-KEY')
		expect(payload).not.toContain('cred-1')
		expect(linkSnapshot(login)).not.toHaveProperty('totp')
		expect(linkSnapshot(login)).not.toHaveProperty('passkeys')
	})

	it('carries the current value and no prior version of the secret', () => {
		const withHistory = {
			...secret,
			versions: [{ number: 1, key: 'old-key-1' }],
			previousKeys: ['old-key-2'],
		}
		const snapshot = linkSnapshot(withHistory)
		expect(Object.keys(snapshot).sort()).toEqual([
			'additionalFields',
			'key',
			'login',
			'name',
			'url',
		])
		expect(snapshot.key).toBe('k-1')
		expect(JSON.stringify(snapshot)).not.toContain('old-key')
	})

	it('chooses every field at first and refuses to send with none', async () => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
		useSecretStore().fetchSecret = vi.fn().mockResolvedValue(secret)
		const wrapper = await mountDialog()
		wrapper.vm.recipientEmail = 'fatima@zuiddrecht.nl'
		expect(wrapper.vm.chosenFields).toHaveLength(5)
		expect(wrapper.vm.canSend).toBe(true)
		wrapper.vm.chosenFields = []
		expect(wrapper.vm.canSend).toBe(false)
	})

	it('shows what the sent link carries: the chosen field names and the note, never a value', async () => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
		useSecretStore().fetchSecret = vi.fn().mockResolvedValue(secret)
		const wrapper = await mountDialog()
		wrapper.vm.chosenFields = ['login', 'key']
		wrapper.vm.note = '  Voor de koppeling met het zaaksysteem  '
		expect(wrapper.vm.linkShows).toEqual({
			fields: 'Login, Password',
			note: 'Voor de koppeling met het zaaksysteem',
		})
		const shown = JSON.stringify(wrapper.vm.linkShows)
		for (const value of [
			secret.login,
			secret.key,
			secret.url,
			secret.totp,
			't-9',
		]) {
			expect(shown).not.toContain(value)
		}
	})
})

describe('ShareLinkDialog pagePreview', () => {
	const now = new Date('2026-12-15T09:12:00')

	it('reads as the link page: item, sender, for whom, note and end', () => {
		const tr = vi.spyOn(globalThis, 't')
		const page = pagePreview({
			staff: 'Noor de Vries',
			recipientName: 'Fatima',
			secretName: 'API-sleutel OpenRegister',
			environment: 'zuiddrecht.conduction.cloud',
			note: 'Bel me als het niet lukt.',
			expiry: '7d',
			now,
		})
		expect(page.label).toBe('API-sleutel OpenRegister')
		expect(page.note).toBe('Bel me als het niet lukt.')
		expect(tr).toHaveBeenCalledWith('keepiq', 'From {name}', {
			name: 'Noor de Vries',
		})
		expect(tr).toHaveBeenCalledWith(
			'keepiq',
			'For {name}, environment {environment}',
			{ name: 'Fatima', environment: 'zuiddrecht.conduction.cloud' },
		)
		expect(tr).toHaveBeenCalledWith('keepiq', 'The link works until {date}', {
			date: new Date('2026-12-22T09:12:00').toLocaleString(undefined, {
				dateStyle: 'long',
				timeStyle: 'short',
			}),
		})
		tr.mockRestore()
	})

	it('says only what is filled in', () => {
		expect(
			pagePreview({ staff: 'Noor', environment: 'acc', expiry: 'x', now }),
		).toEqual({
			label: '',
			sender: 'From {name}',
			forLine: 'Environment {environment}',
			note: '',
			expires: '',
		})
		const page = pagePreview({ staff: '', recipientName: 'Fatima', now })
		expect(page.sender).toBe('')
		expect(page.forLine).toBe('For {name}')
	})

	it('never holds the passphrase', async () => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
		const wrapper = await mountDialog()
		wrapper.vm.recipientName = 'Fatima'
		expect(JSON.stringify(wrapper.vm.page)).not.toContain(wrapper.vm.passphrase)
	})
})

describe('ShareLinkDialog contact persons (REQ-KSS-006)', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
		vi.useFakeTimers()
	})

	it('asks for contact persons after typing and fills the recipient from the pick', async () => {
		const wrapper = await mountDialog()
		const search = vi
			.spyOn(useLinkShareStore(), 'searchLinkShareContacts')
			.mockResolvedValue({
				contacts: [
					{
						name: 'Fatima el Idrissi',
						email: 'fatima@zuiddrecht.example',
						phone: '06 1234 5678',
						organisation: null,
					},
				],
				answered: true,
			})
		wrapper.vm.contactSearch = 'fat'
		wrapper.vm.searchContacts('fat')
		await vi.advanceTimersByTimeAsync(300)
		await flushPromises()
		expect(search).toHaveBeenCalledWith('fat')
		expect(wrapper.vm.contacts).toHaveLength(1)

		wrapper.vm.pickContact(wrapper.vm.contacts[0])
		expect(wrapper.vm.recipientName).toBe('Fatima el Idrissi')
		expect(wrapper.vm.recipientEmail).toBe('fatima@zuiddrecht.example')
		expect(wrapper.vm.recipientPhone).toBe('06 1234 5678')
		expect(wrapper.vm.contacts).toEqual([])
		vi.useRealTimers()
	})

	it('does not ask below two characters and keeps the text fields when the search fails', async () => {
		const wrapper = await mountDialog()
		const search = vi
			.spyOn(useLinkShareStore(), 'searchLinkShareContacts')
			.mockRejectedValue(new Error('down'))
		wrapper.vm.searchContacts('f')
		await vi.advanceTimersByTimeAsync(300)
		expect(search).not.toHaveBeenCalled()

		wrapper.vm.recipientName = 'Typed by hand'
		wrapper.vm.contactSearch = 'fatima'
		wrapper.vm.searchContacts('fatima')
		await vi.advanceTimersByTimeAsync(300)
		await flushPromises()
		expect(wrapper.vm.contacts).toEqual([])
		expect(wrapper.vm.recipientName).toBe('Typed by hand')
		vi.useRealTimers()
	})
})

describe('ShareLinkDialog call now (board CnKqShareSent)', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('asks to call now with the passphrase, the phone and the read-out, only when it goes by phone', async () => {
		const wrapper = await mountDialog()
		wrapper.vm.recipientName = 'Fatima el Idrissi'
		wrapper.vm.recipientPhone = '06 5123 4567'
		wrapper.vm.passphraseDelivery = 'phone'
		expect(wrapper.vm.callNow).toBe(false)

		wrapper.vm.sent = true
		wrapper.vm.sentShareId = 'share-9'
		expect(wrapper.vm.callNow).toBe(true)
		expect(wrapper.vm.callNowLead).toBe('Call Fatima now for the passphrase:')
		expect(wrapper.vm.telLink('06 5123 4567')).toBe('tel:0651234567')
		expect(wrapper.vm.telLink('+31 6 5123-4567')).toBe('tel:+31651234567')

		const action = vi
			.spyOn(useLinkShareStore(), 'linkShareAction')
			.mockResolvedValue({})
		await wrapper.vm.markReadOut()
		expect(action).toHaveBeenCalledWith('share-9', 'passphrase-read-out')
		expect(wrapper.vm.readOut).toBe(true)

		wrapper.vm.passphraseDelivery = 'known'
		expect(wrapper.vm.callNow).toBe(false)
	})

	it('keeps the id of the share it sent for the read-out', async () => {
		const wrapper = await mountDialog()
		vi.spyOn(useSecretStore(), 'fetchSecret').mockResolvedValue({
			id: 'secret-7',
			name: 'Beheer',
			login: 'a',
			password: 'b',
		})
		vi.spyOn(useLinkShareStore(), 'createLinkShare').mockResolvedValue({
			id: 'share-11',
		})
		wrapper.vm.recipientEmail = 'fatima@zuiddrecht.example'
		await wrapper.vm.send()
		expect(wrapper.vm.sent).toBe(true)
		expect(wrapper.vm.sentShareId).toBe('share-11')
	})
})

describe('ShareLinkDialog portal (board CnKqShareCreate, CnKqShareSent, REQ-KSS-007)', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
	})

	it('offers no portal when no app keeps the clients', async () => {
		vi.spyOn(handoverApi, 'context').mockResolvedValue({
			enabled: false,
			isStaff: false,
		})
		const wrapper = await mountDialog()
		expect(wrapper.vm.portalAvailable).toBe(false)
	})

	it('hands over through the portal with this item and the chosen client, and invites after sending', async () => {
		vi.spyOn(handoverApi, 'context').mockResolvedValue({
			enabled: true,
			isStaff: true,
		})
		vi.spyOn(handoverApi, 'organisations').mockResolvedValue({
			results: [{ id: 'org-1', name: 'Gemeente Zuiddrecht' }],
		})
		vi.spyOn(handoverApi, 'environments').mockResolvedValue({ results: [] })
		const wrapper = await mountDialog()
		expect(wrapper.vm.portalAvailable).toBe(true)
		expect(wrapper.vm.portalHandoverUrl).toMatch(
			/\/apps\/keepiq\/handovers\/new\?secretId=secret-7$/,
		)

		wrapper.vm.clientId = 'org-1'
		expect(wrapper.vm.portalHandoverUrl).toMatch(
			/\?secretId=secret-7&clientId=org-1$/,
		)

		wrapper.vm.recipientName = 'Fatima el Idrissi'
		expect(wrapper.vm.portalInviteLabel).toBe('Invite Fatima to the portal')
		expect(wrapper.vm.portalInviteText).toContain(
			'Fatima sees all access details',
		)
		expect(wrapper.vm.portalInviteUrl).toMatch(/\/apps\/pipelinq\/$/)
	})
})
