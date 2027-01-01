import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import config from '../wxt.config'

type ManifestCallback = (env: { browser: string; command: 'build'; mode: string; manifestVersion: 2 | 3 }) => Promise<Record<string, unknown>> | Record<string, unknown>

const publicDir = resolve(dirname(fileURLToPath(import.meta.url)), '../public')

/** The width and height a PNG file declares in its IHDR chunk. */
const pngSize = (path: string) => {
	const bytes = readFileSync(path)
	expect(bytes.subarray(1, 4).toString('ascii'), `${path} is a PNG`).toBe('PNG')
	return { width: bytes.readUInt32BE(16), height: bytes.readUInt32BE(20) }
}

const manifestOf = (browser: string, manifestVersion: 2 | 3) =>
	(config.manifest as ManifestCallback)({ browser, command: 'build', mode: 'production', manifestVersion }) as Record<string, unknown>

describe('package icons', () => {
	// WXT names every public/icon/<size>.png in the manifest, so a package carries exactly the sizes present here.
	it.each([16, 32, 48, 128])('ships a %i px icon for the store, and the file has that size', (size) => {
		expect(pngSize(resolve(publicDir, `icon/${size}.png`))).toEqual({ width: size, height: size })
	})

	it.each([16, 32])('ships a %i px toolbar icon in each state, and the file has that size', (size) => {
		for (const state of ['toolbar', 'toolbar-locked', 'toolbar-logged-out']) {
			expect(pngSize(resolve(publicDir, `icon/${state}/${size}.png`))).toEqual({ width: size, height: size })
		}
	})

	it.each([['chrome', 3], ['firefox', 2]] as const)('names the toolbar button icons in the %s manifest', async (browser, manifestVersion) => {
		const manifest = await manifestOf(browser, manifestVersion)
		const action = (manifest.action ?? manifest.browser_action) as { default_icon: Record<string, string> }
		expect(Object.keys(action.default_icon).sort()).toEqual(['16', '32'])
		for (const path of Object.values(action.default_icon)) {
			const size = Number(path.match(/(\d+)\.png$/)?.[1])
			expect(pngSize(resolve(publicDir, path))).toEqual({ width: size, height: size })
		}
	})
})
