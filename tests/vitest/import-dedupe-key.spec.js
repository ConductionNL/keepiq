/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The duplicate key the import wizard matches offered rows to stored secrets on.
 *
 * @spec openspec/specs/secret-import/spec.md#requirement-duplicate-detection
 */

import { describe, expect, it } from 'vitest'
import { dedupeKey } from '../../src/import/model.js'

describe('dedupeKey', () => {
	it('matches names that differ only in composition, spacing or invisible characters', () => {
		const stored = { name: 'Caf\u00e9  Admin', url: 'https://Example.com/' }
		const offered = { name: 'cafe\u0301 \u200bAdmin ', url: 'example.com' }

		expect(dedupeKey(offered)).toBe(dedupeKey(stored))
	})

	it('keeps different names apart', () => {
		expect(dedupeKey({ name: 'a', url: '' })).not.toBe(
			dedupeKey({ name: 'b', url: '' }),
		)
	})
})
