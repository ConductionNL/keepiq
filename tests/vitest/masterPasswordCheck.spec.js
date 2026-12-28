/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The master-password re-auth the print, QR and export dialogs share: the
 * confirm button waits while nothing is typed or a check runs, a wrong
 * password says why, and the field is cleared after every check. Options-object
 * style, like SecretDetailSidebar.clone.spec.js.
 *
 * @spec openspec/specs/secret-item-actions/spec.md#requirement-print-a-login-or-show-its-password-as-a-qr-code
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { verifyMasterPassword } from '../../src/crypto/reauth.js'
import masterPasswordCheck from '../../src/mixins/masterPasswordCheck.js'

vi.mock('../../src/crypto/reauth.js', () => ({
	verifyMasterPassword: vi.fn(),
}))

const { computed, methods } = masterPasswordCheck

function dialog(extra = {}) {
	const ctx = {
		masterPassword: 'correct horse',
		busy: false,
		error: null,
		sessionStore: { encryptedPrivateKey: 'wrapped-key' },
		t: (_app, text) => text,
		...extra,
	}
	for (const [name, fn] of Object.entries(methods)) {
		ctx[name] = fn.bind(ctx)
	}
	return ctx
}

beforeEach(() => {
	verifyMasterPassword.mockReset()
})

describe('masterPasswordPending', () => {
	it('waits while nothing is typed', () => {
		expect(
			computed.masterPasswordPending.call(dialog({ masterPassword: '' })),
		).toBe(true)
	})

	it('waits while a check runs', () => {
		expect(computed.masterPasswordPending.call(dialog({ busy: true }))).toBe(
			true,
		)
	})

	it('is ready once a password is typed and no check runs', () => {
		expect(computed.masterPasswordPending.call(dialog())).toBe(false)
	})
})

describe('masterPasswordVerified', () => {
	it("checks the typed password against the session's wrapped private key", async () => {
		verifyMasterPassword.mockResolvedValue(true)
		const ctx = dialog()

		expect(await ctx.masterPasswordVerified()).toBe(true)

		expect(verifyMasterPassword).toHaveBeenCalledWith(
			'wrapped-key',
			'correct horse',
		)
		expect(ctx.error).toBeNull()
	})

	it('says why when the password does not open the key', async () => {
		verifyMasterPassword.mockResolvedValue(false)
		const ctx = dialog()

		expect(await ctx.masterPasswordVerified()).toBe(false)

		expect(ctx.error).toBe('Incorrect master password')
	})
})

describe('masterPasswordChecked', () => {
	it('ignores a call while nothing is typed', async () => {
		const ctx = dialog({ masterPassword: '' })

		expect(await ctx.masterPasswordChecked()).toBe(false)

		expect(verifyMasterPassword).not.toHaveBeenCalled()
		expect(ctx.busy).toBe(false)
	})

	it('ignores a call while a check already runs', async () => {
		const ctx = dialog({ busy: true })

		expect(await ctx.masterPasswordChecked()).toBe(false)

		expect(verifyMasterPassword).not.toHaveBeenCalled()
		expect(ctx.masterPassword).toBe('correct horse')
	})

	it('clears the field and the busy flag after a right password', async () => {
		verifyMasterPassword.mockResolvedValue(true)
		const ctx = dialog({ error: 'old error' })

		expect(await ctx.masterPasswordChecked()).toBe(true)

		expect(ctx.masterPassword).toBe('')
		expect(ctx.busy).toBe(false)
		expect(ctx.error).toBeNull()
	})

	it('shows the error and still clears the field after a wrong password', async () => {
		verifyMasterPassword.mockResolvedValue(false)
		const ctx = dialog()

		expect(await ctx.masterPasswordChecked()).toBe(false)

		expect(ctx.error).toBe('Incorrect master password')
		expect(ctx.masterPassword).toBe('')
		expect(ctx.busy).toBe(false)
	})

	it('clears the field and the busy flag when the check itself fails', async () => {
		verifyMasterPassword.mockRejectedValue(new Error('crypto unavailable'))
		const ctx = dialog()

		await expect(ctx.masterPasswordChecked()).rejects.toThrow(
			'crypto unavailable',
		)

		expect(ctx.masterPassword).toBe('')
		expect(ctx.busy).toBe(false)
	})

	it('holds the busy flag while the check runs', async () => {
		let release
		verifyMasterPassword.mockReturnValue(
			new Promise((resolve) => {
				release = resolve
			}),
		)
		const ctx = dialog()

		const pending = ctx.masterPasswordChecked()
		expect(ctx.busy).toBe(true)
		release(true)
		await pending

		expect(ctx.busy).toBe(false)
	})
})
