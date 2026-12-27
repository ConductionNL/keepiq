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
import { codeIntentOf, forgetCodeIntent, type CodeIntent } from './code-intent'
import { combine, fits, isInsecure } from './fill'
import { isWebUrl } from './frames'
import { currentCode, hasCode, seedOf } from './login-codes'

/** A tab that finished loading `url`. */
export interface LoadedPage {
	tabId: number
	url: string | undefined
}

/** `tabs.onUpdated` for the background: a finished load may be the page the pending code waits for. */
export function onPageComplete(tabId: number, change: { status?: string }, tab: { url?: string }): void {
	if (change.status !== 'complete') return
	void fillPendingCode({ tabId, url: tab.url }).catch((error: unknown) => console.error('[keepiq] code after login', error))
}

/** Fills the pending code when this is the page it was waiting for; whether a field took it. */
export async function fillPendingCode(page: LoadedPage, now = Date.now()): Promise<boolean> {
	const intent = await codeIntentOf(page.tabId)
	if (!intent) return false
	const url = page.url
	const code = url && isOnTime(intent, url, now) ? await codeFor(intent, url) : null
	if (url === undefined || code === null) {
		await forgetCodeIntent(page.tabId)
		return false
	}
	const filled = await send({ tabId: page.tabId, url }, code)
	// A page without a code field leaves the intent for the next page, until it expires.
	if (filled) await forgetCodeIntent(page.tabId)
	return filled
}

/** Within the five minutes and on the intent's own site, over the web. */
const isOnTime = (intent: CodeIntent, url: string, now: number) =>
	intent.expiresAt > now && isWebUrl(url) && baseDomain(url) === intent.domain

/** The login's code now, or `null` when the vault is locked or the login may not be filled here. */
async function codeFor(intent: CodeIntent, url: string): Promise<string | null> {
	const key = await getKey(intent.accountId)
	const row = key ? await fillableRow(intent, url) : null
	if (!key || !row) return null
	const seed = await seedOf(row, key)
	return seed === null ? null : (await currentCode(seed))?.digits ?? null
}

/** The intent's login when it is still there, readable, holds a code, matches the page and the page is secure. */
async function fillableRow(intent: CodeIntent, url: string): Promise<OpenSecretRow | null> {
	const vault = await readSnapshot(intent.accountId)
	const row = vault?.secrets.find((secret) => secret.id === intent.itemId)
	if (!vault || !row || row.blocked || row.reprompt === true || !hasCode(row)) return null
	const matches = fits(row, vault.types, (await readSettings(intent.accountId)).uriMatch, url)
	return matches && !isInsecure(row, [{ frameId: 0, url }]) ? row : null
}

async function send(page: { tabId: number; url: string }, code: string): Promise<boolean> {
	const message: FillExecute = { kind: 'fill.execute', username: null, password: null, code, origin: new URL(page.url).origin }
	const reply = await browser.tabs.sendMessage(page.tabId, message, { frameId: 0 }).catch(() => null)
	return combine([reply]).code
}
