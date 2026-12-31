/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for src/mixins/masterPasswordCheck.js: the fresh master-password
 * re-auth that a dialog runs before it writes or sends vault data.
 *
 * @spec openspec/specs/secret-export/spec.md
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const verifyMasterPassword = vi.fn()
vi.mock('../../src/crypto/reauth.js', () => ({
	verifyMasterPassword: (...args) => verifyMasterPassword(...args),
}))

const { default: mixin } = await import('../../src/mixins/masterPasswordCheck.js')

/**
 * A stand-in for the dialog the mixin is applied to.
 *
 * @param {object} state The dialog's own data
 * @return {object} The dialog with the mixin's methods bound to it
 */
function dialog(state = {}) {
	const vm = {
		sessionStore: { encryptedPrivateKey: 'wrapped-key' },
		masterPassword: '',
		busy: false,
		error: null,
		t: (app, text) => text,
		...state,
	}
	vm.masterPasswordVerified = mixin.methods.masterPasswordVerified.bind(vm)
	vm.masterPasswordChecked = mixin.methods.masterPasswordChecked.bind(vm)
	return vm
}

describe('masterPasswordCheck mixin', () => {
	beforeEach(() => {
		verifyMasterPassword.mockReset()
	})

	describe('masterPasswordPending', () => {
		const pending = (vm) => mixin.computed.masterPasswordPending.call(vm)

		it('waits while nothing is typed', () => {
			expect(pending({ masterPassword: '', busy: false })).toBe(true)
		})

		it('waits while a check runs', () => {
			expect(pending({ masterPassword: 'secret', busy: true })).toBe(true)
		})

		it('lets the confirm button through once something is typed and no check runs', () => {
			expect(pending({ masterPassword: 'secret', busy: false })).toBe(false)
		})
	})

	describe('masterPasswordVerified', () => {
		it('checks the typed password against the wrapped private key', async () => {
			verifyMasterPassword.mockResolvedValue(true)
			const vm = dialog({ masterPassword: 'secret' })

			expect(await vm.masterPasswordVerified()).toBe(true)
			expect(verifyMasterPassword).toHaveBeenCalledWith(
				'wrapped-key',
				'secret',
			)
			expect(vm.error).toBeNull()
		})

		it('shows why when the password does not open the vault key', async () => {
			verifyMasterPassword.mockResolvedValue(false)
			const vm = dialog({ masterPassword: 'wrong' })

			expect(await vm.masterPasswordVerified()).toBe(false)
			expect(vm.error).toBe('Incorrect master password')
		})
	})

	describe('masterPasswordChecked', () => {
		it('ignores a call while a check already runs', async () => {
			const vm = dialog({ masterPassword: 'secret', busy: true })

			expect(await vm.masterPasswordChecked()).toBe(false)
			expect(verifyMasterPassword).not.toHaveBeenCalled()
			expect(vm.masterPassword).toBe('secret')
		})

		it('ignores a call when nothing is typed', async () => {
			const vm = dialog()

			expect(await vm.masterPasswordChecked()).toBe(false)
			expect(verifyMasterPassword).not.toHaveBeenCalled()
		})

		it('clears the field, the busy flag and an earlier error after a good password', async () => {
			verifyMasterPassword.mockResolvedValue(true)
			const vm = dialog({ masterPassword: 'secret', error: 'old error' })

			expect(await vm.masterPasswordChecked()).toBe(true)
			expect(vm.masterPassword).toBe('')
			expect(vm.busy).toBe(false)
			expect(vm.error).toBeNull()
		})

		it('clears the field after a wrong password and keeps the error', async () => {
			verifyMasterPassword.mockResolvedValue(false)
			const vm = dialog({ masterPassword: 'wrong' })

			expect(await vm.masterPasswordChecked()).toBe(false)
			expect(vm.masterPassword).toBe('')
			expect(vm.busy).toBe(false)
			expect(vm.error).toBe('Incorrect master password')
		})

		it('marks the dialog busy while the proof runs and frees it when the proof throws', async () => {
			let busyDuringCheck = null
			const vm = dialog({ masterPassword: 'secret' })
			verifyMasterPassword.mockImplementation(async () => {
				busyDuringCheck = vm.busy
				throw new Error('crypto unavailable')
			})

			await expect(vm.masterPasswordChecked()).rejects.toThrow(
				'crypto unavailable',
			)
			expect(busyDuringCheck).toBe(true)
			expect(vm.busy).toBe(false)
			expect(vm.masterPassword).toBe('')
		})
	})
})
