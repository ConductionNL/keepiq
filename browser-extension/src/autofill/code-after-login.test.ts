import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fakeBrowser } from 'wxt/testing/fake-browser'
import type { OpenSecretRow } from '@/src/api/types'
import { addAccount } from '@/src/accounts/store'
import { pemToPkcs8, toBase64 } from '@/src/crypto'
import type { BackgroundToContent } from '@/src/messages'
import { encrypt, secretRow, typeRows } from '@/src/testing/vault'
import { envelope, suiteRow } from '@/src/testing/vectors'
import { putKey } from '@/src/vault/key-store'
import { writeSnapshot } from '@/src/vault/store'
import { lock } from '@/src/vault/unlock'
import { fillPendingCode, onCodeFieldAppeared } from './code-after-login'
import { codeIntentOf, INTENT_MS, rememberCodeIntent } from './code-intent'
import { fill } from './fill'
import { forgetTab } from './frames'

/** RFC 6238's SHA-1 key; at 59 s its code is `287082`. */
const SEED = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'
const TAB = 7
let accountId: string
let tabUrl: string
let answer: unknown
let sent: Array<{ message: BackgroundToContent; frameId: number | undefined }>

async function vault(overrides: Partial<OpenSecretRow> = {}) {
	const syncedAt = new Date().toISOString()
	const row = secretRow({ id: 'i1', name: 'Example', url: 'https://example.test/', login: await encrypt('alice'), key: await encrypt('hunter2'), totp: await encrypt(SEED), ...overrides })
	await writeSnapshot(accountId, {
		suite: { id: suiteRow.id, unlockKeyEpoch: 1 }, secrets: [row], folders: [], types: typeRows, syncedAt, listsSyncedAt: syncedAt, newestUpdatedAt: null, total: 1,
	})
}

const intent = (url = 'https://example.test/login') => rememberCodeIntent({ tabId: TAB, accountId, itemId: 'i1', url }, Date.now())
const executed = () => sent.filter(({ message }) => message.kind === 'fill.execute')

beforeEach(async () => {
	fakeBrowser.reset()
	forgetTab(TAB)
	vi.useFakeTimers({ toFake: ['Date'] })
	vi.setSystemTime(59_000)
	accountId = (await addAccount({
		serverUrl: 'https://cloud.example.org', uid: 'alice', loginName: 'alice', displayName: 'Alice', email: null, avatarDataUrl: null, appPassword: 'pw', keepiqVersion: '0.3.12',
	}, { ...suiteRow })).id
	await putKey(accountId, toBase64(pemToPkcs8(envelope.privateKeyPem)))
	tabUrl = 'https://example.test/login'
	answer = { filled: 'none', code: true }
	sent = []
	vi.spyOn(browser.tabs, 'get').mockImplementation(async () => ({ id: TAB, url: tabUrl }) as never)
	vi.spyOn(browser.tabs, 'sendMessage').mockImplementation(async (_tabId: number, message: unknown, options?: { frameId?: number }) => {
		sent.push({ message: structuredClone(message) as BackgroundToContent, frameId: options?.frameId })
		return answer as never
	})
})
afterEach(() => {
	vi.useRealTimers()
})

describe('the one-time code on the page after the login', () => {
	it('is left by a login fill of a login with a code, with no seed and no code in it', async () => {
		await vault()
		answer = { filled: 'both' }
		await fill({ itemId: 'i1', tabId: TAB, ask: 'reply', code: true })
		expect(await codeIntentOf(TAB)).toEqual({ tabId: TAB, accountId, itemId: 'i1', domain: 'example.test', expiresAt: 59_000 + INTENT_MS })
		expect(JSON.stringify(await browser.storage.session.get(null))).not.toMatch(new RegExp(`${SEED}|287082|hunter2`))
	})

	it('is not left by a login without a code, or one that asks for the master password', async () => {
		answer = { filled: 'both' }
		for (const overrides of [{ totp: null }, { reprompt: true }]) {
			await vault(overrides)
			await fill({ itemId: 'i1', tabId: TAB, ask: 'reply', code: true, masterPassword: 'x' }).catch(() => null)
			expect(await codeIntentOf(TAB)).toBeUndefined()
		}
	})

	it('fills the code on the next page of the same site, once, and not on a later one', async () => {
		await vault()
		await intent()
		tabUrl = 'https://example.test/two-factor'
		expect(await fillPendingCode({ tabId: TAB, url: tabUrl })).toBe(true)
		expect(sent).toEqual([{ message: { kind: 'fill.execute', username: null, password: null, code: '287082', origin: 'https://example.test' }, frameId: 0 }])
		expect(await codeIntentOf(TAB)).toBeUndefined()
		expect(await fillPendingCode({ tabId: TAB, url: 'https://example.test/later' })).toBe(false)
		expect(sent).toHaveLength(1)
	})

	it('keeps the intent when the next page has no code field, and fills the page after it within five minutes', async () => {
		await vault()
		await intent()
		answer = { filled: 'none', code: false }
		expect(await fillPendingCode({ tabId: TAB, url: 'https://example.test/consent' })).toBe(false)
		expect(await codeIntentOf(TAB)).toBeDefined()
		answer = { filled: 'none', code: true }
		vi.setSystemTime(59_000 + INTENT_MS - 1000)
		expect(await fillPendingCode({ tabId: TAB, url: 'https://example.test/two-factor' })).toBe(true)
		expect(executed()).toHaveLength(2)
	})

	it('computes and fills nothing on another site, and deletes the intent', async () => {
		await vault()
		await intent()
		expect(await fillPendingCode({ tabId: TAB, url: 'https://attacker.example.net/' })).toBe(false)
		expect(sent).toEqual([])
		expect(await codeIntentOf(TAB)).toBeUndefined()
		expect(await fillPendingCode({ tabId: TAB, url: 'https://example.test/two-factor' })).toBe(false)
		expect(sent).toEqual([])
	})

	it('fills nothing after the five minutes are over', async () => {
		await vault()
		await intent()
		vi.setSystemTime(59_000 + INTENT_MS)
		expect(await fillPendingCode({ tabId: TAB, url: 'https://example.test/two-factor' })).toBe(false)
		expect(sent).toEqual([])
		expect(await codeIntentOf(TAB)).toBeUndefined()
	})

	it('fills nothing once the vault locked, and the lock deletes the intent', async () => {
		await vault()
		await intent()
		await lock(accountId)
		expect(await codeIntentOf(TAB)).toBeUndefined()
		expect(await fillPendingCode({ tabId: TAB, url: 'https://example.test/two-factor' })).toBe(false)
		expect(sent).toEqual([])
	})

	it('fills nothing for an http page, a login that was deleted or one that no longer matches the page', async () => {
		await vault()
		await intent('https://example.test/login')
		expect(await fillPendingCode({ tabId: TAB, url: 'http://example.test/two-factor' })).toBe(false)
		await vault({ url: 'https://elsewhere.test/' })
		await intent()
		expect(await fillPendingCode({ tabId: TAB, url: 'https://example.test/two-factor' })).toBe(false)
		expect(sent).toEqual([])
	})

	it('fills a code field that appears without a navigation once, on the same checks as a page load', async () => {
		await vault()
		await intent()
		await onCodeFieldAppeared(TAB, 'https://example.test/login')
		expect(sent).toEqual([{ message: { kind: 'fill.execute', username: null, password: null, code: '287082', origin: 'https://example.test' }, frameId: 0 }])
		expect(await codeIntentOf(TAB)).toBeUndefined()
		await onCodeFieldAppeared(TAB, 'https://example.test/login')
		expect(sent).toHaveLength(1)
	})

	it('does nothing for a field that appears on another site, with the vault locked or without an intent', async () => {
		await vault()
		await onCodeFieldAppeared(TAB, 'https://example.test/login')
		await intent()
		await onCodeFieldAppeared(TAB, 'https://attacker.example.net/')
		expect(sent).toEqual([])
		expect(await codeIntentOf(TAB)).toBeUndefined()
		await intent()
		await lock(accountId)
		await onCodeFieldAppeared(TAB, 'https://example.test/login')
		expect(sent).toEqual([])
	})
})
