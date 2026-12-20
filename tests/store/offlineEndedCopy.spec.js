/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * An offline snapshot taken before a copy's end date: after the end, opening
 * that copy offline decrypts nothing, asks the server nothing, and says the
 * access ended. A copy whose end is still ahead opens from the same snapshot.
 *
 * @spec openspec/specs/expiring-shares/spec.md#scenario-an-offline-snapshot-past-the-end-date
 */

import axios from '@nextcloud/axios'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../../src/crypto/index.js', () => ({
	importPublicKey: vi.fn(async (pem) => `KEY(${pem})`),
	rsaEncrypt: vi.fn(async (value) => `ENC(${value})`),
	rsaDecrypt: vi.fn(async (value) =>
		String(value).replace(/^ENC\((.*)\)$/s, '$1'),
	),
}))

import { rsaDecrypt } from '../../src/crypto/index.js'
import { useOfflineStore } from '../../src/store/modules/offline.js'
import { useSecretStore } from '../../src/store/modules/secret.js'
import { useSessionStore } from '../../src/store/modules/session.js'

describe("Carla's offline snapshot of a copy whose end date passed", () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.restoreAllMocks()
		rsaDecrypt.mockClear()
		useSessionStore().cryptoKey = { fake: true }
		const offline = useOfflineStore()
		offline.servedFromCache = true
		offline.vault = {
			secrets: [
				{
					id: 'ended',
					name: 'Supplier portal',
					key: 'ENC(pw)',
					accessExpiresAt: '2020-01-01T00:00:00Z',
				},
				{
					id: 'running',
					name: 'Wiki',
					key: 'ENC(wiki)',
					accessExpiresAt: '2999-01-01T00:00:00Z',
				},
			],
			folders: [],
		}
	})

	it('decrypts nothing, asks the server nothing and says the access ended', async () => {
		const get = vi.spyOn(axios, 'get')
		const store = useSecretStore()

		await expect(store.fetchSecret('ended')).rejects.toThrow(
			'Your access to this secret has ended',
		)

		expect(rsaDecrypt).not.toHaveBeenCalled()
		expect(get).not.toHaveBeenCalled()
		expect(store.currentSecret?.key).not.toBe('pw')
	})

	it('still opens a copy whose end is ahead from the same snapshot', async () => {
		const opened = await useSecretStore().fetchSecret('running')

		expect(opened.key).toBe('wiki')
	})
})
