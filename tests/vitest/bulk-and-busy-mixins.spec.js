/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The shared dialog helpers: a step that skips a secret already gone, the
 * busy-state wrapper and the bulk dialog's run, retry and outcome counts.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

const bulk = {
	selectedIds: ['a', 'b'],
	progress: { running: false },
	report: [],
	run: vi.fn(async () => {}),
	retryFailed: vi.fn(async () => {}),
}
vi.mock('../../src/store/modules/bulk.js', () => ({ useBulkStore: () => bulk }))

const { skippingGone } = await import('../../src/mixins/bulkRunDialog.js')
const bulkRunDialog = (await import('../../src/mixins/bulkRunDialog.js')).default
const { busyRequest } = await import('../../src/mixins/busyRequest.js')

/** A component-like object that binds a mixin's methods and computed to itself. */
function host(mixin, extra = {}) {
	const self = { $emit: vi.fn(), ...extra }
	for (const [name, fn] of Object.entries(mixin.methods || {}))
		self[name] = fn.bind(self)
	for (const [name, fn] of Object.entries(mixin.computed || {})) {
		Object.defineProperty(self, name, { get: () => fn.call(self) })
	}
	Object.assign(self, mixin.data ? mixin.data() : {})
	return self
}

describe('skippingGone', () => {
	it('reports ok when the step succeeds', async () => {
		expect(await skippingGone(async () => {})).toEqual({ status: 'ok' })
	})

	it('skips a secret that is already gone (404)', async () => {
		const gone = Object.assign(new Error('gone'), { response: { status: 404 } })
		expect(
			await skippingGone(async () => {
				throw gone
			}),
		).toEqual({ status: 'skipped', reason: 'already deleted' })
	})

	it('passes any other failure on', async () => {
		const denied = Object.assign(new Error('no'), { response: { status: 403 } })
		await expect(
			skippingGone(async () => {
				throw denied
			}),
		).rejects.toBe(denied)
		const plain = new Error('boom')
		await expect(
			skippingGone(async () => {
				throw plain
			}),
		).rejects.toBe(plain)
	})
})

describe('busyRequest', () => {
	it('is busy during the request and clears the last error', async () => {
		const h = host(busyRequest, { busy: false, error: 'old' })
		let seen
		await h.runBusy(async () => {
			seen = { busy: h.busy, error: h.error }
		})
		expect(seen).toEqual({ busy: true, error: null })
		expect(h.busy).toBe(false)
	})

	it('shows the server message on a failure', async () => {
		const h = host(busyRequest, { busy: false, error: null })
		await h.runBusy(async () => {
			throw Object.assign(new Error('x'), {
				response: { data: { message: 'Vault locked' } },
			})
		})
		expect(h.error).toBe('Vault locked')
		expect(h.busy).toBe(false)
	})

	it('falls back to the error message when the server sent none', async () => {
		const h = host(busyRequest, { busy: false, error: null })
		await h.runBusy(async () => {
			throw new Error('Network down')
		})
		expect(h.error).toBe('Network down')
		expect(h.busy).toBe(false)
	})
})

describe('bulkRunDialog', () => {
	beforeEach(() => {
		bulk.progress = { running: false }
		bulk.report = []
		bulk.run.mockClear()
		bulk.retryFailed.mockClear()
	})

	it('starts closed and has not run', () => {
		const h = host(bulkRunDialog)
		expect(bulkRunDialog.props.open.default).toBe(false)
		expect(h.ran).toBe(false)
		expect(h.finished).toBe(false)
	})

	it('runs the step over the selection, marks the run as started here and tells the host', async () => {
		const h = host(bulkRunDialog)
		const step = vi.fn()
		await h.runOverSelection(step, 'Deleting')
		expect(bulk.run).toHaveBeenCalledWith(['a', 'b'], step, 'Deleting')
		expect(h.ran).toBe(true)
		expect(h.$emit).toHaveBeenCalledWith('done')
	})

	it('is finished only once a run from here is no longer in flight', async () => {
		const h = host(bulkRunDialog)
		bulk.progress = { running: false }
		expect(h.finished).toBe(false)
		h.ran = true
		bulk.progress = { running: true }
		expect(h.finished).toBe(false)
		bulk.progress = { running: false }
		expect(h.finished).toBe(true)
	})

	it('counts the outcome off the report, not the selection', () => {
		const h = host(bulkRunDialog)
		bulk.report = [
			{ status: 'ok' },
			{ status: 'failed' },
			{ status: 'ok' },
			{ status: 'skipped' },
		]
		expect(h.reportCounts).toEqual({ ok: 2, total: 4 })
	})

	it('retries only the failed subset and tells the host', async () => {
		const h = host(bulkRunDialog)
		const step = vi.fn()
		await h.retryFailedWith(step, 'Retrying')
		expect(bulk.retryFailed).toHaveBeenCalledWith(step, 'Retrying')
		expect(h.$emit).toHaveBeenCalledWith('done')
	})
})
