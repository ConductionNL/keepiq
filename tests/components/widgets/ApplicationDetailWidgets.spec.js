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
const { default: manifest } = await import('../../../src/manifest.json')

const page = manifest.pages.find((p) => p.id === 'ApplicationDetail')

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
		const active = SecretsWidget.computed.applicationActive.call({ record: { status: 'active' } })
		const pending = SecretsWidget.computed.applicationActive.call({ record: { status: 'pending' } })
		const loading = SecretsWidget.computed.applicationActive.call({ record: null })

		expect([active, pending, loading]).toEqual([true, false, false])
	})

	it('passes the id and the name on as the panel and dialog expect them', () => {
		expect(applicationIdFromRecord.computed.applicationId.call({ objectId: 42 })).toBe('42')
		expect(SecretsWidget.computed.applicationName.call({ record: { name: 'Billing' } })).toBe('Billing')
		expect(SecretsWidget.computed.applicationName.call({ record: null })).toBe('')
	})

	it('reads the record from the prop, else from the body section context of the detail page', () => {
		const fromProp = SecretsWidget.computed.record.call({ object: { id: 'a' }, cnSectionContext: { value: { object: { id: 'b' } } } })
		const fromContext = SecretsWidget.computed.record.call({ object: null, cnSectionContext: { value: { object: { id: 'b' } } } })
		const none = SecretsWidget.computed.record.call({ object: null, cnSectionContext: null })

		expect([fromProp, fromContext, none]).toEqual([{ id: 'a' }, { id: 'b' }, null])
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

describe('the ApplicationDetail manifest page', () => {
	it('is a declared detail page over the application endpoint, not a custom page', () => {
		expect(page.type).toBe('detail')
		expect(page.component).toBeUndefined()
		expect(page.route).toBe('/applications/:id')
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig.url).toBe('/apps/keepiq/api/v1/applications/{id}')
		expect(registry.ApplicationDetail).toBeUndefined()
	})

	it('shows the metadata the old page showed, with the status labelled', () => {
		const facts = page.config.widgets.find((w) => w.type === 'facts')
		const paths = facts.content.fields.map((f) => f.path)

		expect(paths).toEqual(['status', 'type', 'registered_by', 'approved_by', 'created_at', 'approved_at'])
		expect(facts.content.fields[0].map).toEqual({ active: 'Active', pending: 'Pending' })
		expect(page.config.titleField).toBe('name')
		expect(page.config.subtitleField).toBe('description')
	})

	it('mounts the certificate, secrets, leases and requests cards with the record id', () => {
		const sections = page.config.bodyWidgets

		expect(sections.map((s) => s.component)).toEqual([
			'application-certificate',
			'application-secrets',
			'application-leases',
			'application-requests',
		])
		for (const section of sections) {
			expect(registry[section.component].kind).toBe('widget')
			expect(section.props).toEqual({ objectId: '@objectId' })
		}
	})

	it('deletes the application through its DELETE route after a confirmation', () => {
		const remove = page.config.headerActions.find((a) => a.id === 'application-delete')

		expect(remove).toMatchObject({
			type: 'api-call',
			method: 'DELETE',
			url: '/apps/keepiq/api/v1/applications/@objectId',
			confirm: true,
		})
	})
})
