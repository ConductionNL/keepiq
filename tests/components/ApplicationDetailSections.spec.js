/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The body sections of the application detail page: the certificate card, the
 * secrets section with its write dialog, and the admin-only requests section.
 * Stores are faked.
 *
 * @spec openspec/specs/application-mgmt/spec.md#requirement-encryptionsuite-via-csr
 */

import { describe, expect, it, vi } from 'vitest'

const applicationStore = { fetchCertificate: vi.fn() }
const settingsStore = { holdsArea: vi.fn() }

vi.mock('../../src/store/modules/application.js', () => ({
	useApplicationStore: () => applicationStore,
}))
vi.mock('../../src/store/modules/settings.js', () => ({
	useSettingsStore: () => settingsStore,
}))

const { default: SuiteCard } =
	await import('../../src/components/application/ApplicationSuiteCard.vue')
const { default: SecretsSection } =
	await import('../../src/components/application/ApplicationSecretsSection.vue')
const { default: RequestsSection } =
	await import('../../src/components/application/ApplicationRequestsSection.vue')

describe('ApplicationSuiteCard', () => {
	it('loads the certificate of the application', async () => {
		applicationStore.fetchCertificate.mockResolvedValue('PEM')
		const vm = { ...SuiteCard.data() }
		vm.load = SuiteCard.methods.load.bind(vm)

		await vm.load('app-1')

		expect(applicationStore.fetchCertificate).toHaveBeenCalledWith('app-1')
		expect(vm.certificate).toBe('PEM')
		expect(vm.loading).toBe(false)
	})

	it('shows no certificate when the application has no active suite', async () => {
		applicationStore.fetchCertificate.mockRejectedValue(new Error('404'))
		const vm = { ...SuiteCard.data(), certificate: 'stale' }
		vm.load = SuiteCard.methods.load.bind(vm)

		await vm.load('app-1')

		expect(vm.certificate).toBe('')
		expect(vm.loading).toBe(false)
	})

	it('loads again whenever the application changes', () => {
		const vm = { load: vi.fn() }

		SuiteCard.watch.applicationId.handler.call(vm, 'app-2')
		SuiteCard.watch.applicationId.handler.call(vm, '')

		expect(SuiteCard.watch.applicationId.immediate).toBe(true)
		expect(vm.load).toHaveBeenCalledTimes(1)
		expect(vm.load).toHaveBeenCalledWith('app-2')
	})
})

describe('ApplicationSecretsSection', () => {
	it('starts with the write dialog closed', () => {
		expect(SecretsSection.data().writeDialogOpen).toBe(false)
	})

	it('closes the dialog and reloads the panel when a secret was written', () => {
		const refresh = vi.fn()
		const vm = { writeDialogOpen: true, $refs: { panel: { refresh } } }

		SecretsSection.methods.onWritten.call(vm)

		expect(vm.writeDialogOpen).toBe(false)
		expect(refresh).toHaveBeenCalledTimes(1)
	})
})

describe('ApplicationRequestsSection', () => {
	it('is shown to a holder of the applications area only', () => {
		settingsStore.holdsArea.mockReturnValue(true)
		expect(RequestsSection.computed.isAdmin.call({})).toBe(true)
		expect(settingsStore.holdsArea).toHaveBeenCalledWith('applications')

		settingsStore.holdsArea.mockReturnValue(false)
		expect(RequestsSection.computed.isAdmin.call({})).toBe(false)
	})
})
