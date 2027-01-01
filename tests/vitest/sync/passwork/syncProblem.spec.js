/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/passwork-sync/tasks.md#4.2
 */

import { describe, expect, it } from 'vitest'
import {
	addReport,
	PROBLEM,
	PROBLEM_MESSAGES,
	syncProblem,
} from '../../../../src/sync/passwork/syncProblem.js'

describe('syncProblem', () => {
	it.each([
		[{ code: 'stopped' }, PROBLEM.STOPPED],
		[{ response: { status: 409, data: {} } }, PROBLEM.STOPPED],
		[
			{ response: { status: 403, data: { code: 'forbidden' } } },
			PROBLEM.NOT_OWNER,
		],
		[{ code: 'not-available' }, PROBLEM.NO_INTEGRIQ],
		[{ code: 'wrong-master-password' }, PROBLEM.WRONG_MASTER_PASSWORD],
		[{ code: 'source-not-configured' }, PROBLEM.NOT_LINKED],
		[{ code: 'session-expired' }, PROBLEM.SESSION_EXPIRED],
		[{ code: 'passwork-401' }, PROBLEM.SESSION_EXPIRED],
		[{ code: 'tokenExpired' }, PROBLEM.SESSION_EXPIRED],
		[{ code: 'network' }, PROBLEM.OTHER],
		[new Error('boom'), PROBLEM.OTHER],
		[null, PROBLEM.OTHER],
	])('classifies %o', (error, expected) => {
		expect(syncProblem(error)).toBe(expected)
	})
})

describe('addReport', () => {
	it('adds the counts and keeps each failed item with its vault', () => {
		const first = addReport(null, {
			report: {
				created: 2,
				updated: 1,
				unchanged: 0,
				trashed: 0,
				attachments: 1,
				failed: [],
			},
			vault: 'Infra',
		})
		const total = addReport(first, {
			report: {
				created: 1,
				updated: 0,
				unchanged: 5,
				trashed: 1,
				attachments: 0,
				failed: [{ passworkItemId: 'p9', reason: 'item: x' }],
			},
			vault: 'Finance',
		})
		expect(total).toEqual({
			created: 3,
			updated: 1,
			unchanged: 5,
			trashed: 1,
			attachments: 1,
			failed: [{ passworkItemId: 'p9', reason: 'item: x', vault: 'Finance' }],
		})
		expect(first.failed).toEqual([])
	})

	it('has a message for every problem', () => {
		const t = (_app, text) => text
		for (const problem of Object.values(PROBLEM)) {
			expect(PROBLEM_MESSAGES[problem](t)).toMatch(/\w/)
		}
	})
})
