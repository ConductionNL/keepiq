/**
 * The code page after a login fill (spec `extension-totp-autofill`, "One-time code fill on the step after the login").
 * When the tab finishes loading a page on the intent's registrable domain, within five minutes and with the vault
 * unlocked, the login's current code goes to that page's visible one-time-code field, once. Any other site, an expired
 * intent or a locked vault deletes the intent and computes nothing.
 */
import { readSettings } from '@/src/accounts/settings'
import type { OpenSecretRow } from '@/src/api/types'
import type { FillExecute } from '@/src/messages'
import { getKey } from '@/src/vault/key-store'
import { baseDomain } from '@/src/vault/match'
import { readSnapshot } from '@/src/vault/store'
import type { StoredSecretRow, VaultSnapshot } from '@/src/vault/types'
import { codeIntentOf, forgetCodeIntent, type CodeIntent } from './code-intent'
import { combine, fits, isInsecure } from './fill'
import { isWebUrl } from './frames'
import { currentCode, hasCode, seedOf } from './login-codes'

/** A tab that finished loading `url`. */
export interface LoadedPage {
	tabId: number
	url: string | undefined
}

/** The code to type and the origin whose page may receive it. */
interface CodeForPage {
	code: string
	origin: string
}

/** `tabs.onUpdated` reported the tab finished loading: only a tab with a pending intent is looked at. */
export async function onPageComplete(tabId: number): Promise<void> {
	if (!(await codeIntentOf(tabId))) return
	const url = (await browser.tabs.get(tabId).catch(() => undefined))?.url
	await fillPendingCode({ tabId, url })
}

/** The top frame reported a code field that appeared without a page load: the same check as after a page load, on the frame's own URL. */
export async function onCodeFieldAppeared(tabId: number, url: string | undefined): Promise<void> {
	if (!(await codeIntentOf(tabId))) return
	await fillPendingCode({ tabId, url })
}

/** Fills the pending code when this is the page it was waiting for; whether a field took it. */
export async function fillPendingCode(page: LoadedPage, now = Date.now()): Promise<boolean> {
	const target = await pendingTarget(page, now)
	if (target === null) return false
	const filled = await send(page.tabId, target)
	// A page without a code field leaves the intent for the next page, until it expires.
	if (filled) await forgetCodeIntent(page.tabId)
	return filled
}

/** What to type here, or `null` with the intent deleted when it is too late, another site, or the login may not be filled. */
async function pendingTarget(page: LoadedPage, now: number): Promise<CodeForPage | null> {
	const intent = await codeIntentOf(page.tabId)
	if (!intent) return null
	const target = intent.expiresAt > now ? await codeForPage(intent, page) : null
	if (target === null) await forgetCodeIntent(page.tabId)
	return target
}

/** The code for this page, or `null` when it is too late, another site, or the login may not be filled here. */
async function codeForPage(intent: CodeIntent, page: LoadedPage): Promise<CodeForPage | null> {
	const url = page.url
	if (!isOnIntentSite(intent, url)) return null
	const code = await codeFor(intent, url)
	return code === null ? null : { code, origin: new URL(url).origin }
}

/** A web page of the registrable domain the login was filled on. */
const isOnIntentSite = (intent: CodeIntent, url: string | undefined): url is string =>
	url !== undefined && isWebUrl(url) && baseDomain(url) === intent.domain

/** The login's code now, or `null` when the vault is locked or the login may not be filled here. */
async function codeFor(intent: CodeIntent, url: string): Promise<string | null> {
	const key = await getKey(intent.accountId)
	if (!key) return null
	const row = await fillableRow(intent, url)
	return row ? digitsOf(row, key) : null
}

async function digitsOf(row: OpenSecretRow, key: CryptoKey): Promise<string | null> {
	const seed = await seedOf(row, key)
	return seed === null ? null : (await currentCode(seed))?.digits ?? null
}

/** The intent's login when it is still there, may be filled, matches the page and the page is secure. */
async function fillableRow(intent: CodeIntent, url: string): Promise<OpenSecretRow | null> {
	const vault = await readSnapshot(intent.accountId)
	const row = vault?.secrets.find((secret) => secret.id === intent.itemId)
	if (!vault || !row || !mayFill(row)) return null
	return (await matchesPage(row, { accountId: intent.accountId, url, types: vault.types })) ? row : null
}

/** The login matches the page by the account's rule, and the page is not http. */
async function matchesPage(row: OpenSecretRow, page: { accountId: string; url: string; types: VaultSnapshot['types'] }): Promise<boolean> {
	const rule = (await readSettings(page.accountId)).uriMatch
	return fits(row, page.types, rule, page.url) && !isInsecure(row, [{ frameId: 0, url: page.url }])
}

/** Not blocked, not asking for the master password, and holding a code. */
const mayFill = (row: StoredSecretRow): row is OpenSecretRow => !row.blocked && row.reprompt !== true && hasCode(row)

async function send(tabId: number, target: CodeForPage): Promise<boolean> {
	const message: FillExecute = { kind: 'fill.execute', username: null, password: null, code: target.code, origin: target.origin }
	const reply = await browser.tabs.sendMessage(tabId, message, { frameId: 0 }).catch(() => null)
	return combine([reply]).code
}
