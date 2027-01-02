import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * What a pull request that changes the extension runs, read from the workflow itself.
 *
 * @spec openspec/specs/extension-store-release/spec.md#scenario-a-pull-request-cannot-reach-store-credentials
 */
const workflow = readFileSync(resolve(__dirname, '../../.github/workflows/browser-extension.yml'), 'utf8')

/** The steps of one job, as the text between its key and the next job key. */
function job(name: string): string {
	const start = workflow.indexOf(`\n  ${name}:\n`)
	expect(start, `job ${name}`).toBeGreaterThan(-1)
	const rest = workflow.slice(start + 1)
	const next = rest.slice(name.length + 4).search(/\n {2}[a-z0-9-]+:\n/)
	return next === -1 ? rest : rest.slice(0, next + name.length + 4)
}

describe('the extension workflow on a pull request', () => {
	it('runs when a pull request changes the extension manifest', () => {
		expect(workflow).toMatch(/pull_request:[\s\S]*?paths:[^\n]*"browser-extension\/\*\*"/)
	})

	it('tests, lints and builds the Chrome and Firefox targets', () => {
		const steps = job('check-and-build')
		for (const command of ['npm test', 'npm run lint', 'npm run build', 'npm run build:firefox']) {
			expect(steps, command).toMatch(new RegExp(`run: ${command}\\n`))
		}
	})

	it('builds the Firefox package twice and compares the hashes', () => {
		expect(job('check-and-build')).toMatch(/run: npm run test:reproducible\n/)
		const script = readFileSync(resolve(__dirname, 'reproducible-build.sh'), 'utf8')
		expect(script).toMatch(/wxt zip -b firefox/)
		expect(script).toMatch(/\[ "\$first" != "\$second" \]/)
	})

	it('reaches no store credential: no secret, no environment, a read-only token', () => {
		expect(workflow).toMatch(/\npermissions:\n {2}contents: read\n/)
		expect(workflow).not.toMatch(/\$\{\{\s*secrets\./)
		expect(workflow).not.toMatch(/\n\s+environment:/)
		expect(workflow).not.toMatch(/extension-stores/)
	})
})
