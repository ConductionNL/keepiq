/**
 * The offline edit queue at rest and its coalescing (keepiq#785).
 *
 * @spec openspec/specs/offline-edit-queue/spec.md#requirement-offline-changes-go-into-a-sealed-local-queue
 */
import { describe, expect, it } from 'vitest'
import {
	importPrivateKey,
	importPublicKey,
	rsaEncrypt,
} from '../../src/crypto/rsa.js'
import {
	keptMineBody,
	recountMergedPending,
	sendableBody,
	withMergedPendingIds,
} from '../../src/offline/mergedPending.js'
import {
	applyQueue,
	classifyReplayError,
	coalesce,
	openEntry,
	PLAIN_FIELDS,
	replayOrder,
	sealEntry,
} from '../../src/offline/queue.js'
import {
	RSA4096_PRIVATE_KEY_PKCS8_PEM,
	RSA4096_PUBLIC_KEY_SPKI_PEM,
} from './fixtures/rsa-fixtures.js'

const CERT = RSA4096_PUBLIC_KEY_SPKI_PEM

async function body() {
	const pub = await importPublicKey(CERT)
	return {
		name: 'Pump station router',
		url: 'https://router.pump.example',
		key: await rsaEncrypt('new-router-password', pub),
	}
}

describe('a sealed entry', () => {
	it('stores no plain value, name or URL, and opens with the private key', async () => {
		const b = await body()
		const stored = await sealEntry(
			{
				op: 'update',
				secretId: 's1',
				baseUpdatedAt: '2026-10-01T10:00:00+00:00',
				suiteId: 'suite-1',
				body: b,
			},
			CERT,
		)

		expect(Object.keys(stored).sort()).toEqual([...PLAIN_FIELDS].sort())
		const atRest = JSON.stringify(stored)
		expect(atRest).not.toContain('Pump station router')
		expect(atRest).not.toContain('router.pump.example')
		expect(atRest).not.toContain('new-router-password')
		expect(atRest).not.toContain(b.key)

		const opened = await openEntry(
			stored,
			await importPrivateKey(RSA4096_PRIVATE_KEY_PKCS8_PEM),
		)
		expect(opened.body).toEqual(b)
		expect(opened.secretId).toBe('s1')
		expect(opened.baseUpdatedAt).toBe('2026-10-01T10:00:00+00:00')
	})
})

describe('coalescing', () => {
	const upd = (body, base, at) => ({
		entryId: 'e-' + at,
		op: 'update',
		secretId: 's1',
		baseUpdatedAt: base,
		queuedAt: at,
		body,
	})

	it('keeps the earliest base and merges the values of an update chain', () => {
		const first = upd({ name: 'A' }, 'base-1', '1')
		const second = upd({ key: 'k2' }, 'base-2', '2')
		const third = upd({ name: 'C' }, 'base-3', '3')
		const result = coalesce(coalesce(first, second), third)
		expect(result.entryId).toBe('e-1')
		expect(result.baseUpdatedAt).toBe('base-1')
		expect(result.body).toEqual({ name: 'C', key: 'k2' })
	})

	it('keeps the first source version recorded in an update chain', () => {
		const withSource = (entry, source) => ({
			...entry,
			sourceBaseUpdatedAt: source,
		})
		const second = withSource(upd({ key: 'k2' }, 'base-2', '2'), 'source-2')
		const third = withSource(upd({ key: 'k3' }, 'base-3', '3'), 'source-3')

		const recorded = withSource(upd({ key: 'k1' }, 'base-1', '1'), 'source-1')
		expect(coalesce(coalesce(recorded, second), third).sourceBaseUpdatedAt).toBe(
			'source-1',
		)
		// The first change recorded none: a later one's is kept, rather
		// than leaving the replay to the source of its own moment.
		const unrecorded = withSource(upd({ name: 'A' }, 'base-1', '1'), null)
		expect(
			coalesce(coalesce(unrecorded, second), third).sourceBaseUpdatedAt,
		).toBe('source-2')
		expect(
			coalesce(unrecorded, withSource(upd({ key: 'k2' }, 'base-2', '2'), null))
				.sourceBaseUpdatedAt,
		).toBeNull()
	})

	it('keeps a create followed by updates as one create', () => {
		const create = {
			entryId: 'c',
			op: 'create',
			secretId: 'local-1',
			body: { name: 'New', key: 'k1' },
		}
		const result = coalesce(create, {
			op: 'update',
			secretId: 'local-1',
			body: { key: 'k2' },
		})
		expect(result.op).toBe('create')
		expect(result.body).toEqual({ name: 'New', key: 'k2' })
	})

	it('drops a create followed by a delete', () => {
		const create = {
			entryId: 'c',
			op: 'create',
			secretId: 'local-1',
			body: { name: 'New' },
		}
		expect(
			coalesce(create, { op: 'delete', secretId: 'local-1', body: {} }),
		).toBeNull()
	})

	it('turns an update followed by a delete into a delete on the first base', () => {
		const result = coalesce(upd({ name: 'A' }, 'base-1', '1'), {
			op: 'delete',
			secretId: 's1',
			baseUpdatedAt: 'base-2',
			body: {},
		})
		expect(result.op).toBe('delete')
		expect(result.baseUpdatedAt).toBe('base-1')
		expect(result.entryId).toBe('e-1')
	})
})

describe('the offline view and replay helpers', () => {
	it('overlays the queue on the cached secrets, marked not synced', () => {
		const cached = [
			{ id: 's1', name: 'Old' },
			{ id: 's2', name: 'Gone' },
		]
		const list = applyQueue(cached, [
			{ op: 'update', secretId: 's1', body: { name: 'New' } },
			{ op: 'delete', secretId: 's2', body: {} },
			{ op: 'create', secretId: 'local-1', body: { name: 'Fresh' } },
		])
		expect(list).toEqual([
			{ id: 's1', name: 'New', pendingSync: true },
			{ id: 'local-1', name: 'Fresh', pendingSync: true, localOnly: true },
		])
	})

	it('replays oldest first and classifies the answers', () => {
		expect(
			replayOrder([{ queuedAt: '2' }, { queuedAt: '1' }]).map(
				(e) => e.queuedAt,
			),
		).toEqual(['1', '2'])
		expect(classifyReplayError({ response: { status: 409 } })).toBe('conflict')
		expect(classifyReplayError({ response: { status: 403 } })).toBe('failed')
		expect(classifyReplayError({ response: { status: 404 } })).toBe('failed')
		expect(classifyReplayError({ response: { status: 423 } })).toBe('retry')
		expect(classifyReplayError(new Error('Network Error'))).toBe('retry')
	})

	it('fails a write the share quarantine scan holds back, so it does not block the rest', () => {
		expect(
			classifyReplayError({
				response: { status: 409, data: { error: 'share_scan_pending' } },
			}),
		).toBe('failed')
	})
})

describe('request fills an offline edit merged (keepiq#1268)', () => {
	it('names the blobs the count merged, newest first, by digest, not the blobs', async () => {
		const all = await withMergedPendingIds(
			{ additionalFields: 'c', mergedPending: 2 },
			['fill-1', 'fill-2'],
		)
		// A count lowered for a write-back in flight leaves out the oldest.
		const rest = await withMergedPendingIds(
			{ additionalFields: 'c', mergedPending: 1 },
			['fill-1', 'fill-2'],
		)

		expect(all.mergedPendingIds).toHaveLength(2)
		expect(all.mergedPendingIds[0]).toMatch(/^[0-9a-f]{64}$/)
		expect(rest.mergedPendingIds).toEqual([all.mergedPendingIds[1]])
		expect(JSON.stringify(all)).not.toContain('fill-')
		expect(sendableBody(all)).toEqual({
			additionalFields: 'c',
			mergedPending: 2,
		})
	})

	it('recounts only the leading blobs it merged', async () => {
		const body = await withMergedPendingIds(
			{ additionalFields: 'c', mergedPending: 2 },
			['fill-1', 'fill-2'],
		)

		expect(
			(await recountMergedPending(body, ['fill-1', 'fill-2', 'fill-3']))
				.mergedPending,
		).toBe(2)
		expect(
			(await recountMergedPending(body, ['fill-2', 'fill-3'])).mergedPending,
		).toBe(1)
		expect(
			'mergedPending'
				in (await recountMergedPending(body, ['fill-3', 'fill-1'])),
		).toBe(false)
	})

	describe('coalescing', () => {
		const upd = (body, at) => ({
			entryId: 'e-' + at,
			op: 'update',
			secretId: 's1',
			baseUpdatedAt: 'base-' + at,
			queuedAt: at,
			body,
		})

		it('takes the count and names of the change whose fields are sent', async () => {
			// The dialog's copy was read at [c]; a write-back of a later read
			// at [c, a] was queued before the dialog's save.
			const writeBack = await withMergedPendingIds(
				{ additionalFields: 'with-c-and-a', mergedPending: 2 },
				['c', 'a'],
			)
			const edit = await withMergedPendingIds(
				{ additionalFields: 'with-c', mergedPending: 1 },
				['c'],
			)

			const { body } = coalesce(upd(writeBack, '1'), upd(edit, '2'))

			expect(body.mergedPending).toBe(1)
			expect(body.mergedPendingIds).toEqual(edit.mergedPendingIds)
			// The sent fields do not hold a, so a stale 409 must keep it.
			expect(
				(await recountMergedPending(body, ['c', 'a', 'd'])).mergedPending,
			).toBe(1)
		})

		it('drops the earlier count with the fields a later change replaces', async () => {
			const writeBack = await withMergedPendingIds(
				{ additionalFields: 'with-c', mergedPending: 1 },
				['c'],
			)

			const { body } = coalesce(
				upd(writeBack, '1'),
				upd({ additionalFields: 'without-c' }, '2'),
			)

			expect(body).toEqual({ additionalFields: 'without-c' })
		})

		it('keeps the earlier fields, count and names for a change without fields', async () => {
			const writeBack = await withMergedPendingIds(
				{ additionalFields: 'with-c', mergedPending: 1 },
				['c'],
			)

			const { body } = coalesce(upd(writeBack, '1'), upd({ name: 'N' }, '2'))

			expect(body).toEqual({ ...writeBack, name: 'N' })
		})
	})

	it('names nothing without the pending list, and keeps the count', async () => {
		const body = { additionalFields: 'c', mergedPending: 2 }

		expect(await withMergedPendingIds(body, undefined)).toEqual(body)
	})

	it('drops the count when the 409 shows no fill, or no list', async () => {
		const body = await withMergedPendingIds(
			{ additionalFields: 'c', mergedPending: 2 },
			['fill-1', 'fill-2'],
		)

		for (const pending of [[], undefined]) {
			const recounted = await recountMergedPending(body, pending)
			expect('mergedPending' in recounted).toBe(false)
			expect(recounted.mergedPendingIds).toEqual(body.mergedPendingIds)
		}
	})

	it('"keep mine" keeps a named count and drops one that names nothing', async () => {
		const named = await withMergedPendingIds(
			{ additionalFields: 'c', mergedPending: 2 },
			['fill-1', 'fill-2'],
		)
		const unnamed = { additionalFields: 'c', mergedPending: 2 }

		expect(keptMineBody(named)).toBe(named)
		expect(keptMineBody(unnamed)).toEqual({ additionalFields: 'c' })
		expect(keptMineBody({ name: 'N' })).toEqual({ name: 'N' })
	})

	it('drops nothing for an entry queued before the blobs were named', async () => {
		const recounted = await recountMergedPending(
			{ additionalFields: 'c', mergedPending: 2 },
			['fill-1', 'fill-2'],
		)

		expect('mergedPending' in recounted).toBe(false)
	})
})
