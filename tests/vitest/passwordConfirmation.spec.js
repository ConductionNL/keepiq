/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

import { describe, expect, it, vi } from 'vitest'

const confirmPassword = vi.fn()

vi.mock('@nextcloud/password-confirmation', () => ({ confirmPassword }))
vi.mock('@nextcloud/l10n', () => ({ translate: (_app, text) => text }))

const { confirmPasswordFirst } = await import(
	'../../src/utils/passwordConfirmation.js'
)

describe('confirmPasswordFirst', () => {
	it('resolves when the password is confirmed', async () => {
		confirmPassword.mockResolvedValueOnce(undefined)
		await expect(confirmPasswordFirst()).resolves.toBeUndefined()
	})

	it('rejects with a worded message instead of the library text "Dialog closed"', async () => {
		confirmPassword.mockRejectedValueOnce(new Error('Dialog closed'))
		const failure = await confirmPasswordFirst().catch((e) => e)
		expect(failure).toBeInstanceOf(Error)
		expect(failure.message).toBe(
			'Your Nextcloud password was not confirmed, so nothing was changed.',
		)
		expect(failure.message).not.toContain('Dialog closed')
	})
})
