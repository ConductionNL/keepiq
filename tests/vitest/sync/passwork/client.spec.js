/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The Passwork reader against a stubbed Keepiq proxy.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-002
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-004
 */

import axios from '@nextcloud/axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
	BATCH_SIZE,
	createPassworkClient,
	PassworkClientError,
	PROXY_ROUTE,
} from '../../../../src/sync/passwork/client.js'
import { decryptItem } from '../../../../src/sync/passwork/crypto.js'
import { synthetic, syntheticProxy } from './fixtures.js'

const expected = synthetic('expected.json')

afterEach(() => {
	vi.restoreAllMocks()
})

describe('Passwork client', () => {
	it("posts to the Keepiq proxy by default and returns Passwork's body", async () => {
		const post = vi.spyOn(axios, 'post').mockResolvedValue({
			data: {
				status: 200,
				body: [{ id: 'v1', name: 'Infra' }],
				sourceSlug: 'passwork',
			},
		})
		const client = createPassworkClient()
		expect(await client.listVaults()).toEqual([{ id: 'v1', name: 'Infra' }])
		expect(post).toHaveBeenCalledWith(PROXY_ROUTE, {
			method: 'GET',
			path: '/api/v1/vaults',
			query: {},
			masterKeyHash: null,
		})
	})

	it('unlocks with the test master password and sends the master key hash on every later call', async () => {
		const proxy = syntheticProxy()
		const client = createPassworkClient({ transport: proxy.transport })
		const { masterKey, privateKey } = await client.unlock(
			expected.masterPassword,
		)
		expect(masterKey).toBe(expected.masterKey)

		const hash = client.masterKeyHash
		expect(hash).toMatch(/^[0-9a-f]{64}$/)
		expect(proxy.requests[0]).toMatchObject({
			path: '/api/v1/users/master-key/options',
			masterKeyHash: null,
		})
		expect(proxy.requests[1]).toMatchObject({
			path: '/api/v1/users/keys',
			masterKeyHash: hash,
		})

		const item = await client.getItem('6c0000000000000000000001')
		expect(proxy.requests.at(-1)).toMatchObject({
			method: 'GET',
			path: '/api/v1/items/6c0000000000000000000001',
			masterKeyHash: hash,
		})
		expect((await decryptItem(item, privateKey)).password).toBe('T3st!pass')
	})

	it('stops on a wrong master password before any vault or item is read', async () => {
		const proxy = syntheticProxy()
		const client = createPassworkClient({ transport: proxy.transport })
		await expect(client.unlock('not-the-master-password')).rejects.toMatchObject(
			{ code: 'wrong-master-password' },
		)
		expect(proxy.requests.map((request) => request.path)).toEqual([
			'/api/v1/users/master-key/options',
			'/api/v1/users/keys',
		])
		expect(client.masterKeyHash).toBeNull()
	})

	it('reads items in batches of 50 and reports the ones Passwork did not return', async () => {
		expect(BATCH_SIZE).toBe(50)
		const proxy = syntheticProxy()
		const client = createPassworkClient({ transport: proxy.transport })
		const known = Object.keys(expected.items)
		const ids = Array.from({ length: 120 }, (_, i) => known[i % known.length])
		ids[7] = 'missing-item'

		const results = await client.getItems(ids)
		const batches = proxy.requests.filter(
			(request) => request.path === '/api/v1/batch',
		)
		expect(batches.map((request) => request.body.requests.length)).toEqual([
			50, 50, 20,
		])
		expect(batches.every((request) => request.method === 'POST')).toBe(true)
		expect(batches[0].body.requests[0]).toEqual({
			method: 'GET',
			relativeUrl: `/api/v1/items/${ids[0]}`,
		})
		expect(results).toHaveLength(120)
		expect(results[0]).toMatchObject({ id: ids[0], item: { id: ids[0] } })
		expect(results[7]).toEqual({ id: 'missing-item', status: 404 })
	})

	it('lists folders, searches items and fetches an attachment on the read paths', async () => {
		const proxy = syntheticProxy()
		const client = createPassworkClient({ transport: proxy.transport })
		expect(
			await client.listFolders({ vaultId: '6a0000000000000000000001' }),
		).toHaveLength(3)
		expect(
			await client.searchItems({ vaultIds: ['6a0000000000000000000001'] }),
		).toHaveLength(5)
		const attachment = await client.getAttachment(
			'6c0000000000000000000002',
			'6d0000000000000000000002',
		)
		expect(attachment.name).toBe('recovery-codes.txt')
		expect(
			proxy.requests.map((request) => [request.method, request.path]),
		).toEqual([
			['GET', '/api/v1/folders'],
			['GET', '/api/v1/items/search'],
			[
				'GET',
				'/api/v1/items/6c0000000000000000000002/attachment/6d0000000000000000000002',
			],
		])
		expect(proxy.requests[1].query).toEqual({
			vaultIds: ['6a0000000000000000000001'],
		})
	})

	it('encodes ids so they cannot change the path', async () => {
		const proxy = syntheticProxy()
		const client = createPassworkClient({ transport: proxy.transport })
		await expect(client.getItem('../users/keys')).rejects.toBeInstanceOf(
			PassworkClientError,
		)
		expect(proxy.requests[0].path).toBe('/api/v1/items/..%2Fusers%2Fkeys')
	})

	it('unwraps a base64-formatted Passwork body', async () => {
		const content = btoa(
			JSON.stringify({ masterKeyOptions: 'pbkdf:sha256:1:64:s' }),
		)
		const client = createPassworkClient({
			transport: async () => ({
				status: 200,
				body: { format: 'base64', content },
			}),
		})
		expect(await client.call('GET', '/api/v1/users/master-key/options')).toEqual(
			{ masterKeyOptions: 'pbkdf:sha256:1:64:s' },
		)
	})

	it.each([
		[
			'an integriq refusal',
			async () => ({ code: 'not-linked', reason: 'No source' }),
			'not-linked',
			null,
		],
		[
			'a Passwork error',
			async () => ({
				status: 401,
				body: { errors: [{ code: 'accessTokenExpired' }] },
			}),
			'accessTokenExpired',
			401,
		],
		[
			'a Passwork error without a code',
			async () => ({ status: 500, body: null }),
			'passwork-500',
			500,
		],
		[
			'a proxy 409 after stop',
			async () => {
				throw Object.assign(new Error('x'), {
					response: { status: 409, data: { code: 'stopped' } },
				})
			},
			'stopped',
			409,
		],
		[
			'a proxy 403 for a non-owner',
			async () => {
				throw Object.assign(new Error('x'), {
					response: { status: 403, data: {} },
				})
			},
			'proxy-403',
			403,
		],
		[
			'a network failure',
			async () => {
				throw new Error('offline')
			},
			'network',
			null,
		],
	])(
		'turns %s into a PassworkClientError',
		async (_label, transport, code, status) => {
			const client = createPassworkClient({ transport })
			await expect(client.listVaults()).rejects.toMatchObject({
				name: 'PassworkClientError',
				code,
				status,
			})
		},
	)
})
