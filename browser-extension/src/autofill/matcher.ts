import type { UriMatch } from '@/src/messages'
import { sortItems } from '@/src/vault/list'
import { baseDomain } from '@/src/vault/match'
import { webUrl } from '@/src/vault/url'

/** A page URL as the browser reports it; unlike an item url, a bare host is not one. */
function pageUrl(raw: string): URL | null {
	try {
		const url = new URL(raw)
		return (url.protocol === 'https:' || url.protocol === 'http:') && url.hostname ? url : null
	} catch {
		return null
	}
}

/** A scheme, `https?` included. */
const SCHEME = /^[a-z][a-z\d+.-]*\??:\/\//i

function matchesRegex(pattern: string, page: string): boolean {
	try {
		// Sticky anchors a pattern that starts with a scheme, so it never matches inside another site's query.
		return new RegExp(pattern, SCHEME.test(pattern) ? 'iy' : 'i').test(page)
	} catch {
		return false
	}
}

const REGEX_SYNTAX = /[\^$*+()[\]{}|\\]/
const IPV6_HOST = /(^|@)\[[\da-f]*:[\da-f:.]*\]/i

/**
 * Default deny: an item url is a pattern only when it starts with `^`, has a `?` in its scheme (`https?://`) or regex
 * syntax in its host, so a plain URL with `(` or `+` in its path (`/wiki/Foo_(bar)`, `/c++/`) stays an address.
 */
function isPattern(url: string): boolean {
	if (url.startsWith('^') || /^[a-z][a-z\d+-]*\?[a-z\d+-]*:\/\//i.test(url)) return true
	const authority = url.replace(SCHEME, '').split(/[/?#]/, 1)[0]!
	return REGEX_SYNTAX.test(authority.replace(IPV6_HOST, '$1'))
}

/**
 * Bitwarden's URI match detection, with one global rule since a Keepiq item has one url. Under `regex` any other url
 * is ordinary and never runs as a pattern: unanchored, `https://bank.com` would match `https://bank.com.evil.net/`.
 */
export function matches(itemUrl: string | null, rawPageUrl: string, rule: UriMatch): boolean {
	const target = matchTarget(itemUrl, rawPageUrl)
	if (!target) return false
	if (rule === 'regex' && isPattern(target.url)) return matchesRegex(target.url, target.page.href)
	const item = webUrl(target.url)
	if (!item) return false
	// A rule this version does not know matches nothing, as a `switch` without it did.
	return RULE_MATCHES.get(rule)?.(item, target.page) as boolean
}

/** The item's url, trimmed, and the page's, when both are there. */
function matchTarget(itemUrl: string | null, rawPageUrl: string): { url: string; page: URL } | null {
	const url = itemUrl?.trim()
	const page = pageUrl(rawPageUrl)
	return url && page ? { url, page } : null
}

const sameBaseDomain = (item: URL, page: URL) => baseDomain(item.href) === baseDomain(page.href)

/** How each rule compares an item's url with the page's; under `regex` an ordinary url compares as under `baseDomain`. */
const RULE_MATCHES = new Map<UriMatch, (item: URL, page: URL) => boolean>([
	['regex', sameBaseDomain],
	['baseDomain', sameBaseDomain],
	['host', (item, page) => item.host === page.host],
	['startsWith', (item, page) => page.href.startsWith(item.href)],
	['exact', (item, page) => page.href === item.href],
	['never', () => false],
])

export interface CandidateRow {
	id: string
	name: string
	url: string | null
	/** The extra website addresses; absent from servers before vault-website-addresses. */
	additionalUrls?: readonly string[]
	typeId: string | null
	blocked: boolean
}

/** Whether any of the row's addresses matches the page; each scores as the main address does. */
function rowMatches(row: CandidateRow, page: string, rule: UriMatch): boolean {
	return [row.url, ...(row.additionalUrls ?? [])].some((url) => matches(url, page, rule))
}

/** How closely a login fits the page: the exact host, the same registrable domain, or only its name. */
const RANK_HOST = 0
const RANK_SITE = 1
const RANK_NAME = 2

/** The page's registrable domain label (`example` for `www.example.co.uk`); null for an IP or a single-label host. */
function siteLabel(page: URL): string | null {
	const domain = baseDomain(page.href)
	if (!domain || !domain.includes('.')) return null
	const label = domain.split('.', 1)[0]!.toLowerCase()
	return /^\d+$/.test(label) ? null : label
}

/** What a page asks of a login: its URL, host and domain label, and the account's match rule. */
interface Fit {
	page: string
	host: string | undefined
	label: string | null
	rule: UriMatch
}

const addressesOf = (row: CandidateRow): Array<string | null> => [row.url, ...(row.additionalUrls ?? [])]

/** Whether one address matches the page and sits on exactly the page's host. */
function onPageHost(url: string | null, fit: Fit): boolean {
	return webUrl(url?.trim() ?? '')?.host === fit.host && matches(url, fit.page, fit.rule)
}

/** A login with an address of its own never fits another site by name: that would fill credentials where the item says not to. */
function fitsByName(row: CandidateRow, fit: Fit): boolean {
	if (fit.label === null || fit.rule === 'never') return false
	return !addressesOf(row).some((url) => (url?.trim() ?? '') !== '') && row.name.toLowerCase().includes(fit.label)
}

/** The best rank any address or the name of the row earns on this page, or null when it does not fit at all. */
function rankOf(row: CandidateRow, fit: Fit): number | null {
	if (fit.host && addressesOf(row).some((url) => onPageHost(url, fit))) return RANK_HOST
	if (rowMatches(row, fit.page, fit.rule)) return RANK_SITE
	return fitsByName(row, fit) ? RANK_NAME : null
}

/**
 * The `login` rows fitting the page, ranked exact host first, then same site, then name match; within a rank last used
 * first, then by name. `lastUsed` is item id to epoch ms. A login without any address matches by name when it contains
 * the page's domain label; one with an address never fits another site that way.
 */
export function candidatesFor<T extends CandidateRow>(
	page: string | undefined,
	vault: { secrets: readonly T[]; types: ReadonlyArray<{ id: string; name: string }> },
	rule: UriMatch,
	lastUsed: Readonly<Record<string, number>>,
): T[] {
	if (page === undefined) return []
	const url = pageUrl(page)
	if (!url) return []
	const fit: Fit = { page, host: url.host, label: siteLabel(url), rule }
	const loginTypes = new Set(vault.types.filter((type) => type.name === 'login').map((type) => type.id))
	const ranked: Array<{ row: T; rank: number }> = []
	for (const row of vault.secrets) {
		if (row.blocked || row.typeId === null || !loginTypes.has(row.typeId)) continue
		const rank = rankOf(row, fit)
		if (rank !== null) ranked.push({ row, rank })
	}
	// Stable per rank, so each rank keeps last-used-then-name order.
	const order = new Map<string, number>()
	byLastUsed(ranked.map((entry) => entry.row), lastUsed).forEach((row, index) => order.set(row.id, index))
	return ranked.sort((a, b) => a.rank - b.rank || order.get(a.row.id)! - order.get(b.row.id)!).map((entry) => entry.row)
}

export function byLastUsed<T extends { id: string; name: string }>(rows: T[], lastUsed: Readonly<Record<string, number>>): T[] {
	const used = (id: string) => (Object.hasOwn(lastUsed, id) ? lastUsed[id]! : 0)
	// Stable, so rows used equally long ago keep their name order.
	return sortItems(rows).sort((a, b) => used(b.id) - used(a.id))
}
