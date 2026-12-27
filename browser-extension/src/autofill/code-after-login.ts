/**
 * The code page after a login fill (spec `extension-totp-autofill`, "One-time code fill on the step after the login").
 * When the tab finishes loading a page on the intent's registrable domain, within five minutes and with the vault
 * unlocked, the login's current code goes to that page's visible one-time-code field, once. Any other site, an expired
 * intent or a locked vault deletes the intent and computes nothing.
 */
import { readSettings } from '@/src/accounts/settings'
import type { FillExecute } from '@/src/messages'
import { getKey } from '@/src/vault/key-store'
import { baseDomain } from '@/src/vault/match'
import { readSnapshot } from '@/src/vault/store'
import { codeIntentOf, forgetCodeIntent, type CodeIntent } from './code-intent'
import { combine, fits, isInsecure } from './fill'
import { isWebUrl } from './frames'
import { currentCode, hasCode, seedOf } from './login-codes'

/** The tab finished loading `url`: fills the pending code when this is the page it was waiting for. */
export async function fillPendingCode(tabId: number, url: string | undefined, now = Date.now()): Promise<boolean> {
	const intent = await codeIntentOf(tabId)
	if (!intent) return false
	if (intent.expiresAt <= now || !url || !isWebUrl(url) || baseDomain(url) !== intent.domain) {
		await forgetCodeIntent(tabId)
		return false
	}
	const code = await codeFor(intent, url)
	if (code === null) {
		await forgetCodeIntent(tabId)
		return false
	}
	const filled = await send(tabId, url, code)
	// A page without a code field leaves the intent for the next page, until it expires.
	if (filled) await forgetCodeIntent(tabId)
	return filled
}

/** The login's code now, or `null` when the vault is locked or the login is gone, blocked, flagged, insecure or no longer fits the page. */
async function codeFor(intent: CodeIntent, url: string): Promise<string | null> {
	const key = await getKey(intent.accountId)
	const vault = key ? await readSnapshot(intent.accountId) : undefined
	const row = vault?.secrets.find((secret) => secret.id === intent.itemId)
	if (!key || !vault || !row || row.blocked || row.reprompt === true || !hasCode(row)) return null
	if (!fits(row, vault.types, (await readSettings(intent.accountId)).uriMatch, url)) return null
	if (isInsecure(row, [{ frameId: 0, url }])) return null
	const seed = await seedOf(row, key)
	return seed === null ? null : (await currentCode(seed))?.digits ?? null
}

async function send(tabId: number, url: string, code: string): Promise<boolean> {
	const message: FillExecute = { kind: 'fill.execute', username: null, password: null, code, origin: new URL(url).origin }
	const reply = await browser.tabs.sendMessage(tabId, message, { frameId: 0 }).catch(() => null)
	return combine([reply]).code
}
