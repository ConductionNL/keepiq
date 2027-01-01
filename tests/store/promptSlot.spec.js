/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The slot behind the app-wide password prompts (`promptSlot.js`): one waiting
 * caller, settled by a right password, rejected by a cancel or a second open.
 *
 * @spec openspec/changes/archive/2026-11-17-crypto-item-reprompt/tasks.md#task-2.1
 */

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ translate: (app, text) => text }))

const { createPromptSlot } = await import('../../src/store/modules/promptSlot.js')

class Cancelled extends Error {}

/** A prompt store's state, closed. */
const state = () => ({ open: false, error: '', checking: false })

describe('createPromptSlot', () => {
	it('opens the prompt clean and resolves the caller with the value of a right password', async () => {
		const slot = createPromptSlot(Cancelled)
		const store = { ...state(), error: 'old', checking: true }

		const waiting = slot.open(store)
		expect(store).toEqual({ open: true, error: '', checking: false })

		const accepted = await slot.check(
			store,
			'pw',
			async (password) => password === 'pw',
			'proof',
		)

		expect(accepted).toBe(true)
		expect(store.open).toBe(false)
		expect(store.checking).toBe(false)
		await expect(waiting).resolves.toBe('proof')
	})

	it('keeps the prompt open with an error for a wrong password, and still accepts a later right one', async () => {
		const slot = createPromptSlot(Cancelled)
		const store = state()
		const waiting = slot.open(store)

		const first = await slot.check(store, 'wrong', async () => false, 'v')

		expect(first).toBe(false)
		expect(store.open).toBe(true)
		expect(store.error).toBe('That master password is not right.')
		expect(store.checking).toBe(false)

		expect(await slot.check(store, 'right', async () => true, 'v')).toBe(true)
		expect(store.error).toBe('')
		await expect(waiting).resolves.toBe('v')
	})

	it('checks nothing while nobody waits or when the password is empty', async () => {
		const slot = createPromptSlot(Cancelled)
		const verify = vi.fn(async () => true)

		expect(await slot.check(state(), 'pw', verify)).toBe(false)

		slot.open(state())
		expect(await slot.check(state(), '', verify)).toBe(false)
		expect(verify).not.toHaveBeenCalled()
	})

	it('clears the checking flag when the check itself throws', async () => {
		const slot = createPromptSlot(Cancelled)
		const store = state()
		slot.open(store)

		await expect(
			slot.check(store, 'pw', async () => {
				throw new Error('offline')
			}),
		).rejects.toThrow('offline')

		expect(store.checking).toBe(false)
		expect(store.open).toBe(true)
	})

	it('rejects the waiting caller with the cancellation error when the prompt is cancelled', async () => {
		const slot = createPromptSlot(Cancelled)
		const store = state()
		const waiting = slot.open(store)
		store.error = 'stale'

		slot.cancel(store)

		expect(store.open).toBe(false)
		expect(store.error).toBe('')
		await expect(waiting).rejects.toBeInstanceOf(Cancelled)
	})

	it('closes quietly when cancelled with nobody waiting', () => {
		const slot = createPromptSlot(Cancelled)
		const store = { ...state(), open: true, error: 'x' }

		expect(() => slot.cancel(store)).not.toThrow()
		expect(store).toMatchObject({ open: false, error: '' })
	})

	it('rejects the first caller when a second one opens, and serves the second', async () => {
		const slot = createPromptSlot(Cancelled)
		const store = state()
		const first = slot.open(store)
		const second = slot.open(store)

		await expect(first).rejects.toBeInstanceOf(Cancelled)
		await slot.check(store, 'pw', async () => true, 'two')
		await expect(second).resolves.toBe('two')
	})

	it('does not let a settled caller be cancelled again', async () => {
		const slot = createPromptSlot(Cancelled)
		const store = state()
		const waiting = slot.open(store)
		await slot.check(store, 'pw', async () => true, 'done')

		slot.cancel(store)

		await expect(waiting).resolves.toBe('done')
	})
})
