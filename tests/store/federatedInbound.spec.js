/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The inbound federated shares store (`federatedInbound.js`): loading the
 * list, the shares still pending, and answering one.
 *
 * @spec openspec/specs/federated-sharing/spec.md#scenario-bob-accepts-a-shared-login
 */

import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: http }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

const { useFederatedInboundStore } =
	await import('../../src/store/modules/federatedInbound.js')

beforeEach(() => {
	setActivePinia(createPinia())
	http.get.mockReset()
	http.post.mockReset()
})

describe('federated inbound shares', () => {
	it('loads the list and says which shares still wait for an answer', async () => {
		http.get.mockResolvedValue({
			data: [
				{ id: 'a', status: 'pending' },
				{ id: 'b', status: 'accepted' },
				{ id: 'c', status: 'pending' },
			],
		})
		const store = useFederatedInboundStore()

		await store.fetch()

		expect(http.get).toHaveBeenCalledWith(
			'/apps/keepiq/api/v1/federation/incoming',
		)
		expect(store.shares).toHaveLength(3)
		expect(store.pending.map((share) => share.id)).toEqual(['a', 'c'])
		expect(store.loading).toBe(false)
		expect(store.error).toBeNull()
	})

	it('keeps an empty list when the server answers something other than a list', async () => {
		http.get.mockResolvedValue({ data: { oops: true } })
		const store = useFederatedInboundStore()

		await store.fetch()

		expect(store.shares).toEqual([])
	})

	it('shows the server message when the list cannot be loaded, then the thrown message, then a code', async () => {
		const store = useFederatedInboundStore()

		http.get.mockRejectedValueOnce({
			response: { data: { message: 'Federation is off' } },
		})
		await store.fetch()
		expect(store.error).toBe('Federation is off')

		http.get.mockRejectedValueOnce(new Error('offline'))
		await store.fetch()
		expect(store.error).toBe('offline')

		http.get.mockRejectedValueOnce({})
		await store.fetch()
		expect(store.error).toBe('load_failed')
		expect(store.loading).toBe(false)
	})

	it('answers a share and puts the answered share in the list in its place', async () => {
		http.get.mockResolvedValue({
			data: [
				{ id: 'a', status: 'pending' },
				{ id: 'b', status: 'pending' },
			],
		})
		const store = useFederatedInboundStore()
		await store.fetch()
		http.post.mockResolvedValue({ data: { id: 'a', status: 'accepted' } })

		const answered = await store.answer('a', 'accept')

		expect(http.post).toHaveBeenCalledWith(
			'/apps/keepiq/api/v1/federation/incoming/a/accept',
		)
		expect(answered).toEqual({ id: 'a', status: 'accepted' })
		expect(store.shares).toEqual([
			{ id: 'a', status: 'accepted' },
			{ id: 'b', status: 'pending' },
		])
		expect(store.pending.map((share) => share.id)).toEqual(['b'])
		expect(store.busyId).toBeNull()
	})

	it('marks the share busy while it is answered', async () => {
		let release
		http.post.mockReturnValue(
			new Promise((resolve) => {
				release = resolve
			}),
		)
		const store = useFederatedInboundStore()

		const answering = store.answer('a', 'decline')
		expect(store.busyId).toBe('a')

		release({ data: { id: 'a', status: 'declined' } })
		await answering
		expect(store.busyId).toBeNull()
	})

	it('keeps the list, says why and rethrows when an answer fails', async () => {
		http.get.mockResolvedValue({ data: [{ id: 'a', status: 'pending' }] })
		const store = useFederatedInboundStore()
		await store.fetch()
		const failure = { response: { data: { message: 'Sender unreachable' } } }
		http.post.mockRejectedValue(failure)

		await expect(store.answer('a', 'accept')).rejects.toBe(failure)

		expect(store.error).toBe('Sender unreachable')
		expect(store.shares).toEqual([{ id: 'a', status: 'pending' }])
		expect(store.busyId).toBeNull()

		http.post.mockRejectedValue({})
		await expect(store.answer('a', 'accept')).rejects.toBeDefined()
		expect(store.error).toBe('answer_failed')
	})
})
