/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * How a suite migration run ends: a finished run reports its counts and the
 * dropped versions and sets the progress to done; a halted run sets the
 * progress to halted and throws a MigrationHaltedError carrying what was
 * migrated and what failed. The jobs of a section carry their store and record.
 *
 * @spec openspec/specs/encryption-suites/spec.md#requirement-a-migration-always-has-a-way-to-terminate
 */

import { describe, expect, it, vi } from 'vitest'
import { finishRun, unnamedJobs } from '../../src/store/modules/suiteMigrationRun.js'

vi.mock('@nextcloud/axios', () => ({ default: {} }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

/**
 * A run in the state it has when it ends.
 *
 * @param {object} state Fields laid over a clean finished run.
 * @return {object} The run.
 */
function run(state = {}) {
	return {
		halted: null,
		migrated: 12,
		failures: [],
		runner: { usesWorker: true },
		suiteStore: { migrationProgress: null, migrationDroppedVersions: 3 },
		...state,
	}
}

describe('finishRun', () => {
	it('reports a finished run and sets the progress to done', () => {
		const finished = run()

		const outcome = finishRun(finished)

		expect(outcome).toEqual({
			migrated: 12,
			failed: 0,
			droppedVersions: 3,
			failures: [],
			usedWorker: true,
		})
		expect(finished.suiteStore.migrationProgress).toEqual({
			done: 12,
			total: 12,
			phase: 'done',
		})
	})

	it('counts the failures of a run that finished with some', () => {
		const failures = [{ id: 'a' }, { id: 'b' }]

		const outcome = finishRun(run({ failures, runner: { usesWorker: false } }))

		expect(outcome.failed).toBe(2)
		expect(outcome.failures).toBe(failures)
		expect(outcome.usedWorker).toBe(false)
	})

	it('sets the progress to halted and throws when the run was halted', () => {
		const halted = run({
			halted: 'The server refused a write',
			migrated: 5,
			failures: [{ id: 'x' }],
		})

		let thrown = null
		try {
			finishRun(halted)
		} catch (error) {
			thrown = error
		}

		expect(thrown.name).toBe('MigrationHaltedError')
		expect(thrown.message).toBe('The server refused a write')
		expect(thrown.migrated).toBe(5)
		expect(thrown.failures).toEqual([{ id: 'x' }])
		expect(halted.suiteStore.migrationProgress).toEqual({
			done: 5,
			total: 5,
			phase: 'halted',
		})
	})
})

describe('unnamedJobs', () => {
	it('makes one job per record, with its store and no name', () => {
		const section = { records: [{ id: 'r1', data: 1 }, { id: 'r2' }] }

		expect(unnamedJobs(section, 'secrets')).toEqual([
			{
				store: 'secrets',
				id: 'r1',
				name: null,
				record: { id: 'r1', data: 1 },
			},
			{ store: 'secrets', id: 'r2', name: null, record: { id: 'r2' } },
		])
	})

	it('makes no jobs for a missing section or one without records', () => {
		expect(unnamedJobs(undefined, 'secrets')).toEqual([])
		expect(unnamedJobs({}, 'secrets')).toEqual([])
	})
})
