/**
 * SPDX-FileCopyrightText: 2026 Conduction / Keepiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Keepiq's shell declares no other app as a requirement, so CnAppRoot never
 * replaces the vault with a missing-app screen on an instance without
 * OpenRegister or integriq. This is the frontend half of the standalone
 * scenario; the PHP half is tests/Unit/AppInfo/StandaloneBootstrapTest.php.
 *
 * @spec openspec/specs/app-shell/spec.md#requirement-keepiq-operates-without-any-other-conduction-app
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = resolve(__dirname, '../..')
const appVue = readFileSync(resolve(root, 'src/App.vue'), 'utf8')
const manifest = JSON.parse(readFileSync(resolve(root, 'src/manifest.json'), 'utf8'))

/**
 * The attributes of the first `<CnAppRoot` tag in App.vue's template.
 *
 * @return {string}
 */
function appRootTag() {
	const start = appVue.indexOf('<CnAppRoot')
	expect(start).toBeGreaterThan(-1)
	return appVue.slice(start, appVue.indexOf('>', start))
}

describe('the Keepiq shell without other Conduction apps', () => {
	it('mounts CnAppRoot with an empty requiresApps list', () => {
		expect(appRootTag()).toMatch(/:requiresApps="\[\]"/)
	})

	it('declares no manifest dependency', () => {
		expect(manifest.dependencies).toEqual([])
	})

	it('names neither OpenRegister nor integriq as a required app anywhere in the shell tag', () => {
		expect(appRootTag()).not.toMatch(/openregister|integriq/i)
	})
})

/**
 * @spec openspec/specs/app-shell/spec.md#requirement-optional-integrations-appear-only-when-their-app-is-present
 */
describe('optional integrations are declared behind their app', () => {
	it('gives both Flows pages a requiresApp on OpenRegister, so a deep link shows the missing-app screen', () => {
		for (const id of ['Flows', 'FlowDetail']) {
			const page = manifest.pages.find((p) => p.id === id)
			expect(page, id).toBeDefined()
			expect(page.requiresApp, id).toEqual({
				id: 'openregister',
				name: 'OpenRegister',
			})
		}
	})

	it('mounts the AI companion only through hermiqEnabled', () => {
		expect(appRootTag()).toMatch(/:aiCompanion="hermiqEnabled"/)
	})
})
