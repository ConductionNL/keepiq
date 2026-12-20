/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The release named for an older partner comes from the server: a 409
 * `partner_upgrade_required` without a version of its own is worded with the
 * release the `loginValueFields` initial state names, and the web app keeps
 * no release number of its own.
 *
 * @spec openspec/specs/login-one-time-codes/spec.md#scenario-the-release-named-for-an-older-partner
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const loadState = vi.fn()
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (...args) => loadState(...args),
}))

const { partnerUpgradeText } =
	await import('../../src/store/modules/federatedShare.js')

const REFUSAL = {
	response: { status: 409, data: { error: 'partner_upgrade_required' } },
}

describe('the release named for an older partner', () => {
	beforeEach(() => {
		loadState.mockReset()
	})

	it('names the release the loginValueFields initial state declares', () => {
		loadState.mockImplementation((app, key, fallback) =>
			key === 'loginValueFields' ? { since: '0.3.12' } : fallback,
		)

		expect(partnerUpgradeText(REFUSAL)).toContain('Keepiq 0.3.12 or later')
	})

	it('follows a server that declares another release, with no number of its own', () => {
		loadState.mockImplementation((app, key, fallback) =>
			key === 'loginValueFields' ? { since: '1.7.0' } : fallback,
		)

		const text = partnerUpgradeText(REFUSAL)
		expect(text).toContain('Keepiq 1.7.0 or later')
		expect(text).not.toContain('0.3.12')
	})
})
