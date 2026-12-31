/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The props and update:open handling the export dialogs and the print sheet
 * share: what they default to, what is required, and that closing resets.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

const exportStore = { loading: false }
const sessionStore = { unlocked: true }
vi.mock('../../src/store/modules/export.js', () => ({
	useExportStore: () => exportStore,
}))
vi.mock('../../src/store/modules/session.js', () => ({
	useSessionStore: () => sessionStore,
}))

const exportStoreDialog = (await import('../../src/mixins/exportStoreDialog.js'))
	.default
const exportSourceProps = (await import('../../src/mixins/exportSourceProps.js'))
	.default
const secretPrintProps = (await import('../../src/components/secretPrintProps.js'))
	.default

describe('exportSourceProps', () => {
	it('opens closed, with nothing selected and nothing skipped', () => {
		const { open, secrets, skipped, folders } = exportSourceProps.props
		expect(open.default).toBe(false)
		expect(secrets.default()).toEqual([])
		expect(skipped.default).toBe(0)
		expect(folders.default()).toEqual([])
	})

	it('gives each dialog its own empty lists', () => {
		const { secrets, folders } = exportSourceProps.props
		expect(secrets.default()).not.toBe(secrets.default())
		expect(folders.default()).not.toBe(folders.default())
	})
})

describe('secretPrintProps', () => {
	it('requires a password and leaves name, url and login empty', () => {
		expect(secretPrintProps.password.required).toBe(true)
		expect(secretPrintProps.name.default).toBe('')
		expect(secretPrintProps.url.default).toBe('')
		expect(secretPrintProps.login.default).toBe('')
	})
})

describe('exportStoreDialog', () => {
	let host
	beforeEach(() => {
		exportStore.loading = false
		host = { $emit: vi.fn(), reset: vi.fn() }
		for (const [name, fn] of Object.entries(exportStoreDialog.methods))
			host[name] = fn.bind(host)
		for (const [name, fn] of Object.entries(exportStoreDialog.computed)) {
			Object.defineProperty(host, name, { get: () => fn.call(host) })
		}
	})

	it('hands the stores to the dialog', () => {
		expect(host.exportStore).toBe(exportStore)
		expect(host.sessionStore).toBe(sessionStore)
	})

	it('follows the export store while it loads', () => {
		expect(host.loading).toBe(false)
		exportStore.loading = true
		expect(host.loading).toBe(true)
	})

	it('resets the dialog when it closes, then tells the host', () => {
		host.onUpdateOpen(false)
		expect(host.reset).toHaveBeenCalledTimes(1)
		expect(host.$emit).toHaveBeenCalledWith('update:open', false)
	})

	it('does not reset when it opens', () => {
		host.onUpdateOpen(true)
		expect(host.reset).not.toHaveBeenCalled()
		expect(host.$emit).toHaveBeenCalledWith('update:open', true)
	})
})
