import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { dirname, join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// Static properties of the source (openspec/specs/extension-baseline): what page code can reach, and what no code loads.
const ROOT = resolve(__dirname, '..')
const SOURCE = /\.(ts|tsx)$/
const isTest = (file: string) => /\.test\.tsx?$/.test(file) || file.includes('/testing')

/** The entrypoints that run in a page or a popup, never in the worker. */
const PAGES = [
	'entrypoints/popup/main.tsx',
	'entrypoints/inline-list/main.ts',
	'entrypoints/notification/main.ts',
	'entrypoints/content.ts',
	'entrypoints/passkey.content.ts',
	'entrypoints/passkey-page.ts',
	'entrypoints/passkey-page-main.content.ts',
]

function resolveImport(from: string, spec: string): string | null {
	const base = spec.startsWith('@/') ? join(ROOT, spec.slice(2)) : spec.startsWith('.') ? resolve(dirname(from), spec) : null
	if (base === null) return null
	for (const candidate of [base, `${base}.ts`, `${base}.tsx`, join(base, 'index.ts'), join(base, 'index.tsx')]) {
		if (SOURCE.test(candidate) && existsSync(candidate) && statSync(candidate).isFile()) return candidate
	}
	return null
}

/** Every source file a page loads, following static and dynamic imports. */
function reachable(entry: string): Set<string> {
	const seen = new Set<string>()
	const queue = [join(ROOT, entry)]
	while (queue.length > 0) {
		const file = queue.pop()!
		if (seen.has(file)) continue
		seen.add(file)
		const text = readFileSync(file, 'utf8')
		for (const match of text.matchAll(/(?:from\s+|import\s*\(\s*|import\s+)['"]([^'"]+)['"]/g)) {
			const target = resolveImport(file, match[1]!)
			if (target && !isTest(target)) queue.push(target)
		}
	}
	return seen
}

function sources(dir: string): string[] {
	return readdirSync(join(ROOT, dir), { recursive: true, encoding: 'utf8' })
		.map((name) => join(ROOT, dir, name))
		.filter((file) => SOURCE.test(file) && !isTest(file))
}

/** Network calls in code, comments left out; a fetch of the extension's own packaged file is not one. */
function networkCalls(text: string): string[] {
	const code = text.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '')
	return [...code.matchAll(/\bfetch\s*\((?!\s*browser\.runtime\.getURL\()|\bXMLHttpRequest\b|\bsendBeacon\b|\bnew\s+WebSocket\b|\bnew\s+EventSource\b/g)].map((m) => m[0])
}

describe('extension baseline', () => {
	it.each(PAGES)('makes network requests from the worker only: %s', (entry) => {
		const files = reachable(entry)
		expect(files.size).toBeGreaterThan(0)
		const rel = [...files].map((file) => relative(ROOT, file))
		expect(rel).not.toContain('src/api/client.ts')
		const calling = [...files].filter((file) => networkCalls(readFileSync(file, 'utf8')).length > 0).map((file) => relative(ROOT, file))
		expect(calling).toEqual([])
	})

	it('finds the network calls it guards against', () => {
		expect(networkCalls('await fetch(url)')).toEqual(['fetch('])
		expect(networkCalls('navigator.sendBeacon(u)')).toEqual(['sendBeacon'])
		expect(networkCalls('new XMLHttpRequest()')).toEqual(['XMLHttpRequest'])
		expect(networkCalls("fetch(browser.runtime.getURL('/wordlist/eff-large.txt'))")).toEqual([])
		expect(networkCalls('// fetch(url)')).toEqual([])
		// The worker's own client does call out, so the walk above would see it if a page imported it.
		expect(networkCalls(readFileSync(join(ROOT, 'src/api/client.ts'), 'utf8')).length).toBeGreaterThan(0)
	})

	it('sends every server request without cookies', () => {
		const calls = [...sources('src'), ...sources('entrypoints')].flatMap((file) => {
			const code = readFileSync(file, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '')
			return [...code.matchAll(/\bfetch\s*\((?!\s*browser\.runtime\.getURL\()/g)].map((match) => {
				// The call's arguments, up to the parenthesis that closes it.
				let depth = 0
				let end = match.index + match[0].length - 1
				for (; end < code.length; end++) {
					if (code[end] === '(') depth++
					else if (code[end] === ')' && --depth === 0) break
				}
				return { file: relative(ROOT, file), call: code.slice(match.index, end + 1) }
			})
		})
		expect(calls.map((call) => call.file).sort()).toEqual(['src/accounts/login-flow.ts', 'src/accounts/login-flow.ts', 'src/api/client.ts'])
		expect(calls.filter((call) => !/credentials:\s*'omit'/.test(call.call))).toEqual([])
	})

	it('fetches no site icons', () => {
		const files = [...sources('src'), ...sources('entrypoints')]
		const iconLoads = files.filter((file) => /favicon|s2\/favicons|icons\.duckduckgo|icon\.horse|besticon|logo\.clearbit/i.test(readFileSync(file, 'utf8')))
		expect(iconLoads.map((file) => relative(ROOT, file))).toEqual([])
		// The one image in page code shows a data URL the worker read from the user's own server.
		const images = files.filter((file) => /<img\b|new Image\(/.test(readFileSync(file, 'utf8'))).map((file) => relative(ROOT, file)).sort()
		expect(images).toEqual(['entrypoints/popup/components/Avatar.tsx', 'src/totp/qr-scan.ts'])
		expect(readFileSync(join(ROOT, 'entrypoints/popup/components/Avatar.tsx'), 'utf8')).toMatch(/<img className="avatar" src=\{dataUrl\}/)
	})
})
