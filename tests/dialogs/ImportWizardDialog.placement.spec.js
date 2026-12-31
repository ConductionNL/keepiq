/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The import summary says per Passwork vault where it went (keepiq#2962).
 *
 * @spec openspec/changes/passwork-json-import/specs/secret-import/spec.md#requirement-passwork-vaults-stay-separate-and-can-become-team-folders
 */

import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import ImportWizardDialog from '../../src/dialogs/ImportWizardDialog.vue'

const placementText = ImportWizardDialog.methods.placementText

describe('the summary line per vault', () => {
	const stub = globalThis.t
	beforeEach(() => {
		// The shared stub returns the key as is; fill the placeholders here.
		globalThis.t = (app, text, vars = {}) =>
			text.replace(/{(\w+)}/g, (_, key) => vars[key] ?? '')
	})
	afterEach(() => {
		globalThis.t = stub
	})

	it('names the existing team folder a vault moved into', () => {
		expect(
			placementText({ vault: 'Algemeen', kind: 'existing', name: 'Algemeen' }),
		).toBe('Algemeen: moved into the existing team folder Algemeen')
	})

	it('names the new team folder a vault became', () => {
		expect(
			placementText({ vault: 'Backoffice', kind: 'new', name: 'Back office' }),
		).toBe('Backoffice: shared as the new team folder Back office')
	})

	it("says a vault that was not shared stayed in the importer's own vault", () => {
		expect(placementText({ vault: 'Prive', kind: 'none', name: 'Prive' })).toBe(
			'Prive: kept in your own vault, not shared',
		)
	})
})
