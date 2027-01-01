/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The application detail page is manifest config (keepiq#2978): a detail page
 * over the application endpoint with Delete as a header action and the suite,
 * secrets, leases and requests as body sections, no custom view.
 *
 * @spec openspec/specs/application-mgmt/spec.md#requirement-delete-application
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const registrySource = readFileSync(resolve(__dirname, '../../src/registry.js'), 'utf8')

const page = manifest.pages.find((candidate) => candidate.id === 'ApplicationDetail')
const sections = Object.fromEntries(page.config.bodyWidgets.map((section) => [section.id, section]))

describe('ApplicationDetail manifest page', () => {
	it('is an endpoint detail page, not a routed custom page', () => {
		expect(page.type).toBe('detail')
		expect(page.component).toBeUndefined()
		expect(page.route).toBe('/applications/:id')
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig.url).toBe('/apps/keepiq/api/v1/applications/{id}')
	})

	it('deletes through the application endpoint after a confirmation', () => {
		expect(page.config.headerActions).toHaveLength(1)
		expect(page.config.headerActions[0]).toMatchObject({
			id: 'delete',
			type: 'api-call',
			method: 'DELETE',
			confirm: true,
			url: '/apps/keepiq/api/v1/applications/@objectId',
		})
	})

	it('shows the metadata the old page showed', () => {
		const facts = page.config.widgets.find((widget) => widget.id === 'facts')
		expect(facts.content.fields.map((field) => field.path)).toEqual([
			'status',
			'description',
			'type',
			'registered_by',
			'approved_by',
			'created_at',
			'approved_at',
		])
	})

	it('mounts every section the old page held, each from a registered component', () => {
		expect(Object.keys(sections)).toEqual(['suite', 'secrets', 'leases', 'requests'])
		for (const section of Object.values(sections)) {
			expect(registrySource, section.component).toMatch(
				new RegExp(`${section.component}:\\s*\\{\\s*kind: 'widget',\\s*component: ${section.component}`),
			)
			expect(section.props.applicationId).toBe('@objectId')
		}
	})

	it('hands the secrets section the name and status the write dialog needs', () => {
		expect(sections.secrets.props).toMatchObject({
			name: '@object.name',
			status: '@object.status',
		})
	})
})
