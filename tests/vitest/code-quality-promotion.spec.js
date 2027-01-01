/**
 * SPDX-FileCopyrightText: 2026 Conduction / Keepiq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The quality pipeline must run on every pull request into main and stable*
 * (ADR-122). keepiq#882 once kept the promotion PR in, and the migration
 * commit 216beb7 skipped all PRs through a job-level `if:`. Since ADR-141 the
 * caller is the generated .github/workflows/ci.yml: its `quality` job carries
 * no job-level `if:` beyond the one that leaves out `issues` events, which
 * cannot skip a pull request (quality.yml's route job skips drafts itself,
 * ADR-144), so a condition that skips PRs can only come back by editing that
 * file. This reads ci.yml so the test cannot drift from it.
 *
 * @spec exclude CI wiring of the shared quality workflow; no product spec covers it
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const WORKFLOW = resolve(__dirname, '../../.github/workflows/ci.yml')
const text = readFileSync(WORKFLOW, 'utf8')

/**
 * The lines of one top-level job block.
 *
 * @param {string} id - the job id
 * @return {string} the job's block, without the id line
 */
function jobBlock(id) {
	const jobs = text.split(/^jobs:\s*$/m)[1]
	const block = jobs.split(new RegExp(`^ {2}${id}:\\s*$`, 'm'))[1]
	if (block === undefined) {
		throw new Error(`ci.yml has no job ${id}`)
	}
	return block.split(/^ {2}\S/m)[0]
}

describe('ci.yml quality job condition (keepiq#882)', () => {
	it('the quality job calls the shared quality workflow', () => {
		expect(jobBlock('quality')).toMatch(
			/uses: ConductionNL\/\.github\/\.github\/workflows\/quality\.yml@/,
		)
	})

	it('the quality job has no job-level if: but the one that leaves out issue events (red when a condition could skip PRs)', () => {
		const conditions = jobBlock('quality').match(/^ {4}if:.*$/gm) ?? []
		for (const condition of conditions) {
			expect(condition).toBe("    if: github.event_name != 'issues'")
		}
	})

	it('pull requests into main and stable* trigger the workflow', () => {
		const on = text.split(/^on:\s*$/m)[1].split(/^\S/m)[0]
		const pr = on.split(/^ {2}pull_request:\s*$/m)[1].split(/^ {2}\S/m)[0]
		expect(pr).toMatch(/branches: \[main, 'stable\*'\]/)
		expect(pr).toMatch(/ready_for_review/)
	})
})
