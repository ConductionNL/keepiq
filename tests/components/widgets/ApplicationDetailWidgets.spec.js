/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The four cards of the application detail page map the page's record onto
 * the existing panels: the certificate card loads its own endpoint, the
 * secrets card only lets an active application hold secrets, and the
 * outstanding-requests card shows only for a holder of the Applications area.
 *
 * @spec openspec/changes/declarative-pages-g2-application-detail/tasks.md
 */

import { afterEach, describe, expect, it, vi } from 'vitest'

const applicationStore = { fetchCertificate: vi.fn() }
const settingsStore = { holdsArea: vi.fn() }

vi.mock('../../../src/store/modules/application.js', () => ({
	useApplicationStore: () => applicationStore,
}))
vi.mock('../../../src/store/modules/settings.js', () => ({
	useSettingsStore: () => settingsStore,
}))

const { default: CertificateWidget } =
	await import('../../../src/widgets/application/ApplicationCertificateWidget.vue')
const { default: SecretsWidget } =
	await import('../../../src/widgets/application/ApplicationSecretsWidget.vue')
const { default: LeasesWidget } =
	await import('../../../src/widgets/application/ApplicationLeasesWidget.vue')
const { default: RequestsWidget } =
	await import('../../../src/widgets/application/ApplicationRequestsWidget.vue')
const { default: applicationIdFromRecord } =
	await import('../../../src/widgets/application/applicationIdFromRecord.js')
const { default: registry } = await import('../../../src/registry.js')

/**
 * A fake certificate-widget instance with load bound to it.
 *
 * @param {object} overrides Fields to set.
 * @return {object} The instance.
 */
function certificateVm(overrides = {}) {
	const vm = { ...CertificateWidget.data(), objectId: 'app-1', ...overrides }
	vm.load = CertificateWidget.methods.load.bind(vm)
	return vm
}

afterEach(() => {
	vi.clearAllMocks()
})

describe('ApplicationCertificateWidget', () => {
	it('loads the certificate of the application on the page', async () => {
		applicationStore.fetchCertificate.mockResolvedValue('-----BEGIN CERTIFICATE-----')
		const vm = certificateVm()

		await vm.load()

		expect(applicationStore.fetchCertificate).toHaveBeenCalledWith('app-1')
		expect(vm.certificate).toBe('-----BEGIN CERTIFICATE-----')
		expect(vm.loading).toBe(false)
	})

	it('shows no certificate when the application has no active suite', async () => {
		applicationStore.fetchCertificate.mockRejectedValue(new Error('404'))
		const vm = certificateVm({ certificate: 'stale' })

		await vm.load()

		expect(vm.certificate).toBe('')
		expect(vm.loading).toBe(false)
	})

	it('asks nothing while the page has no id yet', async () => {
		const vm = certificateVm({ objectId: '' })

		await vm.load()

		expect(applicationStore.fetchCertificate).not.toHaveBeenCalled()
	})
})

describe('ApplicationSecretsWidget', () => {
	it('lets only an active application hold secrets', () => {
		const active = SecretsWidget.computed.applicationActive.call({ object: { status: 'active' } })
		const pending = SecretsWidget.computed.applicationActive.call({ object: { status: 'pending' } })
		const loading = SecretsWidget.computed.applicationActive.call({ object: null })

		expect([active, pending, loading]).toEqual([true, false, false])
	})

	it('passes the id and the name on as the panel and dialog expect them', () => {
		expect(applicationIdFromRecord.computed.applicationId.call({ objectId: 42 })).toBe('42')
		expect(SecretsWidget.computed.applicationName.call({ object: { name: 'Billing' } })).toBe('Billing')
		expect(SecretsWidget.computed.applicationName.call({ object: null })).toBe('')
	})

	it('closes the dialog and reloads the panel after a secret is written', () => {
		const refresh = vi.fn()
		const vm = { writeDialogOpen: true, $refs: { panel: { refresh } } }

		SecretsWidget.methods.onWritten.call(vm)

		expect(vm.writeDialogOpen).toBe(false)
		expect(refresh).toHaveBeenCalledOnce()
	})
})

describe('ApplicationLeasesWidget', () => {
	it('takes the shared record id', () => {
		expect(LeasesWidget.mixins).toContain(applicationIdFromRecord)
		expect(RequestsWidget.mixins).toContain(applicationIdFromRecord)
		expect(SecretsWidget.mixins).toContain(applicationIdFromRecord)
	})

	it('hands the panel the id as a string, empty before the route resolves', () => {
		expect(applicationIdFromRecord.computed.applicationId.call({ objectId: 7 })).toBe('7')
		expect(applicationIdFromRecord.computed.applicationId.call({ objectId: '' })).toBe('')
	})
})

describe('ApplicationRequestsWidget', () => {
	it('shows the requests to a holder of the Applications area', () => {
		settingsStore.holdsArea.mockReturnValue(true)

		expect(RequestsWidget.computed.visible.call({ applicationId: 'app-1' })).toBe(true)
		expect(settingsStore.holdsArea).toHaveBeenCalledWith('applications')
	})

	it('hides the requests from anyone else', () => {
		settingsStore.holdsArea.mockReturnValue(false)

		expect(RequestsWidget.computed.visible.call({ applicationId: 'app-1' })).toBe(false)
	})

	it('hides the requests while the page has no id', () => {
		settingsStore.holdsArea.mockReturnValue(true)

		expect(RequestsWidget.computed.visible.call({ applicationId: '' })).toBe(false)
	})
})

describe('registry', () => {
	it('registers the four cards as widgets with a reason each', () => {
		for (const key of ['application-certificate', 'application-secrets', 'application-leases', 'application-requests']) {
			expect(registry[key].kind).toBe('widget')
			expect(registry[key]._note).toEqual(expect.any(String))
		}
		expect(registry['application-secrets'].component).toBe(SecretsWidget)
	})
})
