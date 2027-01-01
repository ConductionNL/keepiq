/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * First-time setup is admin-only on the server, so a non-admin's shell gets a
 * manifest with setup switched off and never asks GET /api/setup/status.
 *
 * @spec openspec/specs/first-time-setup/spec.md
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'
import { manifestForRole } from '../../src/router/guards.js'

describe('manifestForRole', () => {
	it('keeps setup as is for an administrator', () => {
		expect(manifestForRole(manifest, true)).toBe(manifest)
	})

	it('switches setup off for everyone else, leaving the rest and the input untouched', () => {
		const result = manifestForRole(manifest, false)
		expect(result.setup.enabled).toBe(false)
		expect(result.setup.steps).toBe(manifest.setup.steps)
		expect(result.pages).toBe(manifest.pages)
		expect(manifest.setup.enabled).not.toBe(false)
	})

	it('passes a manifest without setup through', () => {
		const bare = { pages: [] }
		expect(manifestForRole(bare, false)).toBe(bare)
		expect(manifestForRole(null, false)).toBe(null)
	})
})
