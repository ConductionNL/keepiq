/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The rotation-due count on the vault overview. The tile is declared in
 * src/manifest.json and reads `rotation_due_count` from the dashboard summary,
 * so this spec reads the real page and checks the tile, its source and its
 * place on the layout. The count itself (open rotation flags of the caller's
 * secrets) is asserted by tests/Unit/Service/DashboardSummaryServiceTest.php.
 *
 * @spec openspec/specs/rotation-expiry-policies/spec.md#scenario-dashboard-shows-rotation-due-count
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
const tile = dashboard.config.widgets.find(
	(widget) => widget.id === 'kpi-rotation-due',
)

describe('the rotation-due count on the dashboard', () => {
	it('is a stat tile that reads rotation_due_count from the dashboard summary', () => {
		expect(tile.type).toBe('stat')
		expect(tile.content.endpointSource.url).toBe(
			'/apps/keepiq/api/dashboard/summary',
		)
		expect(tile.content.valueField).toBe('rotation_due_count')
		expect(tile.content.label).toBe('Rotation due')
	})

	it('is placed on the dashboard layout, so the count is shown', () => {
		const placed = (dashboard.config.layout ?? []).some(
			(cell) => cell.widgetId === 'kpi-rotation-due',
		)
		expect(placed).toBe(true)
	})
})
