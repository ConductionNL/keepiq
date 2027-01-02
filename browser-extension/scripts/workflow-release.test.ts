import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * What a tag `extension-v<semver>` runs, read from the workflow itself.
 *
 * @spec openspec/specs/extension-store-release/spec.md#scenario-a-tag-ships-to-the-stores
 */
const workflow = readFileSync(resolve(__dirname, '../../.github/workflows/extension-release.yml'), 'utf8')

/** The text of one job, between its key and the next job key. */
function job(name: string): string {
	const start = workflow.indexOf(`\n  ${name}:\n`)
	expect(start, `job ${name}`).toBeGreaterThan(-1)
	const rest = workflow.slice(start + 1)
	const next = rest.slice(name.length + 4).search(/\n {2}[a-z0-9-]+:\n/)
	return next === -1 ? rest : rest.slice(0, next + name.length + 4)
}

describe('the extension release workflow', () => {
	it('starts on an extension-v tag, on a schedule and by hand', () => {
		expect(workflow).toMatch(/push:\n\s+tags: \["extension-v\*"\]/)
		expect(workflow).toMatch(/schedule:\n\s+- cron:/)
		expect(workflow).toMatch(/workflow_dispatch:\n\s+inputs:\n\s+version:/)
	})

	it('packages only when the tag names the version in package.json, and tests first', () => {
		const steps = job('package')
		expect(steps).toContain('extension-v${version}')
		expect(steps.indexOf('npm test')).toBeGreaterThan(steps.indexOf('extension-v${version}'))
		expect(steps).toMatch(/run: npm run zip\n/)
		expect(steps).toMatch(/run: npm run zip:firefox\n/)
	})

	it('keeps every store secret out of the packaging job', () => {
		expect(job('package')).not.toMatch(/secrets\./)
		expect(job('package')).not.toMatch(/environment:/)
	})

	it('submits to all three stores only behind the extension-stores environment', () => {
		const steps = job('publish')
		expect(steps).toMatch(/needs: package/)
		expect(steps).toMatch(/environment: extension-stores\n/)
		for (const flag of ['--chrome-zip', '--firefox-zip', '--firefox-sources-zip', '--edge-zip']) expect(steps).toContain(flag)
		expect(steps).toMatch(/--edge-zip \.output\/\*-chrome\.zip/)
		expect(workflow.match(/environment:/g)).toHaveLength(1)
	})

	it('attaches the Chrome zip and the Firefox package to the release of the tag', () => {
		const steps = job('publish')
		expect(steps).toMatch(/gh release create "\$\{GITHUB_REF_NAME\}"[\s\S]*\*-chrome\.zip[\s\S]*\*-firefox\.zip/)
	})

	it('attaches the signed Firefox file after the review, through the checking script', () => {
		const steps = job('signed-firefox')
		expect(steps).toMatch(/if: github\.event_name != 'push'/)
		expect(steps).toContain('node scripts/signed-firefox.ts')
		expect(steps).toContain('gh release upload')
		expect(steps).not.toMatch(/secrets\./)
	})
})
