import { createHash } from 'node:crypto'
import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { ADDON_ID, differences, hashMatches, hashTree, signedFileOf, versionsUrl } from './signed-firefox'

const file = (status: string) => ({ url: 'https://addons.example/f.xpi', hash: 'sha256:abc', status })

describe('the signed Firefox file of a version', () => {
	it('is the file of the named version once Firefox Add-ons has approved it', () => {
		const versions = [{ version: '1.1.0', file: file('public') }, { version: '1.2.0', file: { ...file('public'), url: 'https://addons.example/1.2.0.xpi' } }]
		expect(signedFileOf(versions, '1.2.0')).toEqual({ url: 'https://addons.example/1.2.0.xpi', hash: 'sha256:abc' })
	})

	it('is refused while the version awaits review', () => {
		expect(() => signedFileOf([{ version: '1.2.0', file: file('unreviewed') }], '1.2.0')).toThrow('not approved yet (status unreviewed)')
	})

	it('is refused for a version Firefox Add-ons does not list or that has no file', () => {
		expect(() => signedFileOf([{ version: '1.1.0', file: file('public') }], '1.2.0')).toThrow('lists no version 1.2.0')
		expect(() => signedFileOf([{ version: '1.2.0' }], '1.2.0')).toThrow('has no file yet')
	})

	it('is looked up under the add-on id from the manifest', () => {
		expect(versionsUrl()).toBe(`https://addons.mozilla.org/api/v5/addons/addon/${encodeURIComponent(ADDON_ID)}/versions/?page_size=50`)
		expect(ADDON_ID).toBe('keepiq@conduction.nl')
	})
})

describe('the hash of the downloaded file', () => {
	const bytes = new TextEncoder().encode('the signed package')
	const digest = createHash('sha256').update(bytes).digest('hex')

	it('matches the hash Firefox Add-ons published', () => {
		expect(hashMatches(bytes, `sha256:${digest}`)).toBe(true)
	})

	it('is refused when the file differs, or the hash is not a sha256', () => {
		expect(hashMatches(new TextEncoder().encode('another file'), `sha256:${digest}`)).toBe(false)
		expect(hashMatches(bytes, `sha512:${digest}`)).toBe(false)
		expect(hashMatches(bytes, 'sha256:')).toBe(false)
	})
})

describe('what may differ between the release package and the signed file', () => {
	it('is the signature only', () => {
		const release = { 'manifest.json': 'a', 'popup.js': 'b' }
		const signed = { ...release, 'META-INF/mozilla.rsa': 'c', 'META-INF/manifest.mf': 'd' }
		expect(differences(release, signed)).toEqual([])
	})

	it('names a changed, an added and a removed file outside the signature', () => {
		const release = { 'manifest.json': 'a', 'popup.js': 'b', 'old.js': 'c' }
		const signed = { 'manifest.json': 'a', 'popup.js': 'changed', 'new.js': 'd', 'META-INF/mozilla.rsa': 'e' }
		expect(differences(release, signed)).toEqual(['new.js', 'old.js', 'popup.js'])
	})

	it('reads the content of an unpacked package, nested folders included', () => {
		const dir = mkdtempSync(join(tmpdir(), 'keepiq-tree-'))
		mkdirSync(join(dir, 'chunks'))
		writeFileSync(join(dir, 'manifest.json'), '{}')
		writeFileSync(join(dir, 'chunks', 'a.js'), 'x')
		const tree = hashTree(dir)
		expect(Object.keys(tree).sort()).toEqual(['chunks/a.js', 'manifest.json'])
		expect(tree['manifest.json']).toBe(createHash('sha256').update('{}').digest('hex'))
	})
})
