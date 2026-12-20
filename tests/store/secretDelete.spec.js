/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Deleting a secret through the store (the delete path a duplicate merge
 * uses): the DELETE goes to the secret's own endpoint and the row leaves
 * the vault list, while the other rows stay.
 *
 * @spec openspec/specs/vault-duplicates/spec.md#scenario-a-vault-user-merges-an-exact-duplicate-group
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useSecretStore } from '../../src/store/modules/secret.js'

describe('secret store: delete', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
		store = useSecretStore()
	})

	it('deletes on the server and drops only that row from the vault list', async () => {
		const del = vi.spyOn(axios, 'delete').mockResolvedValue({ data: {} })
		store.secrets = [
			{ id: 'a', name: 'GitHub' },
			{ id: 'b', name: 'github.com' },
		]

		await store.deleteSecret('b')

		expect(del).toHaveBeenCalledTimes(1)
		expect(del.mock.calls[0][0]).toContain('/api/v1/secrets/b')
		expect(store.secrets.map((s) => s.id)).toEqual(['a'])
	})

	it('keeps the row in the list when the server refuses the delete', async () => {
		vi.spyOn(axios, 'delete').mockRejectedValue(new Error('403'))
		store.secrets = [{ id: 'a' }, { id: 'b' }]

		await expect(store.deleteSecret('b')).rejects.toThrow('403')

		expect(store.secrets.map((s) => s.id)).toEqual(['a', 'b'])
	})
})
