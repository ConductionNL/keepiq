/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Applications page is a manifest index page over the applications
 * endpoint (keepiq#2977). Everything the old page offered stays reachable:
 * the list, the name search, the status badge, the Register application
 * dialog and the row link to the application.
 *
 * @spec openspec/changes/declarative-pages/specs/manifest-driven-pages/spec.md
 */

import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { applicationFormatters } from '../../src/utils/applicationFormatters.js'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const manifest = JSON.parse(readFileSync(resolve(root, 'src/manifest.json'), 'utf8'))
const routes = readFileSync(resolve(root, 'appinfo/routes.php'), 'utf8')
const registryPath = resolve(root, 'src/registry.js')
const registry = readFileSync(registryPath, 'utf8')
const page = manifest.pages.find((candidate) => candidate.id === 'ApplicationRegister')
const detail = manifest.pages.find((candidate) => candidate.id === 'ApplicationDetail')

describe('the applications page', () => {
	it('is an index page on /applications, not a custom component', () => {
		expect(page.route).toBe('/applications')
		expect(page.type).toBe('index')
		expect(page.component).toBeUndefined()
		expect(registry).not.toMatch(/ApplicationRegisterView/)
	})

	it('reads its rows from the applications endpoint the route table serves', () => {
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig.url).toBe('/apps/keepiq/api/v1/applications')
		expect(page.config.sourceConfig.searchParam).toBe('search')
		expect(routes).toContain("'url' => '/api/v1/applications'")
	})

	it('opens the registration dialog from Add, and reloads the list when one was registered', () => {
		expect(page.config.createModal).toBe('application-register')
		expect(registry).toMatch(/'application-register': \{[^}]*refreshOn: 'registered'/s)
	})

	it('opens an application from its row', () => {
		expect(page.config.rowRoute).toBe('ApplicationDetail')
		expect(detail.route).toBe('/applications/:id')
	})

	it('shows the status as a badge in the three colours the old page used', () => {
		const status = page.config.columns.find((column) => column.key === 'status')
		expect(status.widget).toBe('badge')
		expect(status.formatter).toBe('applicationStatus')
		expect(status.widgetProps.colorMap).toEqual({ active: 'success', pending: 'warning', rejected: 'error' })
	})

	it('points the dashboard quick action at the page with the dialog open', () => {
		expect(JSON.stringify(manifest)).toContain('"/applications?new=1"')
		expect(JSON.stringify(manifest)).not.toContain('/applications?action=register')
	})
})

describe('the applicationStatus formatter', () => {
	it('labels the three statuses and leaves others as they are', () => {
		expect(applicationFormatters.applicationStatus('active')).toBe('Active')
		expect(applicationFormatters.applicationStatus('pending')).toBe('Pending approval')
		expect(applicationFormatters.applicationStatus('rejected')).toBe('Rejected')
		expect(applicationFormatters.applicationStatus('archived')).toBe('archived')
		expect(applicationFormatters.applicationStatus(undefined)).toBe('')
	})
})
