import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fakeBrowser } from 'wxt/testing/fake-browser'
import { codeIntentOf, forgetCodeIntentsOf, rememberCodeIntent } from './code-intent'

const url = 'https://example.test/login'
const remember = (tabId: number, accountId = 'a1') => rememberCodeIntent({ tabId, accountId, itemId: `item-${tabId}`, url }, 0)

/** Every read of the session store answers a tick late, so two unqueued writers both read before either writes. */
function slowReads() {
	const get = fakeBrowser.storage.session.get.bind(fakeBrowser.storage.session)
	vi.spyOn(fakeBrowser.storage.session, 'get').mockImplementation(async (...args: Parameters<typeof get>) => {
		const stored = await get(...args)
		await new Promise((resolve) => setTimeout(resolve, 5))
		return stored
	})
}

beforeEach(() => {
	fakeBrowser.reset()
})

afterEach(() => {
	vi.restoreAllMocks()
})

describe('code intents written at the same moment', () => {
	it('keeps both intents when two tabs remember theirs together', async () => {
		slowReads()

		await Promise.all([remember(1), remember(2)])

		expect(await codeIntentOf(1)).toMatchObject({ itemId: 'item-1' })
		expect(await codeIntentOf(2)).toMatchObject({ itemId: 'item-2' })
	})

	it('keeps the intent gone when a lock and a fill run together', async () => {
		await remember(1)
		slowReads()

		await Promise.all([forgetCodeIntentsOf('a1'), remember(2, 'a2')])

		expect(await codeIntentOf(1)).toBeUndefined()
		expect(await codeIntentOf(2)).toMatchObject({ accountId: 'a2' })
	})

	it('does not bring back an intent the lock removed when the fill came first', async () => {
		slowReads()

		await Promise.all([remember(3), forgetCodeIntentsOf('a1')])

		expect(await codeIntentOf(3)).toBeUndefined()
	})
})
