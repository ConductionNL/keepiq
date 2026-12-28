import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest'
import { fakeBrowser } from 'wxt/testing/fake-browser'
import { patchAccountPolicy } from '@/src/accounts/policy'
import { addAccount, folderNoticeKey, markLoggedOut, removeAccount, setActive, updateAccount } from '@/src/accounts/store'
import { DEFAULT_SETTINGS, readSettings, settingsKey, writeSettings } from '@/src/accounts/settings'
import { setIntent } from '@/src/add-intent'
import { CLIPBOARD_ALARM, CLIPBOARD_COUNT_KEY } from '@/src/clipboard'
import { importPublicKey, pemToPkcs8, rsaEncrypt, toBase64 } from '@/src/crypto'
import { addHistory } from '@/src/generator/history'
import { defaultOptions, type GeneratorPolicy } from '@/src/generator/options'
import { writePolicy } from '@/src/generator/store'
import type { PopupReplies } from '@/src/messages'
import { forgetOfferedPasskeys } from '@/src/passkey/offered'
import { blockedRow, encrypt, folderRow, secretRow, typeRows } from '@/src/testing/vault'
import { envelope, suiteRow } from '@/src/testing/vectors'
import { provenCertificateKey } from '@/src/vault/certificate'
import { editOpenedKey, generatorHistoryKey, generatorSealedKey, hasKey, neverLockKey, putKey, sessionValues } from '@/src/vault/key-store'
import { hasPin, hasSeal } from '@/src/vault/pin'
import { writeSnapshot } from '@/src/vault/store'
import type { VaultSnapshot } from '@/src/vault/types'
import { onPopupClosed, onPopupOpened } from '@/src/vault/timeout'
import { blockUnlock, checkSuite, lock, lockAll } from '@/src/vault/unlock'
import { handlePopupRequest, readLastTab, type HandledRequest } from './requests'

vi.mock('@/src/passkey/offered', async (importOriginal) => ({ ...await importOriginal<typeof import('@/src/passkey/offered')>(), forgetOfferedPasskeys: vi.fn() }))

const fetchMock = vi.fn<typeof fetch>()

function send<K extends HandledRequest['kind']>(message: Extract<HandledRequest, { kind: K }>): Promise<PopupReplies[K]> {
	return handlePopupRequest(message) as Promise<PopupReplies[K]>
}

let accountId: string

async function snapshot(secrets: VaultSnapshot['secrets'], syncedAt = new Date().toISOString()) {
	await writeSnapshot(accountId, {
		suite: { id: suiteRow.id, unlockKeyEpoch: 1 }, secrets, folders: [folderRow()], types: typeRows,
		syncedAt, listsSyncedAt: syncedAt, newestUpdatedAt: null, total: secrets.length,
	})
}

beforeEach(async () => {
	fakeBrowser.reset()
	vi.mocked(forgetOfferedPasskeys).mockClear()
	vi.stubGlobal('fetch', fetchMock)
	fetchMock.mockReset()
	fetchMock.mockResolvedValue(new Response(JSON.stringify({ message: 'Down' }), { status: 503 }))
	accountId = (await addAccount({
		serverUrl: 'https://cloud.example.org', uid: 'alice', loginName: 'alice', displayName: 'Alice', email: null, avatarDataUrl: null, appPassword: 'pw', keepiqVersion: '0.3.12',
	}, { ...suiteRow })).id
	await putKey(accountId, toBase64(pemToPkcs8(envelope.privateKeyPem)))
})

describe('vault.snapshot', () => {
	it('answers locked and logged out without rows', async () => {
		await lock(accountId)
		expect(await send({ kind: 'vault.snapshot' })).toEqual({ state: 'locked' })
		await markLoggedOut(accountId)
		expect(await send({ kind: 'vault.snapshot' })).toEqual({ state: 'logged_out' })
	})

	it('sends metadata only, plus the ids matching the tab', async () => {
		const login = await encrypt('alice')
		await snapshot([
			secretRow({ id: 'a', url: 'https://login.example.co.uk', login, additionalFields: await encrypt('{}') }),
			secretRow({ id: 'b', url: 'https://other.test', useOnly: true }),
			blockedRow({ id: 'c', url: 'example.co.uk' }),
		])
		const reply = await send({ kind: 'vault.snapshot', tabUrl: 'https://www.example.co.uk/' })
		if (reply.state !== 'unlocked') throw new Error(reply.state)
		expect(reply.suggestionIds).toEqual(['a'])
		expect(reply.items?.map((item) => [item.id, item.hasLogin, item.blocked, item.useOnly])).toEqual([['a', true, false, false], ['b', false, false, true], ['c', false, true, false]])
		expect(reply.items?.[2]).toMatchObject({ blockedReason: 'suite_revoked' })
		expect(reply.folders).toEqual([{ id: 'f1', name: 'Work', parentId: null }])
		expect(reply.types[0]).toEqual({ id: 't-login', name: 'login', label: 'Login' })
		expect(reply.webAppUrl).toBe('https://cloud.example.org/index.php/apps/keepiq/')
		for (const item of reply.items!) expect(Object.keys(item)).not.toEqual(expect.arrayContaining([expect.stringMatching(/^(key|login|additionalFields)$/)]))
		expect(JSON.stringify(reply)).not.toContain(login)
		expect(JSON.stringify(reply)).not.toContain('ciphertext')
	})

	it('suggests only the active account’s logins for the site, and the other account’s after a switch', async () => {
		await snapshot([secretRow({ id: 'alice-login', url: 'https://example.com' })])
		const bob = (await addAccount({
			serverUrl: 'https://cloud.example.org', uid: 'bob', loginName: 'bob', displayName: 'Bob', email: null, avatarDataUrl: null, appPassword: 'pw', keepiqVersion: '0.3.12',
		}, { ...suiteRow })).id
		await putKey(bob, toBase64(pemToPkcs8(envelope.privateKeyPem)))
		const now = new Date().toISOString()
		await writeSnapshot(bob, {
			suite: { id: suiteRow.id, unlockKeyEpoch: 1 }, secrets: [secretRow({ id: 'bob-login', url: 'https://example.com' })], folders: [], types: typeRows,
			syncedAt: now, listsSyncedAt: now, newestUpdatedAt: null, total: 1,
		})
		const suggested = async () => {
			const reply = await send({ kind: 'vault.snapshot', tabUrl: 'https://example.com/login' })
			if (reply.state !== 'unlocked') throw new Error(reply.state)
			return [reply.suggestionIds, reply.items?.map((item) => item.id)]
		}
		await setActive(accountId)
		expect(await suggested()).toEqual([['alice-login'], ['alice-login']])
		await setActive(bob)
		expect(await suggested()).toEqual([['bob-login'], ['bob-login']])
	})

	it('orders the suggestions by last used, then name, under the account’s match rule', async () => {
		await snapshot([
			secretRow({ id: 'work', name: 'Work', url: 'https://example.test/' }),
			secretRow({ id: 'personal', name: 'Personal', url: 'https://login.example.test/' }),
			secretRow({ id: 'note', name: 'Note', url: 'https://example.test/', typeId: 't-note' }),
		])
		const ids = async () => (await send({ kind: 'vault.snapshot', tabUrl: 'https://example.test/login' }) as { suggestionIds: string[] }).suggestionIds
		// The exact host ranks first, whatever was used last; the same site follows.
		expect(await ids()).toEqual(['work', 'personal'])
		await browser.storage.local.set({ [`lastUsed.${accountId}`]: { personal: 1 } })
		expect(await ids()).toEqual(['work', 'personal'])
		await writeSettings(accountId, { uriMatch: 'host' })
		expect(await ids()).toEqual(['work'])
	})

	describe('cards and identities', () => {
		beforeEach(async () => {
			await snapshot([
				secretRow({ id: 'id-b', name: 'B identity', url: null, typeId: 't-identity' }),
				secretRow({ id: 'card-z', name: 'Z card', url: 'https://bank.test', typeId: 't-card' }),
				secretRow({ id: 'login', name: 'Shop', url: 'https://shop.test' }),
				secretRow({ id: 'card-a', name: 'A card', url: null, typeId: 't-card', useOnly: true }),
				secretRow({ id: 'id-a', name: 'A identity', url: null, typeId: 't-identity' }),
				blockedRow({ id: 'card-blocked', typeId: 't-card' }),
			])
		})
		async function reply(tabUrl?: string) {
			const { suggestionIds, formIds } = await send({ kind: 'vault.snapshot', tabUrl }) as { suggestionIds: string[]; formIds: string[] }
			return { suggestionIds, formIds }
		}

		it('lists the matching logins, then every card, then every identity, each last used first, on any web page', async () => {
			await browser.storage.local.set({ [`lastUsed.${accountId}`]: { 'card-z': 5, 'id-b': 3 } })
			expect(await reply('https://shop.test/checkout')).toEqual({
				suggestionIds: ['login', 'card-z', 'card-a', 'id-b', 'id-a'],
				formIds: ['card-z', 'card-a', 'id-b', 'id-a'],
			})
			expect((await reply('http://localhost:8100/')).suggestionIds).toEqual(['card-z', 'card-a', 'id-b', 'id-a'])
		})

		it('leaves out the kinds whose Vault view setting is off, but still lets their detail view fill', async () => {
			await writeSettings(accountId, { vaultCards: false })
			expect(await reply('https://shop.test/')).toEqual({ suggestionIds: ['login', 'id-a', 'id-b'], formIds: ['card-a', 'card-z', 'id-a', 'id-b'] })
			await writeSettings(accountId, { vaultCards: true, vaultIdentities: false })
			expect((await reply('https://shop.test/')).suggestionIds).toEqual(['login', 'card-a', 'card-z'])
		})

		it.each([undefined, 'about:blank', 'chrome://newtab/', 'moz-extension://abc/popup.html', 'file:///tmp/a.html'])('offers none on %s', async (tabUrl) => {
			expect(await reply(tabUrl)).toEqual({ suggestionIds: [], formIds: [] })
		})
	})

	it('starts a first sync and says so when there is no snapshot', async () => {
		const reply = await send({ kind: 'vault.snapshot', opened: true })
		expect(reply).toMatchObject({ state: 'unlocked', items: null, sync: { syncing: true } })
		expect(fetchMock).toHaveBeenCalled()
	})

	it('does not retry from a re-read, so a failing server is not hammered', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		await send({ kind: 'vault.snapshot', opened: true })
		await vi.waitFor(async () => expect((await send({ kind: 'vault.snapshot' }) as { sync: { syncing: boolean } }).sync.syncing).toBe(false))
		fetchMock.mockClear()
		expect(await send({ kind: 'vault.snapshot' })).toMatchObject({ items: null, sync: { syncing: false, offline: true } })
		expect(fetchMock).not.toHaveBeenCalled()
	})

	it('does not count a re-read as interaction', async () => {
		await snapshot([])
		await send({ kind: 'vault.snapshot', opened: true })
		const opened = await browser.storage.session.get('lastInteractionAt')
		await new Promise((resolve) => setTimeout(resolve, 5))
		await send({ kind: 'vault.snapshot' })
		expect(await browser.storage.session.get('lastInteractionAt')).toEqual(opened)
	})

	it('does not count a passive re-decrypt as interaction', async () => {
		await snapshot([secretRow({ id: 'a', key: await encrypt('pw') })])
		await send({ kind: 'item.decrypt', ids: ['a'], fields: ['key'] })
		const before = await browser.storage.session.get('lastInteractionAt')
		await new Promise((resolve) => setTimeout(resolve, 5))
		await send({ kind: 'item.decrypt', ids: ['a'], fields: ['key'], passive: true })
		expect(await browser.storage.session.get('lastInteractionAt')).toEqual(before)
	})

	it('does not sync a fresh snapshot', async () => {
		await snapshot([])
		expect(await send({ kind: 'vault.snapshot' })).toMatchObject({ sync: { syncing: false } })
		expect(fetchMock).not.toHaveBeenCalled()
	})

	it('probes a stale snapshot and serves the cache meanwhile', async () => {
		await snapshot([secretRow()], new Date(Date.now() - 20 * 60_000).toISOString())
		const reply = await send({ kind: 'vault.snapshot', opened: true })
		expect(reply).toMatchObject({ items: [{ id: 's1' }], sync: { syncing: true } })
		await vi.waitFor(() => expect(fetchMock.mock.calls.some(([input]) => String(input).includes('sort=updated_at'))).toBe(true))
	})
})

describe('vault.sync', () => {
	it('syncs the unlocked active account and answers its status', async () => {
		// The server is down in every test here.
		expect(await send({ kind: 'vault.sync' })).toMatchObject({ syncing: false, lastError: 'server' })
		expect(fetchMock).toHaveBeenCalled()
	})

	it('answers a status that is not syncing while locked, reaching no server', async () => {
		await lock(accountId)
		expect(await send({ kind: 'vault.sync' })).toEqual({ syncing: false, syncedAt: null, offline: false, lastError: null })
		expect(fetchMock).not.toHaveBeenCalled()
	})
})

describe('item.decrypt', () => {
	it('decrypts the asked fields of a batch without writing storage', async () => {
		await snapshot([
			secretRow({ id: 'a', login: await encrypt('alice@example.com'), key: await encrypt('hunter2') }),
			secretRow({ id: 'b', login: null }),
		])
		const set = vi.spyOn(browser.storage.local, 'set')
		const sessionSet = vi.spyOn(browser.storage.session, 'set')
		expect(await send({ kind: 'item.decrypt', ids: ['a', 'b'], fields: ['login'] })).toEqual({
			ok: true, items: { a: { login: 'alice@example.com' }, b: {} },
		})
		expect(set).not.toHaveBeenCalled()
		// `touch` writes the interaction time and nothing else.
		expect(sessionSet.mock.calls.every(([values]) => Object.keys(values).every((k) => k === 'lastInteractionAt'))).toBe(true)
	})

	it('leaves bad rows out of a batch instead of failing it', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		await snapshot([blockedRow({ id: 'x' }), secretRow({ id: 'bad', login: 'AAAA' }), secretRow({ id: 'good', login: await encrypt('alice') })])
		expect(await send({ kind: 'item.decrypt', ids: ['x', 'bad', 'good'], fields: ['login'] })).toEqual({ ok: true, items: { good: { login: 'alice' } } })
	})

	it('refuses a blocked row', async () => {
		await snapshot([blockedRow({ id: 'x' })])
		expect(await send({ kind: 'item.decrypt', ids: ['x'], fields: ['key'] })).toEqual({ ok: false, error: 'blocked' })
	})

	it('gives a use-only copy its login and refuses everything else', async () => {
		await snapshot([secretRow({ id: 'u', useOnly: true, login: await encrypt('bob'), key: await encrypt('hunter2'), additionalFields: await encrypt('{"PIN":"1234"}') })])
		expect(await send({ kind: 'item.decrypt', ids: ['u'], fields: ['login'] })).toEqual({ ok: true, items: { u: { login: 'bob' } } })
		for (const fields of [['key'], ['additionalFields'], ['login', 'key', 'additionalFields']] as const) {
			expect(await send({ kind: 'item.decrypt', ids: ['u'], fields: [...fields] })).toEqual({ ok: false, error: 'use_only' })
		}
	})

	it('opens a login\'s code field, also for a use-only copy, whose code may be shown', async () => {
		await snapshot([
			secretRow({ id: 'a', login: await encrypt('alice'), totp: await encrypt('JBSWY3DPEHPK3PXP') }),
			secretRow({ id: 'u', useOnly: true, login: await encrypt('bob'), totp: await encrypt('JBSWY3DPEHPK3PXP') }),
		])
		expect(await send({ kind: 'item.decrypt', ids: ['a'], fields: ['login', 'totp'] })).toEqual({ ok: true, items: { a: { login: 'alice', totp: 'JBSWY3DPEHPK3PXP' } } })
		expect(await send({ kind: 'item.decrypt', ids: ['u'], fields: ['login', 'totp'] })).toEqual({ ok: true, items: { u: { login: 'bob', totp: 'JBSWY3DPEHPK3PXP' } } })
	})

	it('reads an empty field as no value rather than failing', async () => {
		await snapshot([secretRow({ id: 'a', login: await encrypt('alice'), totp: '' })])
		expect(await send({ kind: 'item.decrypt', ids: ['a'], fields: ['login', 'totp'] })).toEqual({ ok: true, items: { a: { login: 'alice' } } })
	})

	it('withholds a use-only authenticator\'s seed too', async () => {
		await snapshot([secretRow({ id: 't', useOnly: true, typeId: 't-totp', key: await encrypt('JBSWY3DPEHPK3PXP') })])
		expect(await send({ kind: 'item.decrypt', ids: ['t'], fields: ['key'] })).toEqual({ ok: false, error: 'use_only' })
	})

	it('leaves a use-only copy out of a batch that asks for its value', async () => {
		await snapshot([secretRow({ id: 'u', useOnly: true, key: await encrypt('hunter2') }), secretRow({ id: 'a', key: await encrypt('pw') })])
		const reply = await send({ kind: 'item.decrypt', ids: ['u', 'a'], fields: ['key'] })
		expect(reply).toEqual({ ok: true, items: { a: { key: 'pw' } } })
		expect(JSON.stringify(reply)).not.toContain('hunter2')
	})

	it('refuses while locked', async () => {
		await snapshot([secretRow({ id: 'a', key: await encrypt('hunter2') })])
		await lock(accountId)
		expect(await send({ kind: 'item.decrypt', ids: ['a'], fields: ['key'] })).toEqual({ ok: false, error: 'locked' })
	})

	it('reports ciphertext that does not open', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		await snapshot([secretRow({ id: 'a', key: 'AAAA' })])
		expect(await send({ kind: 'item.decrypt', ids: ['a'], fields: ['key'] })).toEqual({ ok: false, error: 'decrypt_failed' })
	})
})

describe('item.passkeys', () => {
	const credential = (rpId: string, overrides: Record<string, unknown> = {}) => ({
		credentialId: `CRED-${rpId}`, rpId, rpName: `${rpId} site`, userName: `alice@${rpId}`, userDisplayName: 'Alice', userHandle: `HANDLE-${rpId}`,
		privateKey: `PRIVATE-${rpId}`, algorithm: -7, counter: 3, transports: ['internal'], createdAt: '2026-01-05T10:00:00.000Z', ...overrides,
	})
	const passkeysOf = async (entries: unknown) => encrypt(JSON.stringify(entries))
	const secretsIn = /PRIVATE|CRED-|HANDLE-|"counter"|"algorithm"|"transports"|"userDisplayName"/

	it('answers relying party, user name and date per entry, and nothing else', async () => {
		await snapshot([secretRow({ id: 'a', passkeys: await passkeysOf([credential('example.com'), credential('example.org', { rpName: '' })]) })])
		const reply = await send({ kind: 'item.passkeys', id: 'a' })
		expect(reply).toEqual({
			ok: true,
			passkeys: [
				{ rpId: 'example.com', rpName: 'example.com site', userName: 'alice@example.com', createdAt: '2026-01-05T10:00:00.000Z' },
				{ rpId: 'example.org', rpName: '', userName: 'alice@example.org', createdAt: '2026-01-05T10:00:00.000Z' },
			],
		})
		expect(JSON.stringify(reply)).not.toMatch(secretsIn)
	})

	it('falls back to the display name, and answers no date it was not given', async () => {
		await snapshot([secretRow({ id: 'a', passkeys: await passkeysOf([credential('example.com', { userName: '', createdAt: undefined }), credential('example.org', { createdAt: 'soon' })]) })])
		expect(await send({ kind: 'item.passkeys', id: 'a' })).toMatchObject({
			ok: true, passkeys: [{ userName: 'Alice', createdAt: null }, { userName: 'alice@example.org', createdAt: null }],
		})
	})

	it('answers a use-only copy’s too, as metadata only', async () => {
		await snapshot([secretRow({ id: 'u', useOnly: true, passkeys: await passkeysOf([credential('example.com')]) })])
		const reply = await send({ kind: 'item.passkeys', id: 'u' })
		expect(reply).toMatchObject({ ok: true, passkeys: [{ rpId: 'example.com' }] })
		expect(JSON.stringify(reply)).not.toMatch(secretsIn)
	})

	it('marks an entry that does not parse and keeps the others', async () => {
		await snapshot([secretRow({ id: 'a', passkeys: await passkeysOf(['junk', { rpId: 'example.net', privateKey: 'PRIVATE-x' }, credential('example.com')]) })])
		const reply = await send({ kind: 'item.passkeys', id: 'a' })
		expect(reply).toMatchObject({ ok: true, passkeys: [null, null, { rpId: 'example.com' }] })
		expect(JSON.stringify(reply)).not.toMatch(secretsIn)
	})

	it.each([
		['does not decrypt', async () => 'AAAA'],
		['is not an array', async () => passkeysOf(credential('example.com'))],
		['is not JSON', async () => encrypt('{')],
	])('answers unreadable for a field that %s, and nothing of it', async (_, ciphertext) => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		await snapshot([secretRow({ id: 'a', passkeys: await ciphertext() })])
		const reply = await send({ kind: 'item.passkeys', id: 'a' })
		expect(reply).toEqual({ ok: false, error: 'unreadable' })
	})

	it.each([
		['null', async () => null],
		['empty', async () => ''],
		['absent', async () => undefined],
		['the encryption of nothing', async () => encrypt('')],
		['an empty array', async () => passkeysOf([])],
	])('answers none for a field that is %s', async (_, ciphertext) => {
		await snapshot([secretRow({ id: 'a', passkeys: await ciphertext() })])
		expect(await send({ kind: 'item.passkeys', id: 'a' })).toEqual({ ok: true, passkeys: [] })
	})

	it('answers none for a row that is not a login', async () => {
		await snapshot([secretRow({ id: 'n', typeId: 't-note', passkeys: await passkeysOf([credential('example.com')]) })])
		expect(await send({ kind: 'item.passkeys', id: 'n' })).toEqual({ ok: true, passkeys: [] })
	})

	it('refuses a blocked row and one the cache does not hold', async () => {
		await snapshot([blockedRow({ id: 'x' })])
		expect(await send({ kind: 'item.passkeys', id: 'x' })).toEqual({ ok: false, error: 'blocked' })
		expect(await send({ kind: 'item.passkeys', id: 'nope' })).toEqual({ ok: false, error: 'not_found' })
	})

	it('answers nothing about passkeys while locked or logged out', async () => {
		await snapshot([secretRow({ id: 'a', passkeys: await passkeysOf([credential('example.com')]) })])
		await lock(accountId)
		expect(await send({ kind: 'item.passkeys', id: 'a' })).toEqual({ ok: false, error: 'locked' })
		expect(await send({ kind: 'item.passkeys', id: 'nope' })).toEqual({ ok: false, error: 'locked' })
		await markLoggedOut(accountId)
		expect(await send({ kind: 'item.passkeys', id: 'a' })).toEqual({ ok: false, error: 'locked' })
	})

	it('writes nothing to storage and counts a passive re-read as no interaction', async () => {
		await snapshot([secretRow({ id: 'a', passkeys: await passkeysOf([credential('example.com')]) })])
		const set = vi.spyOn(browser.storage.local, 'set')
		await send({ kind: 'item.passkeys', id: 'a' })
		const before = await browser.storage.session.get('lastInteractionAt')
		expect(before.lastInteractionAt).toBeDefined()
		await new Promise((resolve) => setTimeout(resolve, 5))
		await send({ kind: 'item.passkeys', id: 'a', passive: true })
		expect(await browser.storage.session.get('lastInteractionAt')).toEqual(before)
		expect(set).not.toHaveBeenCalled()
		const stored = JSON.stringify({ ...await browser.storage.local.get(null), ...await browser.storage.session.get(null) })
		expect(stored).not.toMatch(/PRIVATE-example|alice@example\.com/)
	})
})

describe('last tab', () => {
	it('defaults to Vault, remembers a tab and forgets it on lock', async () => {
		expect(await readLastTab()).toBe('vault')
		await send({ kind: 'popup.lastTab.set', tab: 'settings' })
		expect(await readLastTab()).toBe('settings')
		await lock(accountId)
		expect(await readLastTab()).toBe('vault')
	})

	it('keeps the last tab in the worker where the browser has no session storage', async () => {
		// @e2e extension-small-items::no-session-storage
		const session = browser.storage.session
		Object.assign(browser.storage, { session: undefined })
		try {
			await send({ kind: 'popup.lastTab.set', tab: 'generator' })
			expect(await readLastTab()).toBe('generator')
			await lock(accountId)
			expect(await readLastTab()).toBe('vault')
		} finally {
			Object.assign(browser.storage, { session })
		}
	})

	it('ignores a tab that does not exist', async () => {
		await send({ kind: 'popup.lastTab.set', tab: 'nope' as never })
		expect(await readLastTab()).toBe('vault')
	})
})

describe('popup.intent', () => {
	it('answers the context menu\'s Add once', async () => {
		setIntent('card')
		expect(await send({ kind: 'popup.intent' })).toEqual({ add: 'card' })
		expect(await send({ kind: 'popup.intent' })).toBeNull()
	})

	it('answers null while locked, and uses the intent up', async () => {
		setIntent('identity')
		await lock(accountId)
		setIntent('identity')
		expect(await send({ kind: 'popup.intent' })).toBeNull()
		await putKey(accountId, toBase64(pemToPkcs8(envelope.privateKeyPem)))
		expect(await send({ kind: 'popup.intent' })).toBeNull()
	})
})

describe('settings', () => {
	it('reads and writes the theme while locked', async () => {
		await lock(accountId)
		expect(await send({ kind: 'settings.get' })).toMatchObject({ theme: 'system' })
		expect(await send({ kind: 'settings.set', patch: { theme: 'dark' } })).toMatchObject({ theme: 'dark' })
		expect(await send({ kind: 'settings.get' })).toMatchObject({ theme: 'dark' })
	})

	it('ignores an invalid theme', async () => {
		await send({ kind: 'settings.set', patch: { theme: 'light' } })
		expect(await send({ kind: 'settings.set', patch: { theme: 'blue' as never } })).toMatchObject({ theme: 'light' })
	})

	it('does not count a read as interaction', async () => {
		await send({ kind: 'settings.set', patch: { theme: 'light' } })
		const before = await browser.storage.session.get('lastInteractionAt')
		await new Promise((resolve) => setTimeout(resolve, 5))
		await send({ kind: 'settings.get' })
		expect(await browser.storage.session.get('lastInteractionAt')).toEqual(before)
	})
})

describe('default password manager', () => {
	beforeEach(() => {
		vi.spyOn(browser.permissions, 'contains').mockImplementation(async () => false)
	})

	it('answers its state while locked, without counting the read as interaction', async () => {
		await lock(accountId)
		const before = await browser.storage.session.get('lastInteractionAt')
		await new Promise((resolve) => setTimeout(resolve, 5))
		expect(await send({ kind: 'defaultManager.get' })).toBe('off')
		expect(await browser.storage.session.get('lastInteractionAt')).toEqual(before)
		expect(await send({ kind: 'defaultManager.enable' })).toBe('off')
	})

	it('gives the permission back on disable', async () => {
		const remove = vi.spyOn(browser.permissions, 'remove').mockImplementation(async () => true)
		expect(await send({ kind: 'defaultManager.disable' })).toBe('off')
		expect(remove).toHaveBeenCalledWith({ permissions: ['privacy'] })
	})
})

describe('account settings', () => {
	afterEach(() => {
		Object.assign(browser, { commands: undefined })
	})

	const shortcuts = (commands: Array<{ name?: string; shortcut?: string }>) =>
		Object.assign(browser, { commands: { getAll: vi.fn(async () => commands) } })

	it('answers the stored values, the policy and the account around them', async () => {
		expect(await send({ kind: 'account.settings.get', accountId })).toEqual({
			accountId,
			values: DEFAULT_SETTINGS,
			effectiveTimeout: 15,
			maxIdleMinutes: null,
			exportDisabled: false,
			pin: false,
			autofillFeatures: ['pageLoad', 'uriMatch', 'inlineSuggestions', 'contextMenu', 'savePrompts', 'passkeys', 'cards', 'identities'],
			shortcut: null,
			serverUrl: 'https://cloud.example.org',
			webAppUrl: 'https://cloud.example.org/index.php/apps/keepiq/',
			keepiqVersion: '0.3.12',
		})
	})

	it('answers the stored timeout and the one the organisation maximum leaves', async () => {
		await writeSettings(accountId, { vaultTimeout: 240 })
		await patchAccountPolicy(accountId, { maxIdleMinutes: 30, exportDisabled: true })
		expect(await send({ kind: 'account.settings.get', accountId })).toMatchObject({
			values: { vaultTimeout: 240 }, effectiveTimeout: 30, maxIdleMinutes: 30, exportDisabled: true,
		})
	})

	it('answers no Keepiq version for an account that never stored one', async () => {
		await updateAccount(accountId, { keepiqVersion: undefined })
		expect(await send({ kind: 'account.settings.get', accountId })).toMatchObject({ keepiqVersion: null })
	})

	it.each<[string, Array<{ name?: string; shortcut?: string }>, string | null]>([
		['its shortcut', [{ name: '_execute_action', shortcut: 'Alt+K' }, { name: 'autofill_login', shortcut: 'Ctrl+Shift+L' }], 'Ctrl+Shift+L'],
		['none when the user removed it', [{ name: 'autofill_login', shortcut: '' }], null],
		['none when the manifest declares no such command', [{ name: '_execute_action', shortcut: 'Alt+K' }], null],
	])('answers for the autofill_login command %s', async (_, commands, shortcut) => {
		shortcuts(commands)
		expect(await send({ kind: 'account.settings.get', accountId })).toMatchObject({ shortcut })
	})

	it('answers null for an unknown account or none', async () => {
		expect(await send({ kind: 'account.settings.get', accountId: 'another' })).toBeNull()
		expect(await send({ kind: 'account.settings.get' } as never)).toBeNull()
		expect(await send({ kind: 'account.settings.set', accountId: 'another', patch: { askToAdd: false } })).toBeNull()
		expect(await browser.storage.local.get(settingsKey('another'))).toEqual({})
	})

	it('patches the valid keys and answers a fresh snapshot', async () => {
		await writeSettings(accountId, { clearClipboardMs: 20_000 })
		expect(await send({ kind: 'account.settings.set', accountId, patch: { vaultTimeout: 60, uriMatch: 'fuzzy' as never } })).toMatchObject({
			values: { vaultTimeout: 60, clearClipboardMs: 20_000, uriMatch: 'baseDomain' },
			effectiveTimeout: 60,
		})
	})

	it('forgets the passkeys the inline list offers when passkeys are turned off', async () => {
		await send({ kind: 'account.settings.set', accountId, patch: { askPasskeys: true, askToAdd: false } })
		expect(forgetOfferedPasskeys).not.toHaveBeenCalled()
		await send({ kind: 'account.settings.set', accountId, patch: { askPasskeys: false } })
		expect(forgetOfferedPasskeys).toHaveBeenCalledTimes(1)
	})

	it('moves the Never key onto disk with the timeout', async () => {
		await send({ kind: 'account.settings.set', accountId, patch: { vaultTimeout: 'never' } })
		expect((await browser.storage.local.get(neverLockKey(accountId)))[neverLockKey(accountId)]).toBe(toBase64(pemToPkcs8(envelope.privateKeyPem)))
	})

	it.each([
		['with the idle API', { onStateChanged: {} }, 'onSystemLock'],
		['without it, as on Safari, keeping the rest of the patch', undefined, 15],
	])('takes On system lock only %s', async (_, idle, stored) => {
		const before = (browser as { idle?: unknown }).idle
		Object.assign(browser, { idle })
		onTestFinished(() => {
			Object.assign(browser, { idle: before })
		})
		await send({ kind: 'account.settings.set', accountId, patch: { vaultTimeout: 'onSystemLock', askToAdd: false } })
		expect(await readSettings(accountId)).toMatchObject({ vaultTimeout: stored, askToAdd: false })
	})

	it.each<[string, () => Promise<unknown>]>([
		['locked', () => lock(accountId)],
		['logged out', () => markLoggedOut(accountId)],
	])('refuses a change while the account is %s, writing nothing', async (_, leave) => {
		await leave()
		expect(await send({ kind: 'account.settings.set', accountId, patch: { vaultTimeout: 'never' } })).toBe('locked')
		expect((await readSettings(accountId)).vaultTimeout).toBe(15)
	})

	it('counts a change as interaction, and a read not', async () => {
		await send({ kind: 'account.settings.set', accountId, patch: { askToAdd: false } })
		const before = await browser.storage.session.get('lastInteractionAt')
		await new Promise((resolve) => setTimeout(resolve, 5))
		await send({ kind: 'account.settings.get', accountId })
		expect(await browser.storage.session.get('lastInteractionAt')).toEqual(before)
		await send({ kind: 'pin.remove', accountId })
		expect(await browser.storage.session.get('lastInteractionAt')).not.toEqual(before)
	})
})

describe('PIN', () => {
	it('sets a PIN after the master password and reports it while either copy exists', async () => {
		expect(await send({ kind: 'pin.set', accountId, pin: '246813', masterPassword: envelope.password })).toEqual({ ok: true })
		expect(await send({ kind: 'account.settings.get', accountId })).toMatchObject({ pin: true })
		await browser.storage.session.clear()
		expect(await hasSeal(accountId)).toBe(true)
		expect(await send({ kind: 'account.settings.get', accountId })).toMatchObject({ pin: true })
	})

	it.each<[string, string, string, string]>([
		['a wrong master password', '246813', envelope.wrongPassword, 'invalid_master_password'],
		['a PIN under six characters', '24681', envelope.password, 'pin_too_short'],
	])('refuses %s', async (_, pin, masterPassword, code) => {
		expect(await send({ kind: 'pin.set', accountId, pin, masterPassword })).toEqual({ ok: false, code })
		expect(await hasPin(accountId)).toBe(false)
	})

	it('refuses a locked or unknown account', async () => {
		await lock(accountId)
		expect(await send({ kind: 'pin.set', accountId, pin: '246813', masterPassword: envelope.password })).toEqual({ ok: false, code: 'locked' })
		expect(await send({ kind: 'pin.set', accountId: 'another', pin: '246813', masterPassword: envelope.password })).toEqual({ ok: false, code: 'locked' })
	})

	it('removes both copies of the PIN', async () => {
		await send({ kind: 'pin.set', accountId, pin: '246813', masterPassword: envelope.password })
		expect(await send({ kind: 'pin.remove', accountId })).toBeNull()
		expect(await hasPin(accountId)).toBe(false)
		expect(await hasSeal(accountId)).toBe(false)
		expect(await send({ kind: 'account.settings.get', accountId })).toMatchObject({ pin: false })
	})
})

describe('vault writes', () => {
	it.each<[string | undefined, string | null]>([
		[undefined, 'login'],
		['note', 'note'],
		['nonexistent', null],
		['passkey', null],
	])('answers the extension\'s default type (%s) as %s, and the folder notice flag', async (defaultItemType, defaultSecretType) => {
		await snapshot([])
		if (defaultItemType) await writeSettings(accountId, { defaultItemType })
		expect(await send({ kind: 'vault.snapshot' })).toMatchObject({ defaultSecretType, folderNoticeDismissed: false })
		expect(await send({ kind: 'folder.dismissNotice', accountId })).toBeNull()
		expect(await send({ kind: 'vault.snapshot' })).toMatchObject({ folderNoticeDismissed: true })
	})

	it('forgets the dismissed notice with the account', async () => {
		await send({ kind: 'folder.dismissNotice', accountId })
		await removeAccount(accountId)
		expect(await browser.storage.local.get(folderNoticeKey(accountId))).toEqual({})
	})

	it('routes a write to the server', async () => {
		fetchMock.mockResolvedValue(new Response(JSON.stringify({ message: 'Folder is not empty' }), { status: 409 }))
		expect(await send({ kind: 'folder.delete', accountId, id: 'f1', plan: { mode: 'plain' } })).toEqual({ ok: false, error: { code: 'conflict' } })
		expect(String(fetchMock.mock.calls[0]![0])).toBe('https://cloud.example.org/index.php/apps/keepiq/api/v1/folders/f1')
	})

	it('refuses a write meant for an account that is no longer active, without a request', async () => {
		expect(await send({ kind: 'item.delete', accountId: 'another', id: 's1' })).toEqual({ ok: false, error: { code: 'account_changed' } })
		expect(await send({ kind: 'folder.dismissNotice', accountId: 'another' })).toBeNull()
		expect(fetchMock).not.toHaveBeenCalled()
		expect(await browser.storage.local.get(folderNoticeKey(accountId))).toEqual({})
	})

	it('refuses a write that names no account', async () => {
		expect(await send({ kind: 'item.delete', id: 's1' } as never)).toEqual({ ok: false, error: { code: 'invalid' } })
		expect(fetchMock).not.toHaveBeenCalled()
	})

	it('answers item.editable from the item\'s write-context', async () => {
		fetchMock.mockResolvedValue(new Response(JSON.stringify({ sourceSecretId: 'src', effectiveGrade: 'read', ownerCertificate: null, sourceUpdatedAt: null })))
		expect(await send({ kind: 'item.editable', accountId, id: 's1' })).toEqual({ ok: true, value: { editable: false } })
		expect(String(fetchMock.mock.calls[0]![0])).toBe('https://cloud.example.org/index.php/apps/keepiq/api/v1/secrets/s1/write-context')
	})

	describe('item.update', () => {
		const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status })
		const bob = { shareId: 'fs-bob', recipientCloudId: 'bob@cloud.partner.example' }
		/** Item `s1`, shared with a partner when `partner`, whose instance does not answer. */
		async function serve(partner: boolean) {
			const row = secretRow({ key: await encrypt('pw') })
			await snapshot([row])
			fetchMock.mockImplementation(async (input, init) => {
				const path = new URL(String(input)).pathname.replace('/index.php/apps/keepiq', '')
				const body = init?.body ? JSON.parse(String(init.body)) as { federated: unknown[]; suspend: unknown[] } : undefined
				if (path === '/api/v1/secrets/s1') return json(row)
				if (path === '/api/v1/secrets/s1/write-context') return json({ sourceSecretId: 's1', effectiveGrade: 'owner', ownerCertificate: envelope.certificatePem, sourceUpdatedAt: row.updatedAt })
				if (path === '/api/v1/secrets/s1/share-save') {
					return partner && body!.federated.length + body!.suspend.length === 0
						? json({ error: 'incomplete', copies: { required: [] }, federated: { required: [bob] } }, 409)
						: json({ secret: row, federated: { ownerOnly: false } })
				}
				if (path === '/api/v1/federation/recipient-certificate') return json({ message: 'partner_unreachable' }, 502)
				if (path === '/api/v1/suites') return json([suiteRow])
				if (path === '/api/v1/offline/manifest') return json({ suite: suiteRow, secrets: [row], folders: [folderRow()], types: typeRows, syncedAt: '' })
				return json({ message: 'Unavailable' }, 503)
			})
			vi.spyOn(console, 'error').mockImplementation(() => {})
			const opened = await send({ kind: 'item.fetch', accountId, id: 's1', purpose: 'edit' })
			return { row, record: opened.ok ? opened.value.recordId : undefined }
		}

		it.each([
			['its edit fetch\'s record, which it uses up', (record: string | undefined) => record, 0],
			['a record that is not a string as none, and still saves', () => 5, 1],
		])('passes a save %s', async (_, named, left) => {
			const { row, record } = await serve(false)
			expect(await send({ kind: 'item.update', accountId, id: 's1', patch: { key: 'new' }, baseUpdatedAt: row.updatedAt, recordId: named(record) } as never)).toMatchObject({ ok: true })
			expect(JSON.parse(await sessionValues.get(editOpenedKey(accountId)) ?? '[]')).toHaveLength(left)
		})

		it.each([
			['a list of share ids', ['fs-bob'], { ok: true }],
			['one share id that is not in a list', 'fs-bob', { ok: false, error: { code: 'partner_unreachable', partners: [{ shareId: 'fs-bob', cloudId: bob.recipientCloudId }] } }],
			['a list holding other than share ids', ['fs-bob', 5], { ok: false, error: { code: 'partner_unreachable' } }],
		])('passes the partners to save without as %s, dropping anything else', async (_, withoutUnreachable, reply) => {
			const { row, record } = await serve(true)
			expect(await send({ kind: 'item.update', accountId, id: 's1', patch: { key: 'new' }, baseUpdatedAt: row.updatedAt, recordId: record, withoutUnreachable } as never)).toMatchObject(reply)
		})
	})
})

describe('clipboard.copied', () => {
	it.each<[string, number | undefined, number]>([
		['the default delay', undefined, 30_000],
		['the stored delay', 20_000, 20_000],
		['the default delay for an invalid one', 15_000, 30_000],
	])('schedules the clear with %s', async (_, clearClipboardMs, delay) => {
		if (clearClipboardMs !== undefined) await browser.storage.local.set({ [settingsKey(accountId)]: { clearClipboardMs } })
		const before = Date.now()
		await send({ kind: 'clipboard.copied' })
		const { scheduledTime } = (await browser.alarms.get(CLIPBOARD_ALARM))!
		expect(scheduledTime).toBeGreaterThanOrEqual(before + delay)
		expect(scheduledTime).toBeLessThanOrEqual(Date.now() + delay)
	})

	it('schedules nothing when the delay is never', async () => {
		await browser.storage.local.set({ [settingsKey(accountId)]: { vaultTimeout: 15, vaultTimeoutAction: 'lock', clearClipboardMs: 0 } })
		await send({ kind: 'clipboard.copied' })
		expect(await browser.alarms.get(CLIPBOARD_ALARM)).toBeUndefined()
	})

	it.each<[string, unknown, number | undefined]>([
		['a count', 8, 8],
		['zero', 0, 0],
		['a negative count', -1, undefined],
		['a fraction', 1.5, undefined],
		['text', '8', undefined],
		['no count', undefined, undefined],
	])('keeps Safari\'s count only when it is a non-negative integer: %s', async (_, changeCount, kept) => {
		vi.stubEnv('BROWSER', 'safari')
		onTestFinished(() => {
			vi.unstubAllEnvs()
		})
		await browser.storage.session.set({ [CLIPBOARD_COUNT_KEY]: 3 })
		await send({ kind: 'clipboard.copied', changeCount } as never)
		expect((await browser.storage.session.get(CLIPBOARD_COUNT_KEY))[CLIPBOARD_COUNT_KEY]).toBe(kept)
		expect(await browser.alarms.get(CLIPBOARD_ALARM)).toBeDefined()
	})
})

describe('popup.popout', () => {
	it('opens the popup page in a window with the tab it came from', async () => {
		const create = vi.spyOn(browser.windows, 'create').mockResolvedValue({} as never)
		await send({ kind: 'popup.popout', tabId: 42 })
		expect(create).toHaveBeenCalledWith(expect.objectContaining({ type: 'popup', width: 380, height: 630 }))
		expect(create.mock.calls[0]![0]!.url).toMatch(/\/popup\.html\?popout=1&tabId=42$/)
	})

	it('gives a later close no grace when the window did not open', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		vi.spyOn(browser.windows, 'create').mockRejectedValue(new Error('No window'))
		await writeSettings(accountId, { vaultTimeout: 'immediately', vaultTimeoutAction: 'lock' })
		onPopupOpened()
		expect(await send({ kind: 'popup.popout', tabId: 42 })).toBeUndefined()
		// With the grace still set, this close would wait on a timer that never fires.
		vi.useFakeTimers({ toFake: ['setTimeout'] })
		try {
			await onPopupClosed()
			expect(await hasKey(accountId)).toBe(false)
		} finally {
			vi.useRealTimers()
		}
	})
})

describe('generator', () => {
	const policy: GeneratorPolicy = { minLength: 16, requireUpper: true, requireLower: false, requireDigit: false, requireSymbol: false, allowPassphrase: false }
	const interaction = async () => (await browser.storage.session.get('lastInteractionAt')).lastInteractionAt

	it('answers the stored options, the cached policy and the account email, also while locked', async () => {
		await updateAccount(accountId, { email: 'alice@example.org' })
		await writePolicy(accountId, policy)
		expect(await send({ kind: 'generator.context', accountId })).toEqual({ options: defaultOptions(), policy, accountEmail: 'alice@example.org' })
		await lock(accountId)
		expect(await send({ kind: 'generator.context', accountId })).toMatchObject({ policy })
	})

	it('saves options as sanitize leaves them', async () => {
		const options = { ...defaultOptions(), tab: 'passphrase' as const, password: { ...defaultOptions().password, length: 500 } }
		expect(await send({ kind: 'generator.saveOptions', accountId, options })).toMatchObject({ tab: 'passphrase', password: { length: 128 } })
		expect(await send({ kind: 'generator.context', accountId })).toMatchObject({ options: { tab: 'passphrase', password: { length: 128 } } })
	})

	it('adds, lists and clears history', async () => {
		await send({ kind: 'generator.history.add', accountId, entry: { value: 'one', kind: 'password' } })
		expect(await send({ kind: 'generator.history.add', accountId, entry: { value: 'two', kind: 'username' } })).toMatchObject([{ value: 'two' }, { value: 'one' }])
		expect(await send({ kind: 'generator.history.list', accountId })).toHaveLength(2)
		expect(await send({ kind: 'generator.history.clear', accountId })).toBeNull()
		expect(await send({ kind: 'generator.history.list', accountId })).toEqual([])
	})

	describe('while locked', () => {
		const unlockAgain = () => putKey(accountId, toBase64(pemToPkcs8(envelope.privateKeyPem)))
		const sealed = async (id = accountId) => (await browser.storage.session.get(generatorSealedKey(id)))[generatorSealedKey(id)] as string | undefined
		const add = (value: string, id = accountId) => send({ kind: 'generator.history.add', accountId: id, entry: { value, kind: 'password' } })
		const listed = async () => (await send({ kind: 'generator.history.list', accountId })).map((entry) => entry.value)

		// What an unlock leaves; the tests put the key in place without one.
		beforeEach(async () => {
			await browser.storage.local.set({ [provenCertificateKey(accountId)]: suiteRow.certificate })
		})

		it('records but shows nothing and does not clear, until the unlock', async () => {
			await lock(accountId)
			expect(await add('one')).toEqual([])
			expect(await send({ kind: 'generator.history.add', accountId, entry: { value: 'two', kind: 'username' } })).toEqual([])
			expect(await add('')).toEqual([])
			expect(await send({ kind: 'generator.history.list', accountId })).toEqual([])
			expect(await send({ kind: 'generator.history.clear', accountId })).toBeNull()
			await unlockAgain()
			expect(await listed()).toEqual(['two', 'one'])
		})

		it('stores the value only sealed, never in plaintext', async () => {
			await lock(accountId)
			await add('Locked-S3cret')
			const everything = JSON.stringify([await browser.storage.session.get(null), await browser.storage.local.get(null)])
			expect(everything).not.toContain('Locked-S3cret')
			expect(JSON.parse((await sealed())!)).toHaveLength(1)
		})

		it('merges the sealed values into the history by time on the first list after the unlock, and removes them', async () => {
			await lock(accountId)
			await add('locked')
			await unlockAgain()
			await addHistory(accountId, { value: 'older', kind: 'password' }, undefined, new Date('2000-01-01T00:00:00Z'))
			await addHistory(accountId, { value: 'newer', kind: 'password' }, undefined, new Date('2999-01-01T00:00:00Z'))
			expect(await listed()).toEqual(['newer', 'locked', 'older'])
			expect(await sealed()).toBeUndefined()
			expect(await listed()).toEqual(['newer', 'locked', 'older'])
		})

		it('opens the sealed values on the first add after the unlock too', async () => {
			await lock(accountId)
			await add('locked')
			await unlockAgain()
			expect((await add('after')).map((entry) => entry.value)).toEqual(['after', 'locked'])
			expect(await sealed()).toBeUndefined()
		})

		it('drops a sealed value that does not open and lists the rest', async () => {
			await lock(accountId)
			await add('good')
			const notAnEntry = await rsaEncrypt('{"value":1}', await importPublicKey(suiteRow.certificate))
			await sessionValues.set({ [generatorSealedKey(accountId)]: JSON.stringify(['garbage', 42, notAnEntry, ...JSON.parse((await sealed())!)]) })
			await unlockAgain()
			expect(await listed()).toEqual(['good'])
		})

		it('keeps the sealed values through Lock all and a suite recheck, and drops them at the lock after the unlock', async () => {
			await lock(accountId)
			await add('kept')
			await lockAll()
			// The master password changed in the web app: a new suite epoch, the same key pair.
			expect(await checkSuite(accountId, { ...suiteRow, unlockKeyEpoch: 2 })).toBe(true)
			await unlockAgain()
			expect(await listed()).toEqual(['kept'])

			await lock(accountId)
			await add('dropped')
			await unlockAgain()
			await lock(accountId)
			expect(await sealed()).toBeUndefined()
			await unlockAgain()
			expect(await listed()).toEqual([])
		})

		it('keeps what was sealed when the sync after the unlock finds the master password changed', async () => {
			await lock(accountId)
			await add('signed-up-with')
			// The old master password still opens the stale cached suite.
			await unlockAgain()
			// The same key pair under a new epoch.
			expect(await checkSuite(accountId, { ...suiteRow, unlockKeyEpoch: 2 })).toBe(true)
			await unlockAgain()
			expect(await listed()).toEqual(['signed-up-with'])
		})

		it('keeps two lock screen adds that arrive at once', async () => {
			await lock(accountId)
			// Slow reads, as the browser's are, so the two adds overlap.
			const get = browser.storage.session.get.bind(browser.storage.session)
			vi.spyOn(browser.storage.session, 'get').mockImplementation(async (keys) => {
				const values = await get(keys)
				await new Promise((resolve) => setTimeout(resolve, 5))
				return values
			})
			await Promise.all([add('one'), add('two')])
			await unlockAgain()
			expect((await listed()).sort()).toEqual(['one', 'two'])
		})

		it.each([
			['a logout', (id: string) => markLoggedOut(id)],
			['the account removal', (id: string) => removeAccount(id)],
			['the two-factor block', (id: string) => blockUnlock(id)],
		])('removes the sealed values on %s', async (_, end) => {
			await lock(accountId)
			await add('gone')
			await end(accountId)
			expect(await sealed()).toBeUndefined()
		})

		it('clears the sealed values with the history after the unlock', async () => {
			await lock(accountId)
			await add('cleared')
			await unlockAgain()
			expect(await send({ kind: 'generator.history.clear', accountId })).toBeNull()
			expect(await sealed()).toBeUndefined()
			expect(await listed()).toEqual([])
		})

		it('records nothing without a proven certificate', async () => {
			await lock(accountId)
			await browser.storage.local.remove(provenCertificateKey(accountId))
			expect(await add('lost')).toEqual([])
			expect(await sealed()).toBeUndefined()
		})

		it('lists no plaintext history found while locked', async () => {
			await lock(accountId)
			await sessionValues.set({ [generatorHistoryKey(accountId)]: JSON.stringify([{ value: 'planted', kind: 'password', createdAt: new Date().toISOString() }]) })
			expect(await send({ kind: 'generator.history.list', accountId })).toEqual([])
			expect(await add('')).toEqual([])
		})

		it('seals nothing for an add that a logout overtakes, at any point', async () => {
			await lock(accountId)
			const hits: number[] = []
			for (let ticks = 0; ticks < 300; ticks++) {
				await updateAccount(accountId, { appPassword: 'pw', revoked: false })
				await browser.storage.local.set({ [provenCertificateKey(accountId)]: suiteRow.certificate })
				const request = add('sealed')
				const logout = (async () => {
					for (let i = 0; i < ticks; i++) await Promise.resolve()
					await markLoggedOut(accountId)
				})()
				await Promise.all([request, logout])
				if (await sealed() !== undefined) hits.push(ticks)
			}
			expect(hits).toEqual([])
		})

		it('writes no history for a merge that a lock overtakes, at any point', async () => {
			const hits: number[] = []
			for (let ticks = 0; ticks < 200; ticks++) {
				await lock(accountId)
				await add('locked')
				await unlockAgain()
				const list = send({ kind: 'generator.history.list', accountId })
				const locked = (async () => {
					for (let i = 0; i < ticks; i++) await Promise.resolve()
					await lock(accountId)
				})()
				await Promise.all([list, locked])
				const left = JSON.stringify(await browser.storage.session.get([generatorHistoryKey(accountId), generatorSealedKey(accountId)]))
				if (left !== '{}') hits.push(ticks)
			}
			expect(hits).toEqual([])
		})
	})

	it('ignores an entry that is not a generated value', async () => {
		await send({ kind: 'generator.history.add', accountId, entry: { value: '', kind: 'password' } })
		await send({ kind: 'generator.history.add', accountId, entry: { value: 'x', kind: 'pin' as never } })
		await send({ kind: 'generator.history.add', accountId, entry: undefined as never })
		expect(await send({ kind: 'generator.history.list', accountId })).toEqual([])
	})

	it('refuses an account that is not the active one, writing nothing', async () => {
		const other = 'another'
		expect(await send({ kind: 'generator.context', accountId: other })).toBeNull()
		expect(await send({ kind: 'generator.saveOptions', accountId: other, options: defaultOptions() })).toBeNull()
		expect(await send({ kind: 'generator.history.add', accountId: other, entry: { value: 'one', kind: 'password' } })).toEqual([])
		expect(await send({ kind: 'generator.history.list', accountId: other })).toEqual([])
		await send({ kind: 'generator.history.add', accountId, entry: { value: 'mine', kind: 'password' } })
		expect(await send({ kind: 'generator.history.clear', accountId: other })).toBeNull()
		expect(await send({ kind: 'generator.history.list', accountId })).toHaveLength(1)
		expect(Object.keys(await browser.storage.local.get(null)).filter((key) => key.startsWith('generator'))).toEqual([])
	})

	it('refuses a logged out account, so a stale pop-out writes nothing after the logout', async () => {
		await markLoggedOut(accountId)
		expect(await send({ kind: 'generator.context', accountId })).toBeNull()
		expect(await send({ kind: 'generator.saveOptions', accountId, options: defaultOptions() })).toBeNull()
		expect(await send({ kind: 'generator.history.add', accountId, entry: { value: 'one', kind: 'password' } })).toEqual([])
		expect(await browser.storage.session.get('generatorHistory.' + accountId)).toEqual({})
		expect(Object.keys(await browser.storage.local.get(null)).filter((key) => key.startsWith('generator'))).toEqual([])
	})

	it('does not count a message naming another account as interaction', async () => {
		await send({ kind: 'generator.history.add', accountId, entry: { value: 'one', kind: 'password' } })
		const before = await interaction()
		await new Promise((resolve) => setTimeout(resolve, 5))
		await send({ kind: 'generator.history.add', accountId: 'another', entry: { value: 'two', kind: 'password' } })
		await send({ kind: 'generator.saveOptions', accountId: 'another', options: defaultOptions() })
		expect(await interaction()).toEqual(before)
	})

	it('counts using the generator as interaction only while the active account is unlocked', async () => {
		await send({ kind: 'generator.history.add', accountId, entry: { value: 'one', kind: 'password' } })
		const unlocked = await interaction()
		await new Promise((resolve) => setTimeout(resolve, 5))
		await send({ kind: 'generator.context', accountId })
		expect(await interaction()).toEqual(unlocked)
		await send({ kind: 'generator.history.add', accountId, entry: { value: 'two', kind: 'password' } })
		expect(Number(await interaction())).toBeGreaterThan(Number(unlocked))

		// A locked account on the lock screen must not keep the other, unlocked one from timing out.
		const locked = (await addAccount({
			serverUrl: 'https://cloud.example.org', uid: 'bob', loginName: 'bob', displayName: 'Bob', email: null, avatarDataUrl: null, appPassword: 'pw', keepiqVersion: '0.3.12',
		}, { ...suiteRow })).id
		const before = await interaction()
		await new Promise((resolve) => setTimeout(resolve, 5))
		await send({ kind: 'generator.saveOptions', accountId: locked, options: defaultOptions() })
		await send({ kind: 'generator.history.add', accountId: locked, entry: { value: 'three', kind: 'password' } })
		expect(await interaction()).toEqual(before)
		expect(await hasKey(accountId)).toBe(true)
		// The unlocked account is not the active one, so its history is not listed either.
		expect(await send({ kind: 'generator.history.list', accountId })).toEqual([])
	})

	it('counts Copy as interaction only while the active account is unlocked', async () => {
		await send({ kind: 'clipboard.copied' })
		const unlocked = await interaction()
		expect(unlocked).toBeDefined()
		// Copy on a locked account's lock screen must not keep the other, unlocked one from timing out.
		await addAccount({
			serverUrl: 'https://cloud.example.org', uid: 'bob', loginName: 'bob', displayName: 'Bob', email: null, avatarDataUrl: null, appPassword: 'pw', keepiqVersion: '0.3.12',
		}, { ...suiteRow })
		await new Promise((resolve) => setTimeout(resolve, 5))
		await send({ kind: 'clipboard.copied' })
		expect(await interaction()).toEqual(unlocked)
		expect(await browser.alarms.get(CLIPBOARD_ALARM)).toBeDefined()
	})

	it('writes no history for an add that a logout overtakes, at any point', async () => {
		const hits: number[] = []
		for (let ticks = 0; ticks < 300; ticks++) {
			await updateAccount(accountId, { appPassword: 'pw', revoked: false })
			await putKey(accountId, toBase64(pemToPkcs8(envelope.privateKeyPem)))
			const add = send({ kind: 'generator.history.add', accountId, entry: { value: 'secret', kind: 'password' } })
			const logout = (async () => {
				for (let i = 0; i < ticks; i++) await Promise.resolve()
				await markLoggedOut(accountId)
			})()
			await Promise.all([add, logout])
			const key = 'generatorHistory.' + accountId
			if ((await browser.storage.session.get(key))[key] !== undefined) hits.push(ticks)
		}
		expect(hits).toEqual([])
	})
})

describe('send', () => {
	const interaction = async () => (await browser.storage.session.get('lastInteractionAt')).lastInteractionAt

	it('routes a send request to the server and counts it as interaction', async () => {
		await send({ kind: 'settings.get' })
		const before = await interaction()
		await new Promise((resolve) => setTimeout(resolve, 5))
		fetchMock.mockResolvedValue(new Response(JSON.stringify({ revoked: true })))
		expect(await send({ kind: 'send.delete', accountId, id: 'b9c1' })).toEqual({ ok: true, value: null })
		expect(String(fetchMock.mock.calls[0]![0])).toBe('https://cloud.example.org/index.php/apps/keepiq/api/v1/sends/b9c1')
		expect(Number(await interaction())).toBeGreaterThan(Number(before ?? 0))
	})

	it('routes send.list and send.create to the server', async () => {
		const row = { id: 'b9c1', token: 'f'.repeat(64), payloadType: 'text', hasPassword: false, maxViews: 1, viewCount: 0, remainingViews: 1, expiresAt: null, createdAt: '2026-10-22T10:00:00+00:00' }
		fetchMock.mockImplementation(async (_input, init) => new Response(JSON.stringify(init?.method === 'POST' ? row : [row]), { status: init?.method === 'POST' ? 201 : 200 }))
		expect(await send({ kind: 'send.list', accountId })).toEqual({ ok: true, value: { sends: [row], passwordProtection: true } })
		const created = await send({ kind: 'send.create', accountId, input: { payloadType: 'text', content: 'hello', maxViews: 1, ttlSeconds: 3600 } })
		expect(created).toMatchObject({ ok: true, value: { row, link: expect.stringMatching(/\/public\/send\/f{64}#k=[\w-]{43}$/) } })
		expect(fetchMock.mock.calls.map(([input, init]) => `${init?.method ?? 'GET'} ${String(input)}`)).toEqual([
			'GET https://cloud.example.org/index.php/apps/keepiq/api/v1/sends',
			'POST https://cloud.example.org/index.php/apps/keepiq/api/v1/sends',
		])
	})

	it('refuses a send request that names no account, or another, without a request', async () => {
		expect(await send({ kind: 'send.list' } as never)).toEqual({ ok: false, error: { code: 'invalid' } })
		expect(await send({ kind: 'send.list', accountId: 'another' })).toEqual({ ok: false, error: { code: 'account_changed' } })
		expect(fetchMock).not.toHaveBeenCalled()
	})
})

describe('a request kind this background does not know', () => {
	it.each(['item.bogus', 'folder.bogus', 'constructor', 'toString', '__proto__', 'generator.bogus', 'generator.constructor'])('answers %s with nothing, sending no request', async (kind) => {
		expect(await handlePopupRequest({ kind, accountId } as unknown as HandledRequest)).toBeUndefined()
		expect(fetchMock).not.toHaveBeenCalled()
	})
})

describe('what counts as interaction', () => {
	async function touches(message: HandledRequest): Promise<boolean> {
		await browser.storage.session.remove('lastInteractionAt')
		await handlePopupRequest(message)
		return (await browser.storage.session.get('lastInteractionAt')).lastInteractionAt !== undefined
	}

	it.each<[string, HandledRequest, boolean]>([
		['settings.get', { kind: 'settings.get' }, false],
		['account.settings.get', { kind: 'account.settings.get', accountId: 'x' } as HandledRequest, false],
		['defaultManager.get', { kind: 'defaultManager.get' }, false],
		['popup.intent', { kind: 'popup.intent' }, false],
		['vault.snapshot on open', { kind: 'vault.snapshot', opened: true }, true],
		['vault.snapshot re-read', { kind: 'vault.snapshot' }, false],
		['item.decrypt', { kind: 'item.decrypt', ids: [], fields: ['key'] }, true],
		['item.decrypt passive', { kind: 'item.decrypt', ids: [], fields: ['key'], passive: true }, false],
		['item.passkeys', { kind: 'item.passkeys', id: 'nope' }, true],
		['item.passkeys passive', { kind: 'item.passkeys', id: 'nope', passive: true }, false],
		['popup.lastTab.set', { kind: 'popup.lastTab.set', tab: 'vault' } as HandledRequest, true],
	])('%s → %s', async (_name, message, expected) => {
		await snapshot([])
		expect(await touches(message)).toBe(expected)
	})

	it('counts a copy only while the vault is unlocked', async () => {
		await snapshot([])
		expect(await touches({ kind: 'clipboard.copied', changeCount: 1 } as HandledRequest)).toBe(true)
		await lock(accountId)
		expect(await touches({ kind: 'clipboard.copied', changeCount: 1 } as HandledRequest)).toBe(false)
	})

	it('answers undefined and logs a request that throws', async () => {
		const error = vi.spyOn(console, 'error').mockImplementation(() => {})
		vi.spyOn(browser.storage.local, 'get').mockRejectedValue(new Error('disk'))
		expect(await handlePopupRequest({ kind: 'settings.get' })).toBeUndefined()
		expect(error).toHaveBeenCalledWith('[keepiq]', 'settings.get', expect.any(Error))
	})
})
