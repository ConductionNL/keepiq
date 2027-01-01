/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The small pure helpers around secrets: type labels and which types can be
 * created or requested, the unique sharee list, the placement of a secret,
 * the snooze check of a honey alert and the password confirmation.
 *
 * @spec openspec/specs/secrets/spec.md#requirement-secret-types
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const confirm = vi.hoisted(() => ({ confirmPassword: vi.fn() }))
vi.mock('@nextcloud/l10n', () => ({ translate: (app, text) => `[${app}] ${text}` }))
vi.mock('@nextcloud/password-confirmation', () => confirm)

const types = await import('../../src/utils/secretTypes.js')
const { uniqueSharees } = await import('../../src/utils/sharees.js')
const { secretPlacement } = await import('../../src/utils/secretPlacement.js')
const { isSnoozed } = await import('../../src/utils/honeyAlerts.js')
const { confirmPasswordFirst } =
	await import('../../src/utils/passwordConfirmation.js')

describe('secret types', () => {
	it('translates the label of a type, falls back to its name and gives nothing without a type', () => {
		expect(types.secretTypeLabel({ label: 'Login', name: 'login' })).toBe(
			'[keepiq] Login',
		)
		expect(types.secretTypeLabel({ name: 'card' })).toBe('[keepiq] card')
		expect(types.secretTypeLabel({})).toBe('')
		expect(types.secretTypeLabel(null)).toBe('')
		expect(types.secretTypeLabel(undefined)).toBe('')
	})

	it('creates every type but the one-time code and the passkey', () => {
		expect(types.isCreatableType({ name: 'login' })).toBe(true)
		expect(types.isCreatableType({ name: 'totp' })).toBe(false)
		expect(types.isCreatableType({ name: 'passkey' })).toBe(false)
		expect(types.isCreatableType(null)).toBe(false)
	})

	it('does not let a request ask for a card, an identity, a code seed or a passkey', () => {
		for (const name of ['card', 'identity', 'totp', 'passkey']) {
			expect(types.isRequestableTypeName(name)).toBe(false)
		}
		expect(types.isRequestableTypeName('login')).toBe(true)
		expect(types.isRequestableTypeName('note')).toBe(true)
	})

	it('keeps its lists of excluded types frozen', () => {
		expect(Object.isFrozen(types.NOT_CREATABLE_TYPE_NAMES)).toBe(true)
		expect(Object.isFrozen(types.NOT_REQUESTABLE_TYPE_NAMES)).toBe(true)
	})
})

describe('uniqueSharees', () => {
	it('lists each recipient once, labelled, and skips rows without one', () => {
		const rows = [
			{ value: { shareWith: 'alice' }, label: 'Alice A' },
			{ value: { shareWith: 'alice' }, label: 'Alice again' },
			{ value: { shareWith: 'bob' } },
			{ value: { shareWith: '' }, label: 'Nobody' },
			{ label: 'No value' },
			null,
		]

		expect(uniqueSharees(rows)).toEqual([
			{ id: 'alice', label: 'Alice A' },
			{ id: 'bob', label: 'bob' },
		])
	})
})

describe('secretPlacement', () => {
	it('keeps the name and defaults a missing url, type and folder to null', () => {
		expect(secretPlacement({ name: 'Bank', password: 'x' })).toEqual({
			name: 'Bank',
			url: null,
			typeId: null,
			folderId: null,
		})
		expect(
			secretPlacement({
				name: 'Bank',
				url: 'https://b.test',
				typeId: 3,
				folderId: 0,
			}),
		).toEqual({
			name: 'Bank',
			url: 'https://b.test',
			typeId: 3,
			folderId: 0,
		})
	})
})

describe('isSnoozed', () => {
	beforeEach(() => {
		vi.useFakeTimers()
		vi.setSystemTime(new Date('2026-06-15T12:00:00Z'))
	})

	afterEach(() => {
		vi.useRealTimers()
	})

	it('is snoozed only while the snooze lies ahead', () => {
		expect(isSnoozed({ snoozedUntil: '2026-06-15T13:00:00Z' })).toBe(true)
		expect(isSnoozed({ snoozedUntil: '2026-06-15T11:00:00Z' })).toBe(false)
		expect(isSnoozed({ snoozedUntil: '2026-06-15T12:00:00Z' })).toBe(false)
		expect(isSnoozed({ snoozedUntil: null })).toBe(false)
		expect(isSnoozed({})).toBe(false)
	})
})

describe('confirmPasswordFirst', () => {
	it('asks Nextcloud to confirm the password and waits for it', async () => {
		confirm.confirmPassword.mockResolvedValue(undefined)

		await confirmPasswordFirst()

		expect(confirm.confirmPassword).toHaveBeenCalledTimes(1)
	})

	it('stops when the password is not confirmed', async () => {
		confirm.confirmPassword.mockRejectedValue(new Error('cancelled'))

		await expect(confirmPasswordFirst()).rejects.toThrow(
			'Your Nextcloud password was not confirmed',
		)
	})
})
