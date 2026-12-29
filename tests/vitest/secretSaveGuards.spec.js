/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for src/mixins/secretSaveGuards.js: what the create and edit
 * secret dialogs check before a save.
 *
 * @spec openspec/specs/secrets-write-ui/spec.md#requirement-create-a-secret-from-the-ui
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const fetchPolicy = vi.fn()
const evaluateHibp = vi.fn()
vi.mock('../../src/policy/policy.js', () => ({
	fetchPolicy: (...args) => fetchPolicy(...args),
	evaluateHibp: (...args) => evaluateHibp(...args),
}))

const offline = { readOnly: false }
vi.mock('../../src/store/modules/offline.js', () => ({
	useOfflineStore: () => offline,
}))

const typeStore = { types: [], fetchTypes: vi.fn() }
vi.mock('../../src/store/modules/secretType.js', () => ({
	useSecretTypeStore: () => typeStore,
}))

const { secretSaveGuards } = await import('../../src/mixins/secretSaveGuards.js')

/**
 * A stand-in for the dialog the mixin is applied to.
 *
 * @param {object} state The dialog's own data
 * @return {object} The dialog with the mixin's methods bound to it
 */
function dialog(state = {}) {
	const vm = {
		policy: null,
		canSubmit: true,
		canAddFiles: true,
		typedFields: [],
		typedValues: {},
		typedMissing: [],
		selectedTypeName: 'login',
		value: 'hunter2',
		error: null,
		saving: true,
		...state,
	}
	for (const [name, fn] of Object.entries(secretSaveGuards.methods)) {
		vm[name] = fn.bind(vm)
	}
	return vm
}

describe('secretSaveGuards mixin', () => {
	beforeEach(() => {
		fetchPolicy.mockReset()
		evaluateHibp.mockReset()
		typeStore.types = []
		typeStore.fetchTypes.mockReset()
		offline.readOnly = false
	})

	describe('filesUnavailable', () => {
		const reason = (vm) => secretSaveGuards.computed.filesUnavailable.call(vm)

		it('is empty when files can be added', () => {
			expect(reason({ canAddFiles: true })).toBe('')
		})

		it('says files cannot be added while offline', () => {
			offline.readOnly = true
			expect(reason({ canAddFiles: false })).toBe(
				'Files cannot be added while you are offline. Remove them to save.',
			)
		})

		it('says files can only be added to an owned secret when online', () => {
			expect(reason({ canAddFiles: false })).toBe(
				'Files can only be added to a secret you own. Remove them to save.',
			)
		})
	})

	describe('loadPolicyAndTypes', () => {
		it('keeps the loaded policy and fetches the secret types when none are cached', async () => {
			fetchPolicy.mockResolvedValue({ minLength: 12 })
			const vm = dialog()

			await vm.loadPolicyAndTypes()

			expect(vm.policy).toEqual({ minLength: 12 })
			expect(typeStore.fetchTypes).toHaveBeenCalledTimes(1)
		})

		it('does not fetch the secret types again when they are cached', async () => {
			fetchPolicy.mockResolvedValue({})
			typeStore.types = [{ name: 'login' }]
			const vm = dialog()

			await vm.loadPolicyAndTypes()

			expect(typeStore.fetchTypes).not.toHaveBeenCalled()
		})
	})

	describe('saveBlocked', () => {
		it('blocks when saving is not allowed, without marking fields', () => {
			const vm = dialog({
				canSubmit: false,
				typedFields: [{ key: 'user', required: true }],
			})

			expect(vm.saveBlocked()).toBe(true)
			expect(vm.typedMissing).toEqual([])
		})

		it('blocks and marks a required typed field that is empty', () => {
			const vm = dialog({
				typedFields: [
					{ key: 'user', required: true },
					{ key: 'note', required: false },
				],
				typedValues: { user: '   ', note: '' },
			})

			expect(vm.saveBlocked()).toBe(true)
			expect(vm.typedMissing).toEqual(['user'])
		})

		it('lets the save run when every required field is filled', () => {
			const vm = dialog({
				typedMissing: ['user'],
				typedFields: [{ key: 'user', required: true }],
				typedValues: { user: 'ada' },
			})

			expect(vm.saveBlocked()).toBe(false)
			expect(vm.typedMissing).toEqual([])
		})
	})

	describe('breachBlocked', () => {
		it('asks the policy about the typed value', async () => {
			evaluateHibp.mockResolvedValue(null)
			const policy = { hibp: true }
			const vm = dialog({ policy })

			await vm.breachBlocked()

			expect(evaluateHibp).toHaveBeenCalledWith(policy, 'login', 'hunter2')
		})

		it('lets the save go on when the value is not refused', async () => {
			evaluateHibp.mockResolvedValue(null)
			const vm = dialog()

			expect(await vm.breachBlocked()).toBe(false)
			expect(vm.error).toBeNull()
			expect(vm.saving).toBe(true)
		})

		it('shows the reason and ends the save when the value is breached', async () => {
			evaluateHibp.mockResolvedValue('This value appears in a data breach.')
			const vm = dialog()

			expect(await vm.breachBlocked()).toBe(true)
			expect(vm.error).toBe('This value appears in a data breach.')
			expect(vm.saving).toBe(false)
		})
	})
})
