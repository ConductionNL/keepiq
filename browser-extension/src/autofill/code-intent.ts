/**
 * The one-shot intent to fill a login's one-time code on the page after its password page (spec
 * `extension-totp-autofill`, "One-time code fill on the step after the login"). It names the tab, the login by
 * id, the registrable domain and an expiry; never a seed or a code. It lives in `storage.session` (or this worker's
 * memory where that is missing) and goes with the key on every lock.
 */
import { createKeyedQueue } from '@/src/queue'
import { baseDomain } from '@/src/vault/match'

/** How long after the login fill the code page may still come. */
export const INTENT_MS = 5 * 60_000

export interface CodeIntent {
	tabId: number
	accountId: string
	itemId: string
	/** The registrable domain of the page the login was filled on. */
	domain: string
	expiresAt: number
}

const STORE_KEY = 'codeIntents'
const memory = new Map<string, Record<string, CodeIntent>>()

/** Every change reads and rewrites the one shared record, so the changes run one after the other: two tabs, or a fill and a lock, never drop each other's write. */
const queued = createKeyedQueue()

async function readAll(): Promise<Record<string, CodeIntent>> {
	if (!browser.storage.session) return memory.get(STORE_KEY) ?? {}
	return ((await browser.storage.session.get(STORE_KEY))[STORE_KEY] as Record<string, CodeIntent> | undefined) ?? {}
}

async function writeAll(intents: Record<string, CodeIntent>): Promise<void> {
	if (!browser.storage.session) {
		memory.set(STORE_KEY, intents)
		return
	}
	if (Object.keys(intents).length === 0) await browser.storage.session.remove(STORE_KEY)
	else await browser.storage.session.set({ [STORE_KEY]: intents })
}

/** Keeps the intent for `itemId` filled on `url` in `tabId`; a tab holds one, the newest. Off the web, or without a domain, nothing. */
export async function rememberCodeIntent(input: { tabId: number; accountId: string; itemId: string; url: string }, now = Date.now()): Promise<void> {
	const domain = baseDomain(input.url)
	if (domain === null) return
	await queued(STORE_KEY, async () => {
		const intents = await readAll()
		intents[String(input.tabId)] = { tabId: input.tabId, accountId: input.accountId, itemId: input.itemId, domain, expiresAt: now + INTENT_MS }
		await writeAll(intents)
	})
}

export async function codeIntentOf(tabId: number): Promise<CodeIntent | undefined> {
	return (await readAll())[String(tabId)]
}

export function forgetCodeIntent(tabId: number): Promise<void> {
	return queued(STORE_KEY, async () => {
		const intents = await readAll()
		if (!(String(tabId) in intents)) return
		delete intents[String(tabId)]
		await writeAll(intents)
	})
}

/** Every intent of `accountId`, on a lock or a logout. */
export function forgetCodeIntentsOf(accountId: string): Promise<void> {
	return queued(STORE_KEY, async () => {
		const intents = await readAll()
		const kept = Object.fromEntries(Object.entries(intents).filter(([, intent]) => intent.accountId !== accountId))
		if (Object.keys(kept).length !== Object.keys(intents).length) await writeAll(kept)
	})
}
