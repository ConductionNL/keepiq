/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The page loop of the suite migration run (`suiteMigrationRun.js`): unwrapping
 * the keys, fetching and migrating work pages until none is left or one stops
 * the run, and posting a window of pipeline results.
 *
 * @spec openspec/changes/restore-suite-migration-loop/specs/encryption-suites/spec.md#requirement-a-migration-always-has-a-way-to-terminate
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
const crypto = vi.hoisted(() => ({
	decryptPrivateKey: vi.fn(),
	importPrivateKey: vi.fn(),
	importPublicKey: vi.fn(),
}))

vi.mock('@nextcloud/axios', () => ({ default: http }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))
vi.mock('../../src/crypto/index.js', () => crypto)

const { migratePages, postWindow, unwrapMigrationKeys } =
	await import('../../src/store/modules/suiteMigrationRun.js')

/**
 * A migration run whose store answers the given work pages in order.
 *
 * @param {Array<object>} pages The work pages the server hands out, as `{ jobs, totalRemaining, versions }`.
 * @param {Array<object>} outcomes What each page's post answers.
 * @return {object} The run.
 */
function runWith(pages, outcomes) {
	let page = 0
	http.get.mockImplementation(async () => ({ data: pages[page++] }))
	let posted = 0
	return {
		migrationId: 'm1',
		migrated: 0,
		failures: [],
		halted: null,
		runner: {
			run: vi.fn(async (jobs) =>
				jobs.map((job) => ({ id: job.id, ok: true })),
			),
		},
		suiteStore: {
			migrationDroppedVersions: 0,
			migrationProgress: null,
			migrationFailures: [],
			buildJobs: (data) => data.jobs,
			postResults: vi.fn(async () => outcomes[posted++]),
			recordUrl: (migrationId, store, id) =>
				store === 'unknown' ? null : `/m/${migrationId}/${store}/${id}`,
		},
	}
}

/**
 * One page outcome of the server.
 *
 * @param {boolean} committed Whether the page was committed.
 * @param {object} [extra] Fields that override the defaults.
 * @return {object} The outcome.
 */
function outcome(committed, extra = {}) {
	return { committed, failures: [], halt: null, ...extra }
}

beforeEach(() => {
	http.get.mockReset()
	http.post.mockReset()
	Object.values(crypto).forEach((mock) => mock.mockReset())
})

describe('unwrapMigrationKeys', () => {
	it('unwraps the old key with the old password and imports the keys the runner needs', async () => {
		crypto.decryptPrivateKey.mockResolvedValue('PEM')
		crypto.importPrivateKey.mockResolvedValue('old-key')
		crypto.importPublicKey.mockResolvedValue('new-public')

		const keys = await unwrapMigrationKeys({
			oldEncryptedPrivateKey: 'wrapped',
			oldPassword: 'pw',
			newPublicKeyPem: 'PUB',
			newPrivateKey: 'new-private',
		})

		expect(crypto.decryptPrivateKey).toHaveBeenCalledWith('wrapped', 'pw')
		expect(crypto.importPrivateKey).toHaveBeenCalledWith('PEM')
		expect(crypto.importPublicKey).toHaveBeenCalledWith('PUB')
		expect(keys).toEqual({
			oldPrivateKey: 'old-key',
			newPublicKey: 'new-public',
			newPrivateKey: 'new-private',
		})
	})

	it('stops when the old password cannot unwrap the key', async () => {
		crypto.decryptPrivateKey.mockRejectedValue(new Error('bad password'))

		await expect(unwrapMigrationKeys({ oldPassword: 'x' })).rejects.toThrow(
			'bad password',
		)
		expect(crypto.importPrivateKey).not.toHaveBeenCalled()
	})
})

describe('migratePages', () => {
	it('migrates page after page, from the front, until the server has no work left', async () => {
		const run = runWith(
			[
				{ jobs: [{ id: 'a' }, { id: 'b' }], totalRemaining: 3 },
				{ jobs: [{ id: 'c' }], totalRemaining: 1 },
				{ jobs: [], totalRemaining: 0 },
			],
			[outcome(2), outcome(1)],
		)

		await migratePages(run)

		expect(http.get).toHaveBeenCalledTimes(3)
		expect(http.get.mock.calls[0][0]).toBe(
			'/apps/keepiq/api/v1/migrations/m1/work',
		)
		expect(run.runner.run).toHaveBeenCalledTimes(2)
		expect(run.migrated).toBe(3)
		expect(run.halted).toBeNull()
		expect(run.suiteStore.migrationProgress).toEqual({
			done: 3,
			total: 3,
			phase: 'migrating',
		})
	})

	it('leaves the versions outside the retention window out of the progress total', async () => {
		const run = runWith(
			[
				{
					jobs: [{ id: 'a' }],
					totalRemaining: 6,
					versions: { dropCandidates: 4 },
				},
			],
			[outcome(0, { failures: [{ id: 'a' }] })],
		)

		await migratePages(run)

		expect(run.suiteStore.migrationDroppedVersions).toBe(4)
		expect(run.suiteStore.migrationProgress.total).toBe(2)
	})

	it('stops on a halt, keeps its reason and asks for no further page', async () => {
		const run = runWith(
			[
				{ jobs: [{ id: 'a' }], totalRemaining: 1 },
				{ jobs: [{ id: 'b' }], totalRemaining: 1 },
			],
			[outcome(1, { halt: 'Re-encryption could not be verified' })],
		)

		await migratePages(run)

		expect(run.halted).toBe('Re-encryption could not be verified')
		expect(http.get).toHaveBeenCalledTimes(1)
		expect(run.migrated).toBe(1)
	})

	it('halts as unreachable when a page commits nothing and fails nothing', async () => {
		const run = runWith(
			[{ jobs: [{ id: 'a' }], totalRemaining: 1 }],
			[outcome(0)],
		)

		await migratePages(run)

		expect(run.halted).toBe(
			'Migration could not reach the server; no records were changed.',
		)
	})

	it('does not spin on a page whose records all failed for good: it records them and stops without a halt', async () => {
		const failure = {
			store: 'secret',
			id: 'a',
			error: 'gone',
			unrecoverable: true,
		}
		const run = runWith(
			[{ jobs: [{ id: 'a' }], totalRemaining: 1 }],
			[outcome(0, { failures: [failure] })],
		)

		await migratePages(run)

		expect(http.get).toHaveBeenCalledTimes(1)
		expect(run.halted).toBeNull()
		expect(run.failures).toEqual([failure])
		expect(run.suiteStore.migrationFailures).toEqual([failure])
	})
})

describe('postWindow', () => {
	/** A page post run to tally into. */
	const post = () => ({
		migrationId: 'm1',
		committed: 0,
		halt: null,
		retryable: [],
		failures: [],
		namesById: new Map([['a', 'Bank login']]),
		suiteStore: {
			recordUrl: (migrationId, store, id) =>
				store === 'unknown' ? null : `/m/${migrationId}/${store}/${id}`,
		},
	})

	it('posts a verified payload and counts the record as committed', async () => {
		http.post.mockResolvedValue({})
		const run = post()

		await postWindow(run, [
			{ store: 'secret', id: 'a', ok: true, payload: { blob: 1 } },
		])

		expect(http.post).toHaveBeenCalledWith('/m/m1/secret/a', { blob: 1 })
		expect(run.committed).toBe(1)
	})

	it('reports an old-key decrypt failure and records it as unrecoverable, with the secret name', async () => {
		http.post.mockResolvedValue({})
		const run = post()

		await postWindow(run, [
			{
				store: 'secret',
				id: 'a',
				ok: false,
				permanent: true,
				error: 'cannot decrypt',
			},
		])

		expect(http.post).toHaveBeenCalledWith('/m/m1/secret/a', {
			error: 'cannot decrypt',
		})
		expect(run.failures).toEqual([
			{
				store: 'secret',
				id: 'a',
				name: 'Bank login',
				error: 'cannot decrypt',
				unrecoverable: true,
			},
		])
	})

	it('never posts a transient failure, an unknown store or a halt, and tallies each its own way', async () => {
		const run = post()

		await postWindow(run, [
			{ store: 'secret', id: 'b', ok: false, error: 'offline' },
			{ store: 'unknown', id: 'c', ok: true, payload: {} },
			{ store: 'secret', id: 'd', halt: true, error: 'round trip failed' },
			{ store: 'secret', id: 'e', halt: true, error: 'later halt' },
		])

		expect(http.post).not.toHaveBeenCalled()
		expect(run.retryable).toEqual([
			{ store: 'secret', id: 'b', name: null, error: 'offline' },
			{
				store: 'unknown',
				id: 'c',
				name: null,
				error: 'Unknown migration store: unknown',
			},
		])
		expect(run.halt).toBe('round trip failed')
	})

	it('stops with the server reason when a commit would leave totp or passkeys behind, and retries any other failed commit', async () => {
		http.post
			.mockRejectedValueOnce({
				response: {
					data: {
						error: 'fields_not_reencrypted',
						message: 'Passkeys were not re-encrypted',
					},
				},
			})
			.mockRejectedValueOnce(new Error('network down'))
		const run = post()

		await postWindow(run, [
			{ store: 'secret', id: 'a', ok: true, payload: {} },
			{ store: 'secret', id: 'b', ok: true, payload: {} },
		])

		expect(run.halt).toBe('Passkeys were not re-encrypted')
		expect(run.retryable).toEqual([
			{ store: 'secret', id: 'b', name: null, error: 'network down' },
		])
		expect(run.committed).toBe(0)
	})
})
