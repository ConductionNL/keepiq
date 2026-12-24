/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The admin's pending-applications queue on the vault overview. The widget is
 * declared in src/manifest.json; what it shows, when it shows and where a row
 * leads are all manifest fields, so this spec reads the real page and checks
 * them. The counter itself (admin only, null for a member) is asserted by
 * tests/Unit/Service/DashboardSummaryServiceTest.php.
 *
 * @spec openspec/specs/application-mgmt/spec.md#scenario-pending-applications-exist
 * @spec openspec/specs/application-mgmt/spec.md#scenario-no-pending-applications
 * @spec openspec/specs/dashboard/spec.md#scenario-pending-applications-exist
 */

import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it } from 'vitest'

const manifest = JSON.parse(
	fs.readFileSync(
		path.resolve(__dirname, '..', '..', 'src', 'manifest.json'),
		'utf8',
	),
)
const dashboard = manifest.pages.find((page) => page.type === 'dashboard')
const queue = dashboard.config.widgets.find(
	(widget) => widget.id === 'pending-apps-queue',
)
const applicationsPage = manifest.pages.find(
	(page) => page.id === 'ApplicationRegister',
)

describe('the pending applications queue on the dashboard', () => {
	it('lists the pending registrations from the pending endpoint', () => {
		expect(queue.content.endpointSource.url).toBe(
			'/apps/keepiq/api/v1/applications/pending',
		)
		expect(queue.content.columns.map((column) => column.key)).toEqual([
			'name',
			'registeredBy',
			'createdAt',
		])
	})

	it('links every row and the footer to the approval queue page', () => {
		expect(queue.content.rowRoute).toBe('ApplicationRegister')
		expect(queue.content.viewAllRoute).toEqual({ name: 'ApplicationRegister' })
		expect(applicationsPage).toBeTruthy()
	})

	it('appears only while the summary counts at least one pending application', () => {
		expect(queue.visibleWhen).toEqual({
			endpoint: '/apps/keepiq/api/dashboard/summary',
			field: 'pending_apps_count',
			op: 'gt',
			value: 0,
		})
	})

	it('is placed on the dashboard layout, so the gate has a cell to collapse', () => {
		const placed = (dashboard.config.layout ?? []).some(
			(cell) => cell.widgetId === 'pending-apps-queue',
		)
		expect(placed).toBe(true)
	})
})
