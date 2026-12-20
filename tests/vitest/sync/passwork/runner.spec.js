/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * A Passwork vault synced over the synthetic fixtures (passwork-sync task 4.1):
 * the first run creates everything, a second run changes nothing, an edited
 * item updates, a removed item goes to the trash, an item with a broken
 * attachment is held back, and an interrupted run resumes.
 *
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-007
 * @spec openspec/changes/passwork-sync/specs/passwork-sync/spec.md#REQ-PWS-008
 */

import { describe, expect, it } from 'vitest'
import { createPassworkClient } from '../../../../src/sync/passwork/client.js'
import {
	runVaultSync,
	TRASHED_FINGERPRINT,
} from '../../../../src/sync/passwork/runner.js'
import { synthetic, syntheticProxy } from './fixtures.js'

const expected = synthetic('expected.json')

const INFRA = '6a0000000000000000000001'
const SMTP = '6c0000000000000000000001'
const GITHUB = '6c0000000000000000000002'
const BROKEN = '6c0000000000000000000003'
const CANARY = '6c0000000000000000000004'
const LEGACY = '6c0000000000000000000005'

const VAULT_MAP = { id: 'vm-1', passworkVaultId: INFRA, teamFolderId: 'team-1' }

/**
 * An in-memory Keepiq: secrets, trash, attachments, folders and the item map.
 *
 * @return {object} The writer plus what it holds.
 */
function memoryKeepiq() {
	const keepiq = {
		secrets: new Map(),
		trash: new Set(),
		uploads: [],
		folders: [],
		itemMaps: new Map(),
		calls: [],
		failSaveAfter: Infinity,
	}
	let next = 0
	keepiq.writer = {
		async createSecret(data) {
			const id = `s-${++next}`
			keepiq.calls.push(['create', id])
			keepiq.secrets.set(id, { ...data, versions: [] })
			return { id }
		},
		async updateSecret(id, data) {
			keepiq.calls.push(['update', id])
			const prior = keepiq.secrets.get(id)
			keepiq.secrets.set(id, {
				...prior,
				...data,
				versions: [...prior.versions, prior.key],
			})
		},
		async trashSecret(id) {
			keepiq.calls.push(['trash', id])
			keepiq.trash.add(id)
		},
		async uploadAttachment(secretId, file) {
			keepiq.uploads.push({
				secretId,
				name: file.name,
				size: file.bytes.length,
			})
			return `a-${keepiq.uploads.length}`
		},
		async saveItemMap(passworkItemId, row) {
			if (
				keepiq.itemMaps.size >= keepiq.failSaveAfter
				&& !keepiq.itemMaps.has(passworkItemId)
			) {
				throw Object.assign(new Error('tab closed'), { code: 'tab-closed' })
			}
			keepiq.itemMaps.set(passworkItemId, { passworkItemId, ...row })
		},
		async resolveFolder(teamFolderId, path) {
			keepiq.folders.push(path)
			return path === '' ? teamFolderId : `${teamFolderId}/${path}`
		},
	}
	keepiq.rows = () => Array.from(keepiq.itemMaps.values())
	return keepiq
}

/**
 * The synthetic proxy, with its item listing and item bodies passed through `edit`.
 *
 * @param {(item: object) => object|null} [edit] Changes an item, or drops it with null.
 * @return {object} The proxy.
 */
function editedProxy(edit = (item) => item) {
	const proxy = syntheticProxy()
	const inner = proxy.transport
	const transport = async (payload) => {
		const answer = await inner(payload)
		if (payload.path === '/api/v1/items/search') {
			return {
				...answer,
				body: {
					items: answer.body.items
						.map((item) => edit({ ...item }))
						.filter(Boolean),
				},
			}
		}
		if (payload.path === '/api/v1/batch') {
			const responses = answer.body.responses.map((response) =>
				response.statusCode === 200
					? { ...response, body: edit({ ...response.body }) }
					: response,
			)
			return { ...answer, body: { responses } }
		}
		return answer
	}
	return { transport, requests: proxy.requests }
}

/**
 * Run one sync of the Infra vault.
 *
 * @param {object} keepiq The in-memory Keepiq.
 * @param {object} [proxy] The proxy.
 * @return {Promise<{report: object, proxy: object}>} The report and the proxy used.
 */
async function sync(keepiq, proxy = editedProxy()) {
	const client = createPassworkClient({ transport: proxy.transport })
	const { privateKey } = await client.unlock(expected.masterPassword)
	const report = await runVaultSync({
		client,
		privateKey,
		vaultMap: VAULT_MAP,
		itemMaps: keepiq.rows(),
		writer: keepiq.writer,
	})
	return { report, proxy }
}

/**
 * The item ids a run fetched through the batch endpoint.
 *
 * @param {object} proxy The proxy.
 * @return {Array<string>} The ids.
 */
function batched(proxy) {
	return proxy.requests
		.filter((request) => request.path === '/api/v1/batch')
		.flatMap((request) =>
			request.body.requests.map((entry) =>
				decodeURIComponent(entry.relativeUrl.split('/').pop()),
			),
		)
}

describe('Passwork vault sync', () => {
	it('creates every item of the vault on the first run and holds back the one whose attachment does not open', async () => {
		const keepiq = memoryKeepiq()
		const { report } = await sync(keepiq)

		expect(report).toMatchObject({
			created: 3,
			updated: 0,
			unchanged: 0,
			trashed: 0,
			attachments: 2,
		})
		expect(report.failed).toEqual([
			{ passworkItemId: BROKEN, reason: 'item: attachment-hash' },
		])
		expect(keepiq.itemMaps.has(BROKEN)).toBe(false)
		expect(keepiq.itemMaps.has(LEGACY)).toBe(false)
		expect([...keepiq.itemMaps.keys()].sort()).toEqual(
			[SMTP, GITHUB, CANARY].sort(),
		)

		const smtp = keepiq.secrets.get(keepiq.itemMaps.get(SMTP).secretId)
		expect(smtp).toMatchObject({
			name: 'SMTP relay',
			key: 'T3st!pass',
			folderId: 'team-1/Mail/Relays',
		})
		expect(keepiq.itemMaps.get(SMTP)).toMatchObject({
			vaultMapId: 'vm-1',
			attachments: [
				{ passwork: '6d0000000000000000000001', keepiq: expect.any(String) },
			],
		})
		expect(
			keepiq.secrets.get(keepiq.itemMaps.get(GITHUB).secretId).totp,
		).not.toBe('')
		expect(keepiq.uploads.map((upload) => upload.name).sort()).toEqual([
			'recovery-codes.txt',
			'relay-cert.der',
		])
	})

	it('changes nothing and fetches only the held-back item on a second run', async () => {
		const keepiq = memoryKeepiq()
		await sync(keepiq)
		const writes = keepiq.calls.length
		const uploads = keepiq.uploads.length

		const { report, proxy } = await sync(keepiq)
		expect(report).toMatchObject({
			created: 0,
			updated: 0,
			unchanged: 3,
			trashed: 0,
			attachments: 0,
		})
		expect(batched(proxy)).toEqual([BROKEN])
		expect(keepiq.calls.length).toBe(writes)
		expect(keepiq.uploads.length).toBe(uploads)
	})

	it('updates an item edited in Passwork, keeps the overwritten value as a version and does not upload its attachment twice', async () => {
		const keepiq = memoryKeepiq()
		await sync(keepiq)
		const secretId = keepiq.itemMaps.get(SMTP).secretId
		keepiq.secrets.get(secretId).key = 'edited-in-keepiq'

		const edit = (item) =>
			item.id === SMTP ? { ...item, name: 'SMTP relay (moved)' } : item
		const { report, proxy } = await sync(keepiq, editedProxy(edit))

		expect(report).toMatchObject({
			created: 0,
			updated: 1,
			unchanged: 2,
			attachments: 0,
		})
		expect(batched(proxy).sort()).toEqual([SMTP, BROKEN].sort())
		const secret = keepiq.secrets.get(secretId)
		expect(secret).toMatchObject({
			name: 'SMTP relay (moved)',
			key: 'T3st!pass',
		})
		expect(secret.versions).toContain('edited-in-keepiq')
		expect(
			keepiq.uploads.filter((upload) => upload.secretId === secretId),
		).toHaveLength(1)
	})

	it('trashes an item removed from Passwork once, without purging it', async () => {
		const keepiq = memoryKeepiq()
		await sync(keepiq)
		const secretId = keepiq.itemMaps.get(CANARY).secretId

		const drop = (item) => (item.id === CANARY ? null : item)
		const { report } = await sync(keepiq, editedProxy(drop))
		expect(report).toMatchObject({ trashed: 1, unchanged: 2 })
		expect(keepiq.trash.has(secretId)).toBe(true)
		expect(keepiq.secrets.has(secretId)).toBe(true)
		expect(keepiq.itemMaps.get(CANARY).fingerprint).toBe(TRASHED_FINGERPRINT)

		const again = await sync(keepiq, editedProxy(drop))
		expect(again.report.trashed).toBe(0)
		expect(keepiq.calls.filter(([op]) => op === 'trash')).toHaveLength(1)
	})

	it('resumes an interrupted run: the items already written count as unchanged', async () => {
		const keepiq = memoryKeepiq()
		keepiq.failSaveAfter = 1
		const first = await sync(keepiq)
		expect(first.report.created).toBe(1)
		expect(keepiq.itemMaps.size).toBe(1)

		keepiq.failSaveAfter = Infinity
		const { report } = await sync(keepiq)
		expect(report.unchanged).toBe(1)
		expect(keepiq.itemMaps.size).toBe(3)
	})
})
