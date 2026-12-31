/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The mobile rules of app.css keep the core flows on one column without
 * horizontal scroll and give the reveal, copy and primary actions a 44px
 * touch target on a narrow viewport.
 *
 * @spec openspec/specs/mobile-pwa/spec.md#scenario-core-flows-are-usable-one-handed-on-mobile
 */

import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it } from 'vitest'

const css = fs.readFileSync(
	path.resolve(__dirname, '../../src/assets/app.css'),
	'utf8',
)

/** The body of the narrow-viewport media block, braces balanced. */
function mobileBlock() {
	const start = css.indexOf('@media (max-width: 500px) {')
	expect(start, 'app.css has a narrow-viewport media block').toBeGreaterThan(-1)
	let depth = 0
	for (let i = css.indexOf('{', start); i < css.length; i++) {
		if (css[i] === '{') depth++
		if (css[i] === '}' && --depth === 0) return css.slice(start, i + 1)
	}
	throw new Error('unbalanced media block')
}

/** The declarations of the rule whose selector list contains the given selector. */
function ruleFor(block, selector) {
	const rule = [...block.matchAll(/([^{}]+)\{([^{}]*)\}/g)].find(([, selectors]) =>
		selectors.includes(selector),
	)
	expect(rule, `a rule for ${selector}`).toBeTruthy()
	return rule[2]
}

describe('mobile core flows (app.css)', () => {
	it('never lets the page force horizontal scroll', () => {
		const rule = css.match(
			/#content,\s*#content \[data-testid='cn-page'\][^{]*\{([^}]*)\}/,
		)
		expect(rule?.[1]).toMatch(/max-width:\s*100%/)
		expect(rule?.[1]).toMatch(/overflow-x:\s*hidden/)
	})

	it('stacks the detail and list actions in one column', () => {
		const rule = ruleFor(mobileBlock(), '#content .secret-detail__actions,')
		expect(rule).toMatch(/flex-direction:\s*column/)
	})

	it.each([
		'#content .button-vue,',
		'#content .copy-button button',
		'#content .password-field button',
		'#content .totp-display button',
		"#content [role='button']",
	])('gives %s a 44px touch target', (selector) => {
		const rule = ruleFor(mobileBlock(), selector.replace(/,$/, ''))
		expect(rule).toMatch(/min-height:\s*44px/)
		expect(rule).toMatch(/min-width:\s*44px/)
	})

	it('makes the lock screen form and search full width', () => {
		const rule = ruleFor(mobileBlock(), '#content .lock-screen__form')
		expect(rule).toMatch(/width:\s*100%/)
	})
})
