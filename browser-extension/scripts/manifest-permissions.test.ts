import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import config from '../wxt.config'

type ManifestCallback = (env: { browser: string; command: 'build'; mode: string; manifestVersion: 2 | 3 }) => Promise<Record<string, unknown>> | Record<string, unknown>

const root = resolve(__dirname, '..')

/** Every non-test source file the extension ships, as text. */
function sources(dir: string): string[] {
	return readdirSync(dir).flatMap((name) => {
		const path = join(dir, name)
		if (statSync(path).isDirectory()) return sources(path)
		return /\.(ts|tsx)$/.test(name) && !/\.test\.tsx?$/.test(name) ? [readFileSync(path, 'utf8')] : []
	})
}

const code = [...sources(join(root, 'src')), ...sources(join(root, 'entrypoints'))].join('\n')

/** What a call site of each requested permission looks like. A permission with no entry here fails the check. */
export const callSites: Record<string, RegExp> = {
	storage: /browser\.storage\./,
	// Lifts the storage.local quota; the call sites are the storage.local ones.
	unlimitedStorage: /browser\.storage\.local/,
	alarms: /browser\.alarms\./,
	idle: /browser\.idle\./,
	tabs: /browser\.tabs\./,
	activeTab: /captureVisibleTab/,
	clipboardWrite: /clipboard\.writeText|clipboard\.write\(/,
	offscreen: /offscreen/,
	nativeMessaging: /sendNativeMessage|connectNative/,
	contextMenus: /browser\.(contextMenus|menus)\./,
}

/** Names the requested permissions that no call site in src/ or entrypoints/ uses. */
export const unusedPermissions = (permissions: string[], text: string, sites = callSites): string[] =>
	permissions.filter((permission) => !(sites[permission] ?? /(?!)/).test(text))

describe('requested permissions', () => {
	it.each([['chrome', 3], ['firefox', 2], ['safari', 3]] as const)('%s asks for nothing the code never uses', async (browser, manifestVersion) => {
		const manifest = await (config.manifest as ManifestCallback)({ browser, command: 'build', mode: 'production', manifestVersion })
		expect(unusedPermissions(manifest.permissions as string[], code)).toEqual([])
	})

	/** @spec openspec/specs/extension-store-release/spec.md#scenario-an-unused-permission-fails-the-build */
	it('names `scripting` when a manifest lists it without a call site', () => {
		expect(unusedPermissions(['storage', 'scripting'], code)).toEqual(['scripting'])
	})

	it('names a permission whose call site is gone', () => {
		expect(unusedPermissions(['alarms'], 'browser.storage.local.get()')).toEqual(['alarms'])
	})
})
