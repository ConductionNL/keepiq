/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * When the breach range cannot be fetched, the breach check is marked
 * unavailable and the rest of the analysis still runs: weak, reused and stale
 * findings are produced from the same verdicts, and nothing is called
 * breached.
 *
 * @spec openspec/specs/password-health/spec.md#scenario-upstream-failure-degrades-softly
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { analyse } from '../../src/health/engine.js'
import { useHealthStore } from '../../src/store/modules/health.js'

const NOW = Date.parse('2026-12-19T12:00:00Z')

const ROWS = [
	{ id: 'weak', name: 'Old router', value: 'password' },
	{ id: 'r1', name: 'Mail', value: 'c0rrect-H0rse-battery-staple-91!' },
	{ id: 'r2', name: 'Chat', value: 'c0rrect-H0rse-battery-staple-91!' },
	{
		id: 'stale',
		name: 'Bank',
		value: 'An0ther-L0ng-unique-value-55?',
		keyUpdatedAt: '2024-06-01T00:00:00Z',
	},
]

beforeEach(() => {
	setActivePinia(createPinia())
})

afterEach(() => {
	vi.restoreAllMocks()
})

describe('an unreachable breach range', () => {
	it('marks the breach check unavailable and still flags weak, reused and stale', async () => {
		vi.spyOn(axios, 'post').mockRejectedValue(new Error('range unreachable'))
		const store = useHealthStore()

		const breachResults = await store.runBreachChecks(ROWS)
		const { findings } = await analyse(ROWS, {
			breachResults,
			now: NOW,
			stalenessThreshold: '365',
		})

		expect(store.breachStatus).toBe('unavailable')
		const flagged = (flag) =>
			findings.filter((f) => f.flags.includes(flag)).map((f) => f.id)
		expect(flagged('weak')).toContain('weak')
		expect(flagged('reused').sort()).toEqual(['r1', 'r2'])
		expect(flagged('stale')).toEqual(['stale'])
		expect(flagged('breached')).toEqual([])
	})
})
